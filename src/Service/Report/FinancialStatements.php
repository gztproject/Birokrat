<?php

declare(strict_types=1);

namespace App\Service\Report;

use App\Entity\Report\Bilanca;
use App\Entity\Report\Turnout;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Builds the balance sheet and the income statement from the ledger through
 * one account mapping ({@see StatementMap}).
 *
 * The year's result is worked out here, not booked: income and expense
 * accounts of the balance sheet's year give AOP 070/071, and those of earlier
 * years count as already carried into the owner's capital (AOP 060b). Closing
 * entries, where they exist, empty those accounts and are read from the result
 * accounts instead, so both ways of keeping the books give the same sheet.
 */
final class FinancialStatements
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * @param string[] $organizationIds an empty list matches no rows
     */
    public function balanceSheet(array $organizationIds, ?\DateTimeImmutable $date): Bilanca
    {
        $report = new Bilanca();
        $day = $date ?? new \DateTimeImmutable();
        $yearStart = $day->setDate((int) $day->format('Y'), 1, 1)->setTime(0, 0);

        $yearResult = 0;
        foreach ($this->balances($organizationIds, $yearStart, $date) as $account) {
            if (StatementMap::isResultAccount($account['group'])) {
                $yearResult += $account['credit'] - $account['debit'];
            }
        }

        $lines = [];
        $allResults = 0;
        $bookedResult = 0;
        foreach ($this->balances($organizationIds, null, $date) as $account) {
            $net = $account['credit'] - $account['debit'];
            if (StatementMap::isResultAccount($account['group'])) {
                $allResults += $net;
                continue;
            }

            $line = StatementMap::lineFor($account['number'], $account['group']);
            if ($line === null) {
                if ($net !== 0) {
                    $report->unmapped[] = $this->unmapped($account, -$net);
                }
                continue;
            }
            [$side, $property] = $line;
            if ($side === StatementMap::BOOKED_RESULT) {
                $bookedResult += $net;
                continue;
            }
            $lines[$property] = ($lines[$property] ?? 0) + (StatementMap::isDebitSide($side) ? -$net : $net);
        }

        // Results of earlier years that were never closed count as carried into the owner's capital.
        $priorResults = $allResults - $yearResult;
        $lines['p060b'] = ($lines['p060b'] ?? 0) + $priorResults;

        $result = $bookedResult + $yearResult;
        $lines['p070'] = max(0, $result);
        $lines['p071'] = max(0, -$result);

        foreach ($lines as $property => $cents) {
            $report->{$property} = $cents / 100;
        }
        $report->yearResult = $yearResult / 100;
        $report->bookedResult = $bookedResult / 100;
        $report->priorResults = $priorResults / 100;
        $report->calculate();

        return $report;
    }

    /**
     * @param string[] $organizationIds an empty list matches no rows
     */
    public function incomeStatement(array $organizationIds, ?\DateTimeImmutable $from, ?\DateTimeImmutable $to): Turnout
    {
        $report = new Turnout();
        $lines = [];
        $inventoryChange = 0;
        foreach ($this->balances($organizationIds, $from, $to) as $account) {
            if (!StatementMap::isResultAccount($account['group'])) {
                continue;
            }
            $net = $account['credit'] - $account['debit'];
            $line = StatementMap::lineFor($account['number'], $account['group']);
            if ($line === null) {
                if ($net !== 0) {
                    $report->unmapped[] = $this->unmapped($account, $net);
                    $report->unmappedResult += $net / 100;
                }
                continue;
            }
            [$side, $property] = $line;
            if ($side === StatementMap::INVENTORY_CHANGE) {
                $inventoryChange += $net;
                continue;
            }
            $lines[$property] = ($lines[$property] ?? 0) + (StatementMap::isDebitSide($side) ? -$net : $net);
        }
        $lines['p121'] = max(0, $inventoryChange);
        $lines['p122'] = max(0, -$inventoryChange);

        foreach ($lines as $property => $cents) {
            $report->{$property} = $cents / 100;
        }
        if ($from !== null && $to !== null && $from <= $to) {
            $months = ((int) $to->format('Y') - (int) $from->format('Y')) * 12 + (int) $to->format('n') - (int) $from->format('n') + 1;
            $report->p189 = min(12, $months);
        }
        $report->calculate();

        return $report;
    }

    /**
     * Debit and credit turnover per account, in cents, for journal lines that are not hidden.
     *
     * @param string[] $organizationIds
     *
     * @return list<array{number: int, name: string, group: int, debit: int, credit: int}>
     */
    private function balances(array $organizationIds, ?\DateTimeImmutable $from, ?\DateTimeImmutable $to): array
    {
        if ($organizationIds === []) {
            return [];
        }

        $qb = $this->em->createQueryBuilder()
            ->select([
                'k.id',
                'k.number AS number',
                'k.name AS name',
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
            ->groupBy('k.id')
            ->addGroupBy('k.number')
            ->addGroupBy('k.name')
            ->addGroupBy('kc.number')
            ->orderBy('k.number', 'ASC');
        if ($from !== null) {
            $qb->andWhere('t.date >= :dateFrom')->setParameter('dateFrom', $from->format('Y-m-d H:i:s'));
        }
        if ($to !== null) {
            $qb->andWhere('t.date <= :dateTo')->setParameter('dateTo', $to->format('Y-m-d H:i:s'));
        }

        $accounts = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $accounts[] = [
                'number' => (int) $row['number'],
                'name' => (string) $row['name'],
                'group' => (int) $row['groupNumber'],
                'debit' => (int) round(((float) $row['debit']) * 100),
                'credit' => (int) round(((float) $row['credit']) * 100),
            ];
        }

        return $accounts;
    }

    /**
     * @param array{number: int, name: string, group: int, debit: int, credit: int} $account
     *
     * @return array{number: int, group: int, name: string, balance: float}
     */
    private function unmapped(array $account, int $balance): array
    {
        return [
            'number' => $account['number'],
            'group' => $account['group'],
            'name' => $account['name'],
            'balance' => $balance / 100,
        ];
    }
}
