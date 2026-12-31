<?php

namespace App\Entity\Rental;

use App\Entity\Base\AggregateBase;
use App\Entity\Organization\Organization;
use App\Entity\Organization\Partner;
use App\Entity\User\User;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * A line of the rental price list: something a client can hire at a fixed
 * price. It is either the organization's own equipment or equipment hired
 * from a partner at a price agreed with them (a cross-rent item), which is
 * not in the equipment register.
 */
#[ORM\Entity(repositoryClass: \App\Repository\Rental\RentalProductRepository::class)]
class RentalProduct extends AggregateBase
{
	#[ORM\ManyToOne(targetEntity: \App\Entity\Organization\Organization::class)]
	#[ORM\JoinColumn(nullable: false)]
	private $organization;

	#[ORM\ManyToOne(targetEntity: \App\Entity\Organization\Partner::class)]
	#[ORM\JoinColumn(nullable: true)]
	private $supplier;

	#[ORM\Column(type: "string", length: 255)]
	private $name;

	#[ORM\Column(type: "string", length: 5)]
	private $unit;

	/** False for what is charged once whatever the length of the rental (transport per km, work). */
	#[ORM\Column(type: "boolean")]
	private $perDay;

	/** How many can be out at the same time; null when that is not limited. */
	#[ORM\Column(type: "integer", nullable: true)]
	private $quantity;

	#[ORM\Column(type: "decimal", precision: 15, scale: 2, nullable: true)]
	private $replacementValue;

	#[ORM\Column(type: "decimal", precision: 10, scale: 2)]
	private $priceFirstDay;

	#[ORM\Column(type: "decimal", precision: 10, scale: 2, nullable: true)]
	private $priceExtraDay;

	/** What the partner charges for a cross-rent item. */
	#[ORM\Column(type: "decimal", precision: 10, scale: 2, nullable: true)]
	private $supplierPriceFirstDay;

	#[ORM\Column(type: "decimal", precision: 10, scale: 2, nullable: true)]
	private $supplierPriceExtraDay;

	#[ORM\Column(type: "string", length: 512, nullable: true)]
	private $note;

	#[ORM\Column(type: "boolean")]
	private $active;

	#[ORM\OneToMany(targetEntity: \App\Entity\Equipment\EquipmentItem::class, mappedBy: "rentalProduct")]
	#[ORM\OrderBy(["manufacturer" => "ASC", "model" => "ASC"])]
	private $equipmentItems;

	public function __construct(CreateRentalProductCommand $c, User $user)
	{
		parent::__construct($user);
		if ($c->organization === null)
			throw new \InvalidArgumentException("A price-list item belongs to an organization.");
		$this->organization = $c->organization;
		$this->equipmentItems = new ArrayCollection();
		$this->apply($c);
	}

	public function update(UpdateRentalProductCommand $c, User $user): RentalProduct
	{
		parent::updateBase($user);
		$this->apply($c);

		return $this;
	}

	private function apply(CreateRentalProductCommand $c): void
	{
		$name = trim((string) $c->name);
		if ($name === '')
			throw new \InvalidArgumentException("A price-list item needs a name.");
		if ($c->priceFirstDay === null || $c->priceFirstDay === '')
			throw new \InvalidArgumentException("A price-list item needs a price.");

		$this->supplier = $c->supplier;
		$this->name = $name;
		$this->unit = trim((string) $c->unit) === '' ? 'kos' : trim((string) $c->unit);
		$this->perDay = (bool) $c->perDay;
		$this->quantity = $c->quantity === null || $c->quantity === '' ? null : max(0, (int) $c->quantity);
		$this->replacementValue = self::amountOrNull($c->replacementValue);
		$this->priceFirstDay = round((float) $c->priceFirstDay, 2);
		$this->priceExtraDay = $this->perDay
			? (self::amountOrNull($c->priceExtraDay) ?? RentalPricing::defaultExtraDay($this->priceFirstDay))
			: null;
		// What a partner charges only means something for what is hired from one.
		$this->supplierPriceFirstDay = $this->supplier === null ? null : self::amountOrNull($c->supplierPriceFirstDay);
		$this->supplierPriceExtraDay = $this->supplier === null || !$this->perDay || $this->supplierPriceFirstDay === null
			? null
			: (self::amountOrNull($c->supplierPriceExtraDay) ?? RentalPricing::defaultExtraDay($this->supplierPriceFirstDay));
		$note = trim((string) $c->note);
		$this->note = $note === '' ? null : $note;
		$this->active = (bool) $c->active;
	}

	private static function amountOrNull($value): ?float
	{
		return $value === null || $value === '' ? null : round((float) $value, 2);
	}

	public function mapTo($to)
	{
		if (!$to instanceof CreateRentalProductCommand)
			throw new \Exception('cant map ' . get_class($this) . ' to ' . get_class($to));

		foreach (['organization', 'supplier', 'name', 'unit', 'perDay', 'quantity', 'replacementValue', 'priceFirstDay', 'priceExtraDay', 'supplierPriceFirstDay', 'supplierPriceExtraDay', 'note', 'active'] as $name)
			$to->$name = $this->$name;

		return $to;
	}

	/*
	 * Getters...
	 */

	public function getOrganization(): Organization
	{
		return $this->organization;
	}

	public function getSupplier(): ?Partner
	{
		return $this->supplier;
	}

	/**
	 * Hired from a partner, not the organization's own equipment.
	 */
	public function isCrossRent(): bool
	{
		return $this->supplier !== null;
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function getUnit(): string
	{
		return $this->unit;
	}

	public function isPerDay(): bool
	{
		return (bool) $this->perDay;
	}

	public function getQuantity(): ?int
	{
		return $this->quantity;
	}

	public function getReplacementValue(): ?float
	{
		return $this->replacementValue === null ? null : (float) $this->replacementValue;
	}

	public function getPriceFirstDay(): float
	{
		return (float) $this->priceFirstDay;
	}

	public function getPriceExtraDay(): ?float
	{
		return $this->priceExtraDay === null ? null : (float) $this->priceExtraDay;
	}

	/**
	 * The first day's price as a share of the replacement value, in percent.
	 */
	public function getRatePercent(): ?float
	{
		$value = $this->getReplacementValue();
		if ($value === null || $value <= 0)
			return null;

		return round($this->getPriceFirstDay() / $value * 100, 2);
	}

	public function getSupplierPriceFirstDay(): ?float
	{
		return $this->supplierPriceFirstDay === null ? null : (float) $this->supplierPriceFirstDay;
	}

	public function getSupplierPriceExtraDay(): ?float
	{
		return $this->supplierPriceExtraDay === null ? null : (float) $this->supplierPriceExtraDay;
	}

	public function getNote(): ?string
	{
		return $this->note;
	}

	public function isActive(): bool
	{
		return (bool) $this->active;
	}

	/**
	 * @return Collection|\App\Entity\Equipment\EquipmentItem[] the register lines rented out as this item
	 */
	public function getEquipmentItems(): Collection
	{
		return $this->equipmentItems;
	}

	/**
	 * Pieces of the linked equipment that are not written off.
	 */
	public function getLinkedQuantity(): int
	{
		$quantity = 0;
		foreach ($this->equipmentItems as $item) {
			if (!$item->isWrittenOff())
				$quantity += $item->getQuantity();
		}

		return $quantity;
	}

	public function __toString(): string
	{
		return $this->name;
	}
}
