<?php

namespace App\Entity\Rental\Enumerators;

/**
 * The papers a rental can be printed as.
 */
abstract class Documents
{
	/** What the client is offered, with prices. */
	const quote = 'quote';

	/** The reverz: what the client takes away and signs for. No prices. */
	const handover = 'handover';

	/** What came back, to be signed when the equipment is returned. */
	const return = 'return';

	const all = [self::quote, self::handover, self::return];
}
