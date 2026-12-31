<?php

namespace App\Entity\Equipment;

use App\Entity\Base\AggregateBase;
use App\Entity\Organization\Organization;
use App\Entity\Rental\RentalProduct;
use App\Entity\User\User;
use App\Formatting\SlovenianFormat;
use Doctrine\ORM\Mapping as ORM;

/**
 * One line of the equipment register: a single device, or a lot of the same
 * thing counted together (twelve 10 m cables).
 */
#[ORM\Entity(repositoryClass: \App\Repository\Equipment\EquipmentItemRepository::class)]
#[ORM\UniqueConstraint(name: "uniq_equipment_item_inventory_number", columns: ["organization_id", "inventory_number"])]
class EquipmentItem extends AggregateBase
{
	#[ORM\ManyToOne(targetEntity: \App\Entity\Organization\Organization::class)]
	#[ORM\JoinColumn(nullable: false)]
	private $organization;

	#[ORM\Column(type: "string", length: 30, nullable: true)]
	private $inventoryNumber;

	#[ORM\Column(type: "string", length: 100, nullable: true)]
	private $manufacturer;

	#[ORM\Column(type: "string", length: 255)]
	private $model;

	#[ORM\Column(type: "string", length: 100, nullable: true)]
	private $serialNumber;

	#[ORM\Column(type: "string", length: 100, nullable: true)]
	private $category;

	#[ORM\Column(type: "integer")]
	private $quantity;

	#[ORM\Column(type: "date", nullable: true)]
	private $purchaseDate;

	/** What the whole line cost, not one piece of a lot. */
	#[ORM\Column(type: "decimal", precision: 15, scale: 2, nullable: true)]
	private $purchasePrice;

	/** Percent of the purchase price written off per year; null or 0 when it was written off in full at purchase. */
	#[ORM\Column(type: "decimal", precision: 5, scale: 2, nullable: true)]
	private $depreciationRate;

	#[ORM\Column(type: "string", length: 512, nullable: true)]
	private $note;

	#[ORM\Column(type: "date", nullable: true)]
	private $writtenOffOn;

	#[ORM\Column(type: "string", length: 255, nullable: true)]
	private $writeOffReason;

	/** The price-list item this equipment is rented out as. */
	#[ORM\ManyToOne(targetEntity: \App\Entity\Rental\RentalProduct::class, inversedBy: "equipmentItems")]
	#[ORM\JoinColumn(nullable: true, onDelete: "SET NULL")]
	private $rentalProduct;

	public function __construct(CreateEquipmentItemCommand $c, User $user)
	{
		parent::__construct($user);
		if ($c->organization === null)
			throw new \InvalidArgumentException("Equipment belongs to an organization.");
		$this->organization = $c->organization;
		$this->apply($c);
		$this->writtenOffOn = $c->writtenOffOn;
		$this->writeOffReason = null;
	}

	public function update(UpdateEquipmentItemCommand $c, User $user): EquipmentItem
	{
		parent::updateBase($user);
		$this->apply($c);

		return $this;
	}

	private function apply(CreateEquipmentItemCommand $c): void
	{
		$model = trim((string) $c->model);
		if ($model === '')
			throw new \InvalidArgumentException("Equipment needs a model or a name.");
		if ($c->rentalProduct !== null && $c->rentalProduct->getOrganization() !== $this->organization)
			throw new \InvalidArgumentException("The price-list item belongs to another organization.");

		$this->inventoryNumber = self::textOrNull($c->inventoryNumber);
		$this->manufacturer = self::textOrNull($c->manufacturer);
		$this->model = $model;
		$this->serialNumber = self::textOrNull($c->serialNumber);
		$this->category = self::textOrNull($c->category);
		$this->quantity = max(1, (int) ($c->quantity ?? 1));
		$this->purchaseDate = $c->purchaseDate;
		$this->purchasePrice = $c->purchasePrice === null || $c->purchasePrice === '' ? null : round((float) $c->purchasePrice, 2);
		$this->depreciationRate = $c->depreciationRate === null || $c->depreciationRate === ''
			? Depreciation::defaultRate($this->purchasePrice)
			: (float) $c->depreciationRate;
		$this->rentalProduct = $c->rentalProduct;
		$this->note = self::textOrNull($c->note);
	}

	public function writeOff(\DateTimeInterface $date, ?string $reason, User $user): EquipmentItem
	{
		if ($this->writtenOffOn !== null)
			throw new \LogicException("This equipment is already written off.");
		parent::updateBase($user);
		$this->writtenOffOn = $date;
		$this->writeOffReason = self::textOrNull($reason);

		return $this;
	}

	/**
	 * Takes a write-off back, for one that was entered by mistake.
	 */
	public function restore(User $user): EquipmentItem
	{
		if ($this->writtenOffOn === null)
			throw new \LogicException("This equipment is not written off.");
		parent::updateBase($user);
		$this->writtenOffOn = null;
		$this->writeOffReason = null;

		return $this;
	}

	public function mapTo($to)
	{
		if (!$to instanceof CreateEquipmentItemCommand)
			throw new \Exception('cant map ' . get_class($this) . ' to ' . get_class($to));

		foreach (['organization', 'inventoryNumber', 'manufacturer', 'model', 'serialNumber', 'category', 'quantity', 'purchaseDate', 'purchasePrice', 'depreciationRate', 'rentalProduct', 'note', 'writtenOffOn'] as $name)
			$to->$name = $this->$name;

		return $to;
	}

	private static function textOrNull($value): ?string
	{
		$text = trim((string) $value);

		return $text === '' ? null : $text;
	}

	/*
	 * Getters...
	 */

	public function getOrganization(): Organization
	{
		return $this->organization;
	}

	public function getInventoryNumber(): ?string
	{
		return $this->inventoryNumber;
	}

	public function getManufacturer(): ?string
	{
		return $this->manufacturer;
	}

	public function getModel(): string
	{
		return $this->model;
	}

	/**
	 * Manufacturer and model as one name.
	 */
	public function getName(): string
	{
		return trim(($this->manufacturer ?? '') . ' ' . $this->model);
	}

	public function getSerialNumber(): ?string
	{
		return $this->serialNumber;
	}

	public function getCategory(): ?string
	{
		return $this->category;
	}

	public function getQuantity(): int
	{
		return $this->quantity;
	}

	public function getPurchaseDate(): ?\DateTimeInterface
	{
		return $this->purchaseDate;
	}

	public function getPurchaseDateString(): ?string
	{
		return $this->purchaseDate ? SlovenianFormat::date($this->purchaseDate) : null;
	}

	public function getPurchasePrice(): ?float
	{
		return $this->purchasePrice === null ? null : (float) $this->purchasePrice;
	}

	public function getDepreciationRate(): ?float
	{
		return $this->depreciationRate === null ? null : (float) $this->depreciationRate;
	}

	/**
	 * Full years since the purchase; null when the date is not known or still ahead.
	 */
	public function getAge(?\DateTimeInterface $asOf = null): ?int
	{
		if ($this->purchaseDate === null)
			return null;

		return Depreciation::yearsInUse($this->purchaseDate, $asOf ?? new \DateTime('today'));
	}

	/**
	 * What is left of the purchase price; nothing once the item is written off.
	 */
	public function getBookValue(?\DateTimeInterface $asOf = null): float
	{
		$asOf = $asOf ?? new \DateTime('today');
		if ($this->writtenOffOn !== null && $this->writtenOffOn <= $asOf)
			return 0.0;

		return Depreciation::bookValue($this->getPurchasePrice(), $this->getDepreciationRate(), $this->purchaseDate, $asOf);
	}

	/**
	 * @return float[] the amount written off in each year of use, starting with the year of purchase
	 */
	public function getYearlyCharges(): array
	{
		return Depreciation::yearlyCharges($this->getPurchasePrice(), $this->getDepreciationRate());
	}

	public function getNote(): ?string
	{
		return $this->note;
	}

	public function isWrittenOff(): bool
	{
		return $this->writtenOffOn !== null;
	}

	public function getWrittenOffOn(): ?\DateTimeInterface
	{
		return $this->writtenOffOn;
	}

	public function getWrittenOffOnString(): ?string
	{
		return $this->writtenOffOn ? SlovenianFormat::date($this->writtenOffOn) : null;
	}

	public function getWriteOffReason(): ?string
	{
		return $this->writeOffReason;
	}

	public function getRentalProduct(): ?RentalProduct
	{
		return $this->rentalProduct;
	}

	public function __toString(): string
	{
		return $this->getName();
	}
}
