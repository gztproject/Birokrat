<?php

namespace App\Entity\Rental;

class CreateRentalLineCommand
{
	/**
	 * The price-list item; empty for a line written by hand.
	 */
	public $product;

	public $name;

	public $quantity = 1;

	public $unit;

	public $priceFirstDay;

	public $priceExtraDay;

	/**
	 * Percent.
	 */
	public $discount = 0;

	public function __get($name) {
		return $this->$name;
	}

	public function __set($name, $value) {
		$this->$name = $value;
	}
}
