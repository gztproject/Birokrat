<?php

namespace App\Entity\Settings;

/**
 * The parts of the application an organization can do without. Switching one
 * off only takes it out of the menu and off the home page: what was entered
 * stays and is there again when the module is switched back on.
 */
abstract class Modules
{
	const incomingInvoices = 'incomingInvoices';
	const travelExpenses = 'travelExpenses';
	const lunchExpenses = 'lunchExpenses';
	const equipment = 'equipment';

	/**
	 * Every module, and whether an organization has it until its settings say
	 * otherwise. What the application always had stays on; equipment and
	 * rentals are for those who rent out and start switched off.
	 */
	const defaults = [
		self::incomingInvoices => true,
		self::travelExpenses => true,
		self::lunchExpenses => true,
		self::equipment => false,
	];

	/**
	 * @return string[]
	 */
	public static function all(): array
	{
		return array_keys(self::defaults);
	}

	public static function isKnown(string $module): bool
	{
		return array_key_exists($module, self::defaults);
	}
}
