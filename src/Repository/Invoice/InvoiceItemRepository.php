<?php

namespace App\Repository\Invoice;

use App\Entity\Invoice\Enumerators\States;
use App\Entity\Invoice\InvoiceItem;
use App\Entity\Organization\Organization;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @method InvoiceItem|null find($id, $lockMode = null, $lockVersion = null)
 * @method InvoiceItem|null findOneBy(array $criteria, array $orderBy = null)
 * @method InvoiceItem[]    findAll()
 * @method InvoiceItem[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class InvoiceItemRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, InvoiceItem::class);
    }

    /**
     * The lines an organization has invoiced before, one for each name, as it was invoiced last.
     * The invoice form offers them while a line's name is typed.
     *
     * Lines of cancelled and rejected invoices are left out: such an invoice may be the one
     * with the wrong price. Names that differ only in letter case or outer spaces are one name.
     *
     * @return list<array{name: string, unit: string, price: string}> most recently invoiced first
     */
    public function findSuggestions(Organization $issuer, int $limit = 300): array
    {
        $lines = $this->createQueryBuilder('ii')
            ->select('ii.name AS name', 'ii.unit AS unit', 'ii.price AS price')
            ->innerJoin('ii.invoice', 'i')
            ->andWhere('i.issuer = :issuer')
            ->andWhere('i.state NOT IN (:unused)')
            ->setParameter('issuer', $issuer)
            ->setParameter('unused', [States::cancelled, States::rejected])
            ->orderBy('i.dateOfIssue', 'DESC')
            ->addOrderBy('ii.createdOn', 'DESC')
            // Enough history to find the names in; the same names repeat from invoice to invoice.
            ->setMaxResults(5000)
            ->getQuery()
            ->getArrayResult();

        $suggestions = [];
        foreach ($lines as $line) {
            $name = trim((string) $line['name']);
            $key = mb_strtolower($name);
            if ($name === '' || isset($suggestions[$key])) {
                continue;
            }
            $suggestions[$key] = ['name' => $name, 'unit' => (string) $line['unit'], 'price' => (string) $line['price']];
            if (\count($suggestions) >= $limit) {
                break;
            }
        }

        return array_values($suggestions);
    }

    // /**
    //  * @return InvoiceItem[] Returns an array of InvoiceItem objects
    //  */
    /*
    public function findByExampleField($value)
    {
        return $this->createQueryBuilder('i')
            ->andWhere('i.exampleField = :val')
            ->setParameter('val', $value)
            ->orderBy('i.id', 'ASC')
            ->setMaxResults(10)
            ->getQuery()
            ->getResult()
        ;
    }
    */

    /*
    public function findOneBySomeField($value): ?InvoiceItem
    {
        return $this->createQueryBuilder('i')
            ->andWhere('i.exampleField = :val')
            ->setParameter('val', $value)
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }
    */
}
