<?php

namespace App\Repository\Equipment;

use App\Entity\Equipment\EquipmentItem;
use App\Entity\Organization\Organization;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @method EquipmentItem|null find($id, $lockMode = null, $lockVersion = null)
 * @method EquipmentItem|null findOneBy(array $criteria, array $orderBy = null)
 * @method EquipmentItem[]    findAll()
 * @method EquipmentItem[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class EquipmentItemRepository extends ServiceEntityRepository
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_WRITTEN_OFF = 'writtenOff';
    public const STATUS_ALL = 'all';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EquipmentItem::class);
    }

    /**
     * @param string[] $organizationIds only equipment of these organizations is returned
     * @param string   $status          one of the STATUS_ constants
     */
    public function getFilteredQuery(array $organizationIds, ?string $search, ?string $category, string $status): QueryBuilder
    {
        $qb = $this->createQueryBuilder('e');

        if ($organizationIds === []) {
            $qb->andWhere('1 = 0');
        } else {
            $qb
                ->andWhere('e.organization IN (:organizations)')
                ->setParameter('organizations', $organizationIds, ArrayParameterType::STRING);
        }

        $search = trim((string) $search);
        if ($search !== '') {
            // The wildcards of LIKE are taken as plain characters of what is searched for.
            $qb
                ->andWhere("e.model LIKE :search ESCAPE '!' OR e.manufacturer LIKE :search ESCAPE '!' OR e.serialNumber LIKE :search ESCAPE '!' OR e.inventoryNumber LIKE :search ESCAPE '!' OR e.note LIKE :search ESCAPE '!'")
                ->setParameter('search', '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%');
        }

        $category = trim((string) $category);
        if ($category !== '') {
            $qb->andWhere('e.category = :category')->setParameter('category', $category);
        }

        if ($status === self::STATUS_ACTIVE) {
            $qb->andWhere('e.writtenOffOn IS NULL');
        } elseif ($status === self::STATUS_WRITTEN_OFF) {
            $qb->andWhere('e.writtenOffOn IS NOT NULL');
        }

        return $qb
            ->orderBy('e.purchaseDate', 'DESC')
            ->addOrderBy('e.manufacturer', 'ASC')
            ->addOrderBy('e.model', 'ASC')
            ->addOrderBy('e.id', 'ASC');
    }

    /**
     * Totals of everything the filter matches, not only of the page shown.
     *
     * @param string[] $organizationIds
     *
     * @return array{lines: int, pieces: int, purchaseValue: float, bookValue: float}
     */
    public function totals(array $organizationIds, ?string $search, ?string $category, string $status, ?\DateTimeInterface $asOf = null): array
    {
        $asOf = $asOf ?? new \DateTime('today');
        $totals = ['lines' => 0, 'pieces' => 0, 'purchaseValue' => 0.0, 'bookValue' => 0.0];
        /** @var EquipmentItem $item */
        foreach ($this->getFilteredQuery($organizationIds, $search, $category, $status)->getQuery()->toIterable() as $item) {
            ++$totals['lines'];
            $totals['pieces'] += $item->getQuantity();
            $totals['purchaseValue'] += (float) $item->getPurchasePrice();
            $totals['bookValue'] += $item->getBookValue($asOf);
        }
        $totals['purchaseValue'] = round($totals['purchaseValue'], 2);
        $totals['bookValue'] = round($totals['bookValue'], 2);

        return $totals;
    }

    /**
     * The categories in use, for the filter and as suggestions in the form.
     *
     * @param string[] $organizationIds
     *
     * @return string[]
     */
    public function categories(array $organizationIds): array
    {
        if ($organizationIds === []) {
            return [];
        }

        return $this->createQueryBuilder('e')
            ->select('DISTINCT e.category')
            ->andWhere('e.organization IN (:organizations)')
            ->andWhere('e.category IS NOT NULL')
            ->setParameter('organizations', $organizationIds, ArrayParameterType::STRING)
            ->orderBy('e.category', 'ASC')
            ->getQuery()
            ->getSingleColumnResult();
    }

    public function inventoryNumberTaken(Organization $organization, string $inventoryNumber, ?EquipmentItem $except = null): bool
    {
        $qb = $this->createQueryBuilder('e')
            ->select('COUNT(e.id)')
            ->andWhere('e.organization = :organization')
            ->andWhere('e.inventoryNumber = :number')
            ->setParameter('organization', $organization->getId()->toString())
            ->setParameter('number', $inventoryNumber);
        if ($except !== null) {
            $qb->andWhere('e.id != :except')->setParameter('except', $except->getId()->toString());
        }

        return (int) $qb->getQuery()->getSingleScalarResult() > 0;
    }
}
