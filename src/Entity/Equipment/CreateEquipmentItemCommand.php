<?php

namespace App\Entity\Equipment;

class CreateEquipmentItemCommand
{
	public $organization;

	public $inventoryNumber;

	public $manufacturer;

	public $model;

	public $serialNumber;

	public $category;

	public $quantity = 1;

	public $purchaseDate;

	public $purchasePrice;

	/**
	 * Percent per year. Left empty, the price decides: see Depreciation::defaultRate().
	 */
	public $depreciationRate;

	public $rentalProduct;

	public $note;

	/**
	 * Only the spreadsheet import sets it: the day the item was written off.
	 */
	public $writtenOffOn;

	public function __get($name) {
		return $this->$name;
	}

	public function __set($name, $value) {
		$this->$name = $value;
	}
}
