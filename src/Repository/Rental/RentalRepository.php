<?php

namespace App\Repository\Rental;

use App\Entity\Organization\Organization;
use App\Entity\Rental\Availability;
use App\Entity\Rental\Enumerators\States;
use App\Entity\Rental\Rental;
use App\Entity\Rental\RentalLine;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @method Rental|null find($id, $lockMode = null, $lockVersion = null)
 * @method Rental|null findOneBy(array $criteria, array $orderBy = null)
 * @method Rental[]    findAll()
 * @method Rental[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class RentalRepository extends ServiceEntityRepository
{
    public const SHOW_OPEN = 'open';
    public const SHOW_ALL = 'all';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Rental::class);
    }

    /**
     * @param string[] $organizationIds only rentals of these organizations are returned
     * @param string   $show            SHOW_OPEN leaves out the returned and the cancelled ones
     */
    public function getFilteredQuery(array $organizationIds, string $show): QueryBuilder
    {
        $qb = $this->createQueryBuilder('r')
            ->leftJoin('r.client', 'c')
            ->addSelect('c');

        if ($organizationIds === []) {
            $qb->andWhere('1 = 0');
        } else {
            $qb
                ->andWhere('r.organization IN (:organizations)')
                ->setParameter('organizations', $organizationIds, ArrayParameterType::STRING);
        }

        if ($show !== self::SHOW_ALL) {
            $qb
                ->andWhere('r.state IN (:open)')
                ->setParameter('open', [States::quote, States::confirmed], ArrayParameterType::INTEGER);
        }

        return $qb
            ->orderBy('r.dateFrom', 'DESC')
            ->addOrderBy('r.id', 'DESC');
    }

    /**
     * The largest quantity of each price-list item that other rentals have out
     * on any one day of the period.
     *
     * A confirmed rental holds its equipment to its last day, a returned one to
     * the day it came back. Quotes and cancelled rentals hold nothing.
     *
     * @param Rental|null $except the rental being written, which does not compete with itself
     *
     * @return array<string, float> keyed by price-list item id
     */
    public function heldQuantities(Organization $organization, \DateTimeInterface $from, \DateTimeInterface $to, ?Rental $except = null): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(l.product) AS product', 'l.quantity AS quantity', 'r.dateFrom AS dateFrom', 'r.dateTo AS dateTo', 'r.returnedOn AS returnedOn', 'r.state AS state')
            ->from(RentalLine::class, 'l')
            ->join('l.rental', 'r')
            ->andWhere('r.organization = :organization')
            ->andWhere('l.product IS NOT NULL')
            ->andWhere('r.dateFrom <= :to')
            ->andWhere('(r.state = :confirmed AND r.dateTo >= :from) OR (r.state = :returned AND r.returnedOn >= :from)')
            ->setParameter('organization', $organization->getId()->toString())
            ->setParameter('from', $from->format('Y-m-d'))
            ->setParameter('to', $to->format('Y-m-d'))
            ->setParameter('confirmed', States::confirmed)
            ->setParameter('returned', States::returned);
        if ($except !== null) {
            $qb->andWhere('r.id != :except')->setParameter('except', $except->getId()->toString());
        }

        $holds = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $holds[] = [
                'product' => (string) $row['product'],
                'quantity' => (float) $row['quantity'],
                'from' => $row['dateFrom'],
                'to' => (int) $row['state'] === States::returned ? $row['returnedOn'] : $row['dateTo'],
            ];
        }

        return Availability::peak($holds, $from, $to);
    }
}
