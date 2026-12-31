<?php

namespace App\Entity\Rental;

use App\Entity\Base\AggregateBase;
use App\Entity\Invoice\Enumerators\States as InvoiceStates;
use App\Entity\Invoice\Invoice;
use App\Entity\Organization\Organization;
use App\Entity\Organization\Partner;
use App\Entity\Rental\Enumerators\Documents;
use App\Entity\Rental\Enumerators\States;
use App\Entity\User\User;
use App\Formatting\SlovenianFormat;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * Equipment hired out to a client for a number of days: first a quote, then
 * confirmed, in the end returned and invoiced.
 */
#[ORM\Entity(repositoryClass: \App\Repository\Rental\RentalRepository::class)]
#[ORM\UniqueConstraint(name: "rental_number", columns: ["organization_id", "number"])]
class Rental extends AggregateBase
{
	#[ORM\ManyToOne(targetEntity: \App\Entity\Organization\Organization::class)]
	#[ORM\JoinColumn(nullable: false)]
	private $organization;

	#[ORM\ManyToOne(targetEntity: \App\Entity\Organization\Partner::class)]
	#[ORM\JoinColumn(nullable: false)]
	private $client;

	/** Year and running number within the organization, the one its quote, reverz and return sheet carry. */
	#[ORM\Column(type: "string", length: 20)]
	private $number;

	#[ORM\Column(type: "string", length: 255, nullable: true)]
	private $title;

	#[ORM\Column(type: "date")]
	private $dateFrom;

	#[ORM\Column(type: "date")]
	private $dateTo;

	#[ORM\Column(type: "integer")]
	private $state;

	/** Percent taken off the whole rental. */
	#[ORM\Column(type: "decimal", precision: 5, scale: 2)]
	private $discount;

	#[ORM\Column(type: "string", length: 1000, nullable: true)]
	private $note;

	#[ORM\Column(type: "date", nullable: true)]
	private $returnedOn;

	#[ORM\Column(type: "date", nullable: true)]
	private $dateCancelled;

	#[ORM\ManyToOne(targetEntity: \App\Entity\Invoice\Invoice::class)]
	#[ORM\JoinColumn(nullable: true, onDelete: "SET NULL")]
	private $invoice;

	#[ORM\OneToMany(targetEntity: \App\Entity\Rental\RentalLine::class, mappedBy: "rental", cascade: ["persist", "remove"], orphanRemoval: true)]
	#[ORM\OrderBy(["position" => "ASC"])]
	private $lines;

	public function __construct(CreateRentalCommand $c, User $user)
	{
		parent::__construct($user);
		if ($c->organization === null)
			throw new \InvalidArgumentException("A rental belongs to an organization.");
		$this->organization = $c->organization;
		$this->lines = new ArrayCollection();
		$this->number = null;
		$this->state = States::quote;
		$this->returnedOn = null;
		$this->dateCancelled = null;
		$this->invoice = null;
		$this->apply($c);
	}

	public function update(UpdateRentalCommand $c, User $user): Rental
	{
		if (!$this->isEditable())
			throw new \LogicException("Only a quote or a confirmed rental that is not invoiced can be changed.");
		parent::updateBase($user);
		$this->apply($c);

		return $this;
	}

	/**
	 * Gives the rental the number it keeps. Done once, when it is first stored.
	 */
	public function assignNumber(string $number): Rental
	{
		if ($this->number !== null)
			throw new \LogicException("The rental already has the number $this->number.");
		if (trim($number) === '')
			throw new \InvalidArgumentException("A rental number cannot be empty.");
		$this->number = $number;

		return $this;
	}

	private function apply(CreateRentalCommand $c): void
	{
		if ($c->client === null)
			throw new \InvalidArgumentException("A rental needs a client.");
		if ($c->dateFrom === null || $c->dateTo === null)
			throw new \InvalidArgumentException("A rental needs its first and its last day.");
		if ($c->dateTo < $c->dateFrom)
			throw new \InvalidArgumentException("A rental cannot end before it starts.");

		$this->client = $c->client;
		$title = trim((string) $c->title);
		$this->title = $title === '' ? null : $title;
		$this->dateFrom = $c->dateFrom;
		$this->dateTo = $c->dateTo;
		$this->discount = min(100.0, max(0.0, round((float) ($c->discount ?? 0), 2)));
		$note = trim((string) $c->note);
		$this->note = $note === '' ? null : $note;

		// The lines are written anew: a rental has few of them and nothing else points at one.
		$this->lines->clear();
		$position = 1;
		foreach ($c->lineCommands as $lineCommand)
			$this->lines->add(new RentalLine($lineCommand, $this, $position++));
	}

	/**
	 * The client agreed: from now on the rental holds its equipment.
	 */
	public function confirm(User $user): Rental
	{
		$this->setState(States::confirmed);
		parent::updateBase($user);

		return $this;
	}

	public function markReturned(\DateTimeInterface $date, User $user): Rental
	{
		if ($date < $this->dateFrom)
			throw new \InvalidArgumentException("Equipment cannot come back before it went out.");
		$this->setState(States::returned);
		parent::updateBase($user);
		$this->returnedOn = $date;

		return $this;
	}

	/**
	 * Takes a return back, for one that was entered by mistake.
	 */
	public function reopen(User $user): Rental
	{
		if ($this->state != States::returned)
			throw new \LogicException("Only a returned rental can be reopened.");
		parent::updateBase($user);
		$this->state = States::confirmed;
		$this->returnedOn = null;

		return $this;
	}

	public function cancel(User $user): Rental
	{
		if ($this->hasLiveInvoice())
			throw new \LogicException("An invoiced rental cannot be cancelled; cancel the invoice first.");
		$this->setState(States::cancelled);
		parent::updateBase($user);
		$this->dateCancelled = new \DateTime('today');

		return $this;
	}

	public function attachInvoice(Invoice $invoice, User $user): Rental
	{
		if (!$this->canBeInvoiced())
			throw new \LogicException("This rental cannot be invoiced.");
		if ($invoice->getIssuer() !== $this->organization)
			throw new \InvalidArgumentException("The invoice is issued by another organization.");
		parent::updateBase($user);
		$this->invoice = $invoice;

		return $this;
	}

	/**
	 * Sets the state
	 *
	 * @param integer $state 10-quote, 20-confirmed, 30-returned, 40-cancelled.
	 */
	private function setState(int $state): void
	{
		$allowed = match ($this->state) {
			States::quote => [States::confirmed, States::cancelled],
			States::confirmed => [States::returned, States::cancelled],
			default => [],
		};
		if (!in_array($state, $allowed, true))
			throw new \LogicException("Can't transition to state $state from $this->state");
		$this->state = $state;
	}

	public function mapTo($to)
	{
		if (!$to instanceof CreateRentalCommand)
			throw new \Exception('cant map ' . get_class($this) . ' to ' . get_class($to));

		$to->organization = $this->organization;
		$to->client = $this->client;
		$to->title = $this->title;
		$to->dateFrom = $this->dateFrom;
		$to->dateTo = $this->dateTo;
		$to->discount = (float) $this->discount;
		$to->note = $this->note;
		$to->lineCommands = [];
		foreach ($this->lines as $line)
			$to->lineCommands[] = $line->mapTo(new CreateRentalLineCommand());

		return $to;
	}

	/*
	 * Getters...
	 */

	public function getOrganization(): Organization
	{
		return $this->organization;
	}

	public function getClient(): Partner
	{
		return $this->client;
	}

	public function getNumber(): ?string
	{
		return $this->number;
	}

	public function getTitle(): ?string
	{
		return $this->title;
	}

	public function getDateFrom(): \DateTimeInterface
	{
		return $this->dateFrom;
	}

	public function getDateFromString(): string
	{
		return SlovenianFormat::date($this->dateFrom);
	}

	public function getDateTo(): \DateTimeInterface
	{
		return $this->dateTo;
	}

	public function getDateToString(): string
	{
		return SlovenianFormat::date($this->dateTo);
	}

	/**
	 * Days of the rental, the first and the last one counted.
	 */
	public function getDays(): int
	{
		return RentalPricing::days($this->dateFrom, $this->dateTo);
	}

	public function getState(): int
	{
		return $this->state;
	}

	public function isEditable(): bool
	{
		return in_array($this->state, [States::quote, States::confirmed], true) && !$this->hasLiveInvoice();
	}

	/**
	 * Out with the client past its last day and not marked as returned.
	 */
	public function isOverdue(?\DateTimeInterface $today = null): bool
	{
		return $this->state == States::confirmed && $this->dateTo < ($today ?? new \DateTime('today'));
	}

	public function getDiscount(): float
	{
		return (float) $this->discount;
	}

	public function getNote(): ?string
	{
		return $this->note;
	}

	public function getReturnedOn(): ?\DateTimeInterface
	{
		return $this->returnedOn;
	}

	public function getReturnedOnString(): ?string
	{
		return $this->returnedOn ? SlovenianFormat::date($this->returnedOn) : null;
	}

	public function getDateCancelled(): ?\DateTimeInterface
	{
		return $this->dateCancelled;
	}

	/**
	 * @return Collection|RentalLine[]
	 */
	public function getLines(): Collection
	{
		return $this->lines;
	}

	/**
	 * The lines the client takes away and brings back: those on the reverz and on the return sheet.
	 *
	 * @return RentalLine[]
	 */
	public function getHandoverLines(): array
	{
		return array_values($this->lines->filter(fn (RentalLine $line) => $line->isHandedOver())->toArray());
	}

	/**
	 * Whether the rental can be printed as that paper: a quote for as long as
	 * it is not called off, the reverz and the return sheet once it is
	 * confirmed and has something to hand over.
	 */
	public function canPrint(string $document): bool
	{
		return match ($document) {
			Documents::quote => $this->state != States::cancelled && count($this->lines) > 0,
			Documents::handover, Documents::return => in_array($this->state, [States::confirmed, States::returned], true) && count($this->getHandoverLines()) > 0,
			default => false,
		};
	}

	/**
	 * Sum of the lines before the discount on the whole rental.
	 */
	public function getSubtotal(): float
	{
		$sum = 0.0;
		foreach ($this->lines as $line)
			$sum += $line->getTotal();

		return round($sum, 2);
	}

	public function getTotal(): float
	{
		return round($this->getSubtotal() * (1 - $this->getDiscount() / 100), 2);
	}

	/**
	 * What the partners charge for the cross-rent lines, per partner.
	 *
	 * @return array<int, array{supplier: Partner, lines: RentalLine[], cost: float, priced: bool}>
	 *         priced is false when a line of that partner has no agreed price
	 */
	public function getCrossRent(): array
	{
		$bySupplier = [];
		foreach ($this->lines as $line) {
			$supplier = $line->getSupplier();
			if ($supplier === null)
				continue;
			$key = $supplier->getId()->toString();
			$bySupplier[$key] ??= ['supplier' => $supplier, 'lines' => [], 'cost' => 0.0, 'priced' => true];
			$bySupplier[$key]['lines'][] = $line;
			$cost = $line->getSupplierCost();
			if ($cost === null)
				$bySupplier[$key]['priced'] = false;
			else
				$bySupplier[$key]['cost'] = round($bySupplier[$key]['cost'] + $cost, 2);
		}

		return array_values($bySupplier);
	}

	public function getInvoice(): ?Invoice
	{
		return $this->invoice;
	}

	/**
	 * An invoice that still stands: a cancelled or rejected one does not count.
	 */
	public function hasLiveInvoice(): bool
	{
		return $this->invoice !== null
			&& !in_array($this->invoice->getState(), [InvoiceStates::cancelled, InvoiceStates::rejected], true);
	}

	public function canBeInvoiced(): bool
	{
		return in_array($this->state, [States::confirmed, States::returned], true)
			&& !$this->hasLiveInvoice()
			&& count($this->lines) > 0;
	}

	public function __toString(): string
	{
		return ($this->title ?? $this->client->getShortName() ?? $this->client->getName()) . ' ' . $this->getDateFromString();
	}
}
