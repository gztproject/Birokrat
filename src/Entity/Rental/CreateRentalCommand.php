<?php

namespace App\Entity\Rental;

class CreateRentalCommand
{
	public $organization;

	public $client;

	public $title;

	public $dateFrom;

	public $dateTo;

	/**
	 * Percent off the whole rental.
	 */
	public $discount = 0;

	public $note;

	/**
	 * @var CreateRentalLineCommand[]
	 */
	public $lineCommands = [];

	public function __get($name) {
		return $this->$name;
	}

	public function __set($name, $value) {
		$this->$name = $value;
	}
}
