<?php

declare(strict_types=1);

namespace App\Service\Report;

use App\Entity\Invoice\Enumerators\States;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Revenue, expenses and clients over all the years the ledger holds, month by
 * month, for the statistics page. Income and expenses come from the same
 * account mapping as the income statement ({@see StatementMap}), so a year's
 * result here is the result the statements show.
 */
final class LedgerStatistics
{
    /** Issued and paid invoices; drafts and cancelled ones are not revenue. */
    private const COUNTED_INVOICE_STATES = [States::issued, States::paid];

    /** Revenue groups the flat-rate return counts (line 1 of DDD-DDD). */
    private const TAXED_REVENUE_GROUPS = [76, 77, 78];

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * @param string[] $organizationIds an empty list matches no rows
     *
     * @return array{
     *     years: list<int>,
     *     revenue: array<int, list<float>>,
     *     expenses: array<int, list<float>>,
     *     taxedRevenue: array<int, float>,
     *     clients: array<int, list<array{name: string, total: float}>>
     * } months are 12 amounts per year, January first
     */
    public function build(array $organizationIds): array
    {
        $revenue = [];
        $expenses = [];
        $taxedRevenue = [];
        foreach ($this->monthlyTurnover($organizationIds) as $row) {
            if (!StatementMap::isResultAccount($row['group'])) {
                continue;
            }
            [$year, $month] = [$row['year'], $row['month'] - 1];
            $revenue[$year] ??= array_fill(0, 12, 0);
            $expenses[$year] ??= array_fill(0, 12, 0);
            $taxedRevenue[$year] ??= 0;

            $net = $row['credit'] - $row['debit'];
            $line = StatementMap::lineFor($row['number'], $row['group']);
            if ($line !== null && $line[0] === StatementMap::REVENUE) {
                $revenue[$year][$month] += $net;
                if (in_array($row['group'], self::TAXED_REVENUE_GROUPS, true)) {
                    $taxedRevenue[$year] += $net;
                }
            } else {
                // Everything else in classes 4 and 7 lowers the result, placed on the form or not.
                $expenses[$year][$month] -= $net;
            }
        }

        $clients = $this->clients($organizationIds);
        $years = array_unique(array_merge(array_keys($revenue), array_keys($clients)));
        sort($years);
        $euros = static fn (array $cents): array => array_map(static fn (int $amount): float => $amount / 100, $cents);

        $result = ['years' => $years, 'revenue' => [], 'expenses' => [], 'taxedRevenue' => [], 'clients' => []];
        foreach ($years as $year) {
            $result['revenue'][$year] = $euros($revenue[$year] ?? array_fill(0, 12, 0));
            $result['expenses'][$year] = $euros($expenses[$year] ?? array_fill(0, 12, 0));
            $result['taxedRevenue'][$year] = ($taxedRevenue[$year] ?? 0) / 100;
            $result['clients'][$year] = $clients[$year] ?? [];
        }

        return $result;
    }

    /**
     * Debit and credit turnover per month and account, in cents, for journal lines that are not hidden.
     *
     * @param string[] $organizationIds
     *
     * @return list<array{year: int, month: int, number: int, group: int, debit: int, credit: int}>
     */
    private function monthlyTurnover(array $organizationIds): array
    {
        if ($organizationIds === []) {
            return [];
        }

        $rows = $this->em->createQueryBuilder()
            ->select([
                'SUBSTRING(t.date, 1, 7) AS period',
                'k.number AS number',
                'kc.number AS groupNumber',
                'SUM(CASE WHEN t.debitKonto = k.id THEN t.sum ELSE 0 END) AS debit',
                'SUM(CASE WHEN t.creditKonto = k.id THEN t.sum ELSE 0 END) AS credit',
            ])
            ->from('App\Entity\Konto\Konto', 'k')
            ->join('App\Entity\Konto\KontoCategory', 'kc', 'WITH', 'k.category = kc.id')
            ->join('App\Entity\Transaction\Transaction', 't', 'WITH', '(t.debitKonto = k.id OR t.creditKonto = k.id)')
            ->where('t.hidden = 0')
            ->andWhere('t.organization IN (:orgIds)')
            ->setParameter('orgIds', array_values($organizationIds))
            ->groupBy('period')
            ->addGroupBy('k.id')
            ->addGroupBy('k.number')
            ->addGroupBy('kc.number')
            ->getQuery()
            ->getArrayResult();

        $turnover = [];
        foreach ($rows as $row) {
            $turnover[] = [
                'year' => (int) substr((string) $row['period'], 0, 4),
                'month' => (int) substr((string) $row['period'], 5, 2),
                'number' => (int) $row['number'],
                'group' => (int) $row['groupNumber'],
                'debit' => (int) round(((float) $row['debit']) * 100),
                'credit' => (int) round(((float) $row['credit']) * 100),
            ];
        }

        return $turnover;
    }

    /**
     * Invoiced totals per client and year of issue, largest first.
     *
     * @param string[] $organizationIds
     *
     * @return array<int, list<array{name: string, total: float}>>
     */
    private function clients(array $organizationIds): array
    {
        if ($organizationIds === []) {
            return [];
        }

        $rows = $this->em->createQueryBuilder()
            ->select(['SUBSTRING(i.dateOfIssue, 1, 4) AS issued', 'c.name AS name', 'SUM(i.totalPrice) AS total'])
            ->from('App\Entity\Invoice\Invoice', 'i')
            ->join('i.recepient', 'c')
            ->where('i.state IN (:states)')
            ->andWhere('i.issuer IN (:orgIds)')
            ->setParameter('states', self::COUNTED_INVOICE_STATES)
            ->setParameter('orgIds', array_values($organizationIds))
            ->groupBy('issued')
            ->addGroupBy('c.id')
            ->addGroupBy('c.name')
            ->orderBy('total', 'DESC')
            ->getQuery()
            ->getArrayResult();

        $clients = [];
        foreach ($rows as $row) {
            $clients[(int) $row['issued']][] = ['name' => (string) $row['name'], 'total' => round((float) $row['total'], 2)];
        }

        return $clients;
    }
}
