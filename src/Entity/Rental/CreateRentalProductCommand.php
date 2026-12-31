<?php

namespace App\Entity\Rental;

class CreateRentalProductCommand
{
	public $organization;

	/**
	 * The partner the equipment is hired from; empty for the organization's own.
	 */
	public $supplier;

	public $name;

	public $unit = 'kos';

	public $perDay = true;

	public $quantity;

	public $replacementValue;

	public $priceFirstDay;

	/**
	 * Left empty, a further day costs RentalPricing::EXTRA_DAY_FACTOR of the first.
	 */
	public $priceExtraDay;

	public $supplierPriceFirstDay;

	public $supplierPriceExtraDay;

	public $note;

	public $active = true;

	public function __get($name) {
		return $this->$name;
	}

	public function __set($name, $value) {
		$this->$name = $value;
	}
}
