<?php

declare(strict_types=1);

namespace App\Controller\Report;

use App\Entity\Organization\Organization;
use App\Security\OrganizationScope;
use App\Service\Report\FlatRateRegime;
use App\Service\Report\LedgerStatistics;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Revenue, expenses and clients across the years, as charts.
 */
class StatisticsController extends AbstractController
{
    #[Route(path: '/dashboard/report/statistics', methods: ['GET'], name: 'report_statistics')]
    public function index(Request $request, OrganizationScope $orgScope, EntityManagerInterface $em, LedgerStatistics $statistics, FlatRateRegime $regime): Response
    {
        $orgId = $request->query->get('organization', null);
        $orgIds = $orgScope->ids($orgId === '' ? null : $orgId);
        $currentYear = (int) (new \DateTimeImmutable())->format('Y');
        $data = $statistics->build($orgIds);

        // The limit is shown for the year the other reports are filtered to, or this year.
        $year = $request->query->getInt('year') ?: $currentYear;

        return $this->render('dashboard/report/statistics.html.twig', [
            'statistics' => $data + ['currentYear' => $currentYear],
            'flatRateLimit' => $this->flatRateLimit($orgIds, $year, $data['taxedRevenue'][$year] ?? 0.0, $em, $regime),
        ]);
    }

    /**
     * How much of the revenue that still earns flat-rate expenses the year has used.
     *
     * @param string[] $organizationIds
     *
     * @return array{year: int, revenue: float, limit: float, percent: float, bands: list<array{upTo: float, percent: int, position: float}>}|null null when the year is not taxed on flat-rate expenses
     */
    private function flatRateLimit(array $organizationIds, int $year, float $revenue, EntityManagerInterface $em, FlatRateRegime $regime): ?array
    {
        $organizations = $organizationIds === [] ? [] : $em->getRepository(Organization::class)->findBy(['id' => array_values($organizationIds)]);
        $status = $regime->resolve($organizations, new \DateTimeImmutable($year.'-01-01'), new \DateTimeImmutable($year.'-12-31 23:59:59'));
        if (!$status->isOk() || $status->rules === null) {
            return null;
        }

        $bands = array_values(array_filter($status->rules->expenseBands, static fn (array $band): bool => $band['upTo'] !== null));
        if ($bands === []) {
            return null;
        }
        $limit = end($bands)['upTo'] / 100;

        return [
            'year' => $year,
            'revenue' => $revenue,
            'limit' => $limit,
            'percent' => $limit > 0 ? min(100, max(0, $revenue / $limit * 100)) : 0,
            'bands' => array_map(static fn (array $band): array => [
                'upTo' => $band['upTo'] / 100,
                'percent' => $band['percent'],
                'position' => $band['upTo'] / 100 / $limit * 100,
            ], $bands),
        ];
    }
}
