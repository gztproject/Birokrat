<?php
namespace App\Entity\Rental\Enumerators;
/**
 * 10-quote, 20-confirmed, 30-returned, 40-cancelled.
 *
 * Only a confirmed rental, and a returned one until the day it came back,
 * holds equipment.
 */
abstract class States {
	const quote = 10;
	const confirmed = 20;
	const returned = 30;
	const cancelled = 40;
}
