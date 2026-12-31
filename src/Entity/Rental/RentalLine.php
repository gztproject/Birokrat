<?php

namespace App\Entity\Rental;

use App\Entity\Base\AggregateBase;
use App\Entity\Organization\Partner;
use Doctrine\ORM\Mapping as ORM;

/**
 * What a rental hires out and at what price. The name, unit and prices are
 * copied from the price list when the line is written, so a later change of
 * the price list leaves the rental as it was agreed.
 */
#[ORM\Entity]
class RentalLine extends AggregateBase
{
	#[ORM\ManyToOne(targetEntity: \App\Entity\Rental\Rental::class, inversedBy: "lines")]
	#[ORM\JoinColumn(nullable: false, onDelete: "CASCADE")]
	private $rental;

	#[ORM\ManyToOne(targetEntity: \App\Entity\Rental\RentalProduct::class)]
	#[ORM\JoinColumn(nullable: true, onDelete: "SET NULL")]
	private $product;

	#[ORM\Column(type: "integer")]
	private $position;

	#[ORM\Column(type: "string", length: 255)]
	private $name;

	#[ORM\Column(type: "string", length: 5)]
	private $unit;

	#[ORM\Column(type: "boolean")]
	private $perDay;

	#[ORM\Column(type: "decimal", precision: 10, scale: 2)]
	private $quantity;

	#[ORM\Column(type: "decimal", precision: 10, scale: 2)]
	private $priceFirstDay;

	#[ORM\Column(type: "decimal", precision: 10, scale: 2, nullable: true)]
	private $priceExtraDay;

	/** Percent taken off this line. */
	#[ORM\Column(type: "decimal", precision: 5, scale: 2)]
	private $discount;

	/** The partner a cross-rent line is hired from, as it was on the price list. */
	#[ORM\ManyToOne(targetEntity: \App\Entity\Organization\Partner::class)]
	#[ORM\JoinColumn(nullable: true)]
	private $supplier;

	#[ORM\Column(type: "decimal", precision: 10, scale: 2, nullable: true)]
	private $supplierPriceFirstDay;

	#[ORM\Column(type: "decimal", precision: 10, scale: 2, nullable: true)]
	private $supplierPriceExtraDay;

	public function __construct(CreateRentalLineCommand $c, Rental $rental, int $position)
	{
		parent::__construct($rental->getUpdatedBy() ?? $rental->getCreatedBy());
		$this->rental = $rental;
		$this->position = $position;

		$product = $c->product;
		if ($product !== null && $product->getOrganization() !== $rental->getOrganization())
			throw new \InvalidArgumentException("The price-list item belongs to another organization.");

		$name = trim((string) $c->name);
		if ($name === '' && $product !== null)
			$name = $product->getName();
		if ($name === '')
			throw new \InvalidArgumentException("A rental line needs a name.");

		$quantity = (float) ($c->quantity ?? 0);
		if ($quantity <= 0)
			throw new \InvalidArgumentException("A rental line needs a quantity.");

		$this->product = $product;
		$this->name = $name;
		$unit = trim((string) $c->unit);
		$this->unit = $unit !== '' ? $unit : ($product?->getUnit() ?? 'kos');
		$this->quantity = round($quantity, 2);
		$first = $c->priceFirstDay === null || $c->priceFirstDay === '' ? $product?->getPriceFirstDay() : (float) $c->priceFirstDay;
		$this->priceFirstDay = round((float) $first, 2);
		$extra = $c->priceExtraDay === null || $c->priceExtraDay === '' ? null : round((float) $c->priceExtraDay, 2);
		if ($product !== null) {
			$this->perDay = $product->isPerDay();
			$this->priceExtraDay = $this->perDay ? ($extra ?? $product->getPriceExtraDay() ?? RentalPricing::defaultExtraDay($this->priceFirstDay)) : null;
		} else {
			// A line written by hand is charged per day only when it names a price for further days.
			$this->perDay = $extra !== null;
			$this->priceExtraDay = $extra;
		}
		$this->discount = min(100.0, max(0.0, round((float) ($c->discount ?? 0), 2)));

		$this->supplier = $product?->getSupplier();
		$this->supplierPriceFirstDay = $product?->getSupplierPriceFirstDay();
		$this->supplierPriceExtraDay = $product?->getSupplierPriceExtraDay();
	}

	public function mapTo($to)
	{
		if (!$to instanceof CreateRentalLineCommand)
			throw new \Exception('cant map ' . get_class($this) . ' to ' . get_class($to));

		$to->product = $this->product;
		$to->name = $this->name;
		$to->quantity = (float) $this->quantity;
		$to->unit = $this->unit;
		$to->priceFirstDay = (float) $this->priceFirstDay;
		$to->priceExtraDay = $this->priceExtraDay === null ? null : (float) $this->priceExtraDay;
		$to->discount = (float) $this->discount;

		return $to;
	}

	/*
	 * Getters...
	 */

	public function getRental(): Rental
	{
		return $this->rental;
	}

	public function getProduct(): ?RentalProduct
	{
		return $this->product;
	}

	public function getPosition(): int
	{
		return $this->position;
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

	public function getQuantity(): float
	{
		return (float) $this->quantity;
	}

	/**
	 * Whether the client takes this away and brings it back. Everything is,
	 * except a price-list item that is neither charged per day nor counted:
	 * transport, work and the like. A line written by hand is taken as
	 * equipment, so that nothing handed over is left off the reverz.
	 */
	public function isHandedOver(): bool
	{
		if ($this->product === null || $this->isPerDay())
			return true;

		return $this->product->getQuantity() !== null;
	}

	public function getPriceFirstDay(): float
	{
		return (float) $this->priceFirstDay;
	}

	public function getPriceExtraDay(): ?float
	{
		return $this->priceExtraDay === null ? null : (float) $this->priceExtraDay;
	}

	public function getDiscount(): float
	{
		return (float) $this->discount;
	}

	/**
	 * Price of one unit for the whole rental.
	 */
	public function getUnitPrice(): float
	{
		return RentalPricing::unitPrice($this->isPerDay(), $this->getPriceFirstDay(), $this->getPriceExtraDay(), $this->rental->getDays());
	}

	public function getTotal(): float
	{
		return RentalPricing::lineTotal($this->getQuantity(), $this->getUnitPrice(), $this->getDiscount());
	}

	public function getSupplier(): ?Partner
	{
		return $this->supplier;
	}

	/**
	 * What the partner charges for this line; null when the line is not hired from one or no price is agreed.
	 */
	public function getSupplierCost(): ?float
	{
		if ($this->supplier === null || $this->supplierPriceFirstDay === null)
			return null;

		$unit = RentalPricing::unitPrice(
			$this->isPerDay(),
			(float) $this->supplierPriceFirstDay,
			$this->supplierPriceExtraDay === null ? null : (float) $this->supplierPriceExtraDay,
			$this->rental->getDays(),
		);

		return RentalPricing::lineTotal($this->getQuantity(), $unit);
	}
}
