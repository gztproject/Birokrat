<?php

namespace App\Service\Rental;

use App\Entity\Organization\Organization;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Numbers the rentals of an organization: the year and a running number that
 * starts anew each year, as 2031-0007.
 */
final class RentalNumberAllocator
{
    public function __construct(private readonly ManagerRegistry $doctrine)
    {
    }

    /**
     * The next number of the organization in the year of the date. The
     * organization's sequence stays locked until the surrounding transaction
     * ends, so the number has to be stored in that same transaction.
     */
    public function allocate(Organization $organization, \DateTimeInterface $date): string
    {
        $connection = $this->doctrine->getConnection();
        if (!$connection->isTransactionActive()) {
            throw new \LogicException('Rental numbers can only be allocated inside a transaction.');
        }

        $id = (string) $organization->getId();
        // The same row invoice numbers lock, so the two never wait on each other in a circle.
        $locked = $connection->executeQuery('SELECT o.id FROM organization AS o WHERE o.id = ? FOR UPDATE', [$id])->fetchOne();
        if ($locked === false) {
            throw new \RuntimeException("Can't find the organization of the rental.");
        }

        $year = $date->format('Y');
        $last = $connection->executeQuery(
            "SELECT MAX(CAST(SUBSTRING_INDEX(r.number, '-', -1) AS UNSIGNED)) FROM rental AS r WHERE r.organization_id = ? AND r.number LIKE ?",
            [$id, $year.'-%']
        )->fetchOne();

        return sprintf('%s-%04d', $year, ((int) $last) + 1);
    }
}
