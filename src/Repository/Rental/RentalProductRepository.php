<?php

namespace App\Repository\Rental;

use App\Entity\Rental\RentalProduct;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @method RentalProduct|null find($id, $lockMode = null, $lockVersion = null)
 * @method RentalProduct|null findOneBy(array $criteria, array $orderBy = null)
 * @method RentalProduct[]    findAll()
 * @method RentalProduct[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class RentalProductRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RentalProduct::class);
    }

    /**
     * The price list: the organization's own equipment first, then what is
     * hired from each partner.
     *
     * @param string[] $organizationIds
     */
    public function priceListQueryBuilder(array $organizationIds, bool $withInactive = false): QueryBuilder
    {
        $qb = $this->createQueryBuilder('p')
            ->leftJoin('p.supplier', 's')
            ->addSelect('s');

        if ($organizationIds === []) {
            $qb->andWhere('1 = 0');
        } else {
            $qb
                ->andWhere('p.organization IN (:organizations)')
                ->setParameter('organizations', $organizationIds, ArrayParameterType::STRING);
        }
        if (!$withInactive) {
            $qb->andWhere('p.active = 1');
        }

        return $qb
            ->addSelect('CASE WHEN s.id IS NULL THEN 0 ELSE 1 END AS HIDDEN crossRent')
            ->orderBy('crossRent', 'ASC')
            ->addOrderBy('s.name', 'ASC')
            ->addOrderBy('p.name', 'ASC');
    }

    /**
     * @param string[] $organizationIds
     *
     * @return RentalProduct[]
     */
    public function findPriceList(array $organizationIds, bool $withInactive = false): array
    {
        return $this->priceListQueryBuilder($organizationIds, $withInactive)->getQuery()->getResult();
    }
}
