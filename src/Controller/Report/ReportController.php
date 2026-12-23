<?php
namespace App\Controller\Report;

use Knp\Component\Pager\PaginatorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use App\Entity\Organization\Organization;
use App\Entity\Transaction\Transaction;
use App\Entity\Report\DDDDDD;
use App\Entity\Report\Bilanca;
use App\Repository\Transaction\TransactionRepository;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Ramsey\Uuid\Uuid;
use App\Entity\Konto\Enumerators\KontoTypes;
use App\Security\OrganizationScope;
use App\Entity\Report\FlatRateReturn;
use App\Service\Report\AjpesAnnualReportWriter;
use App\Service\Report\DddDddXmlWriter;
use App\Service\Report\FinancialStatements;
use App\Service\Report\FlatRateRegime;
use App\Service\Report\FlatRateStatus;
use Symfony\Component\HttpFoundation\HeaderUtils;

class ReportController extends AbstractController
{
    #[Route(path: "/dashboard/report", methods: ["GET"], name: "report_index")]
    public function index(Request $request, EntityManagerInterface $em, OrganizationScope $orgScope): Response
    {
        $dateFrom = $request->query->get('dateFrom', null);
        $dateTo = $request->query->get('dateTo', null);
        $orgId = $request->query->get('organization', null);
        $orgIds = $orgScope->ids($orgId === "" ? null : $orgId);

        return $this->render('dashboard/report/index.html.twig', [            
            'overviewReport' => $this->getOverviewReport($orgIds, $dateFrom, $dateTo, $em),
            'kontoReport' => $this->getKontoReport($orgIds, $dateFrom, $dateTo, $em),
            'clientReport' => $this->getClientReport($orgIds, $dateFrom, $dateTo, $em),
            'partnerReport' => $this->getPartnerReport($orgIds, $dateFrom, $dateTo, $em)
        ]);
    }

    #[Route(path: "/dashboard/report/dddddd", methods: ["GET"], name: "report_dddddd")]
    public function ddddddReport(Request $request, EntityManagerInterface $em, OrganizationScope $orgScope, FlatRateRegime $regime): Response
    {
        $dateFrom = $request->query->get('dateFrom', null);
        $dateTo = $request->query->get('dateTo', null);
        $orgId = $request->query->get('organization', null);
        $orgIds = $orgScope->ids($orgId === "" ? null : $orgId);

        $dddReport = $this->getDDDReport($orgIds, $dateFrom, $dateTo, $em);
        $flatRate = $this->flatRateStatus($orgIds, $dateFrom, $dateTo, $em, $regime);

        return $this->render('dashboard/report/dddddd.html.twig', [
            'dddReport' => $dddReport,
            'flatRate' => $flatRate,
            'flatRateReport' => $flatRate->isOk() ? $this->flatRateReturn($flatRate, $dddReport) : null,
        ]);
    }

    /**
     * The flat-rate return as an eDavki file, to be imported, checked and signed there.
     */
    #[Route(path: "/dashboard/report/dddddd/xml", methods: ["GET"], name: "report_dddddd_xml")]
    public function ddddddXml(Request $request, EntityManagerInterface $em, OrganizationScope $orgScope, FlatRateRegime $regime, DddDddXmlWriter $writer): Response
    {
        $dateFrom = $request->query->get('dateFrom', null);
        $dateTo = $request->query->get('dateTo', null);
        $orgId = $request->query->get('organization', null);
        $orgIds = $orgScope->ids($orgId === "" ? null : $orgId);

        $flatRate = $this->flatRateStatus($orgIds, $dateFrom, $dateTo, $em, $regime);
        if (!$flatRate->isExportable()) {
            $this->addFlash('warning', 'tax.flatRate.export_unavailable');

            return $this->redirectToRoute('report_dddddd', $request->query->all());
        }

        $return = $this->flatRateReturn($flatRate, $this->getDDDReport($orgIds, $dateFrom, $dateTo, $em));
        try {
            $xml = $writer->write($flatRate->taxpayer, $flatRate->from, $flatRate->to, $flatRate->insuredFromActivity, $return);
        } catch (\InvalidArgumentException) {
            $this->addFlash('warning', 'tax.flatRate.export_tax_number');

            return $this->redirectToRoute('report_dddddd', $request->query->all());
        }

        $response = new Response($xml);
        $response->headers->set('Content-Type', 'application/xml; charset=utf-8');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            sprintf('DDD-DDD-%d-%s.xml', $flatRate->year, $flatRate->taxpayer->getTaxNumber()),
        ));

        return $response;
    }

    /**
     * The balance sheet and income statement of one business year as an AJPES
     * import file, to be imported, completed and submitted on the AJPES portal.
     */
    #[Route(path: "/dashboard/report/ajpes/xml", methods: ["GET"], name: "report_ajpes_xml")]
    public function ajpesXml(Request $request, EntityManagerInterface $em, OrganizationScope $orgScope, FinancialStatements $statements, AjpesAnnualReportWriter $writer): Response
    {
        $from = $this->filterDate($request->query->get('dateFrom', null));
        $to = $this->filterDate($request->query->get('dateTo', null));
        $orgId = $request->query->get('organization', null);
        $orgIds = $orgScope->ids($orgId === "" ? null : $orgId);
        $refuse = function (string $reason) use ($request): Response {
            $this->addFlash('warning', 'statement.ajpes.refused.'.$reason);

            return $this->redirectToRoute('report_bilanca', $request->query->all());
        };

        if ($from === null || $to === null || $from > $to || $from->format('Y') !== $to->format('Y')) {
            return $refuse('period');
        }
        // Several organizations make one report only when they are one registered subject.
        $organizations = $orgIds === [] ? [] : $em->getRepository(Organization::class)->findBy(['id' => array_values($orgIds)], ['name' => 'ASC']);
        $registrationNumbers = array_unique(array_map(
            static fn (Organization $organization): string => preg_replace('/\s+/', '', (string) $organization->getRegistrationNumber()) ?? '',
            $organizations,
        ));
        if (count($registrationNumbers) !== 1 || reset($registrationNumbers) === '') {
            return $refuse('subject');
        }

        $balance = $statements->balanceSheet($orgIds, $to);
        $previousBalance = $statements->balanceSheet($orgIds, $this->yearBefore($to));
        $income = $statements->incomeStatement($orgIds, $from, $to);
        $previousIncome = $statements->incomeStatement($orgIds, $this->yearBefore($from), $this->yearBefore($to));
        foreach ([$balance, $previousBalance, $income, $previousIncome] as $statement) {
            if ($statement->unmapped !== [] || ($statement instanceof Bilanca && $statement->difference != 0)) {
                return $refuse('unexplained');
            }
        }

        try {
            $xml = $writer->write(reset($registrationNumbers), $organizations[0], $from, $to, $balance, $previousBalance, $income, $previousIncome, new \DateTimeImmutable());
        } catch (\InvalidArgumentException) {
            return $refuse('registration_number');
        }

        $response = new Response($xml);
        $response->headers->set('Content-Type', 'application/xml; charset=utf-8');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            sprintf('AJPES-LP-%s-%s.xml', $to->format('Y'), reset($registrationNumbers)),
        ));

        return $response;
    }

    /**
     * @param string[] $organizationIds
     */
    private function flatRateStatus(array $organizationIds, ?string $dateFrom, ?string $dateTo, EntityManagerInterface $em, FlatRateRegime $regime): FlatRateStatus
    {
        $organizations = $organizationIds === [] ? [] : $em->getRepository(Organization::class)->findBy(['id' => array_values($organizationIds)]);

        return $regime->resolve($organizations, $this->filterDate($dateFrom), $this->filterDate($dateTo));
    }

    /**
     * Revenue and the advances already charged come from the same ledger totals as the actual-expense return.
     */
    private function flatRateReturn(FlatRateStatus $flatRate, DDDDDD $ledger): FlatRateReturn
    {
        return new FlatRateReturn($flatRate->rules, FlatRateReturn::cents($ledger->a), FlatRateReturn::cents($ledger->y));
    }

    /**
     * Report filters send dates as Unix timestamps; the reports read them in the server's time zone.
     */
    private function filterDate(?string $timestamp): ?\DateTimeImmutable
    {
        if ($timestamp === null || !is_numeric($timestamp)) {
            return null;
        }

        return (new \DateTimeImmutable('@'.(int) $timestamp))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    #[Route(path: "/dashboard/report/blianca", methods: ["GET"], name: "report_bilanca")]
    public function bilancaReport(Request $request, OrganizationScope $orgScope, FinancialStatements $statements): Response
    {
        $dateTo = $this->filterDate($request->query->get('dateTo', null));
        $orgId = $request->query->get('organization', null);
        $orgIds = $orgScope->ids($orgId === "" ? null : $orgId);

        return $this->render('dashboard/report/bilanca.html.twig', [
            'bilancaReportThisYear' => $statements->balanceSheet($orgIds, $dateTo),
            'bilancaReportLastYear' => $statements->balanceSheet($orgIds, $this->yearBefore($dateTo ?? new \DateTimeImmutable())),
        ]);
    }

    #[Route(path: "/dashboard/report/turnout", methods: ["GET"], name: "report_turnout")]
    public function izkazIzidaReport(Request $request, OrganizationScope $orgScope, FinancialStatements $statements): Response
    {
        $dateFrom = $this->filterDate($request->query->get('dateFrom', null));
        $dateTo = $this->filterDate($request->query->get('dateTo', null));
        $orgId = $request->query->get('organization', null);
        $orgIds = $orgScope->ids($orgId === "" ? null : $orgId);

        return $this->render('dashboard/report/turnout.html.twig', [
            'turnoutReportThisYear' => $statements->incomeStatement($orgIds, $dateFrom, $dateTo),
            'turnoutReportLastYear' => $statements->incomeStatement(
                $orgIds,
                $this->yearBefore($dateFrom ?? new \DateTimeImmutable('@0')),
                $this->yearBefore($dateTo ?? new \DateTimeImmutable()),
            ),
        ]);
    }

    /**
     * The same day a year earlier; 29 February goes back to 28 February, not on to 1 March.
     */
    private function yearBefore(\DateTimeImmutable $date): \DateTimeImmutable
    {
        $year = (int) $date->format('Y') - 1;
        $month = (int) $date->format('n');
        $day = min((int) $date->format('j'), (int) (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('t'));

        return $date->setDate($year, $month, $day);
    }

    private function getOverviewReport(array $organizationIds, ?String $dateFrom, ?String $dateTo, EntityManagerInterface $em): array
    {
        $invoices = 0;
        $invoicesKontos = [];
        $taxableSubventions = 0;
        $taxableSubventionsKontos = [];
        $otherSubventions = 0;
        $otherSubventionsKontos = [];
        $otherIncomes = 0;
        $otherIncomesKontos = [];

        $incomingInvoices = 0;
        $incomingInvoicesKontos = [];
        $dailyExpenses = 0;
        $dailyExpensesKontos = [];
        $socialSecurity = 0;
        $socialSecurityKontos = [];
        $incomeTax = 0;
        $incomeTaxKontos = [];
        $otherExpenses = 0;
        $otherExpensesKontos = [];

        $bank = 0;
        $debts = 0;
        $cash = 0;

        $qb = $em->createQueryBuilder();
        $qb->select([
            'k.id',
            'kc.number AS categoryNumber',
            'k.name AS kontoName',
            'k.number AS kontoNumber',
            'k.type AS type',
            'SUM(CASE WHEN t.debitKonto = k.id THEN t.sum ELSE 0 END) AS debit',
            'SUM(CASE WHEN t.creditKonto = k.id THEN t.sum ELSE 0 END) AS credit'
        ])
            ->from('App\Entity\Konto\Konto', 'k', 'k.id')
            ->leftJoin('App\Entity\Konto\KontoCategory', 'kc', 'WITH', 'k.category = kc.id')
            ->leftJoin('App\Entity\Transaction\Transaction', 't', 'WITH', '(t.debitKonto = k.id OR t.creditKonto = k.id)')
            ->where('t.hidden = 0');
        $this->restrictToOrganizations($qb, 't.organization', $organizationIds);
        if ($dateFrom !== null)
            $qb->andWhere('t.date >= :dateFrom');
        if ($dateTo !== null)
            $qb->andWhere('t.date <= :dateTo');
        $qb->groupBy('k.id');
        if ($dateFrom !== null)
            $qb->setParameter('dateFrom', date('Y-m-d G:i:s', $dateFrom));
        if ($dateTo !== null)
            $qb->setParameter('dateTo', date('Y-m-d G:i:s', $dateTo));
        $query = $qb->getQuery();
        $result = $query->getArrayResult();

        foreach ($result as $res) {
            switch ($res['categoryNumber']) {

                // Income
                case 76:
                case 77:
                case 78:
                case 79:
                    if ($res['kontoNumber'] == 760) {
                        $invoices += $res['type'] == KontoTypes::active ? $res['debit'] - $res['credit'] : $res['credit'] - $res['debit'];
                        $invoicesKontos[$res['kontoNumber']] = $res['kontoName'];
                    } else if ($res['kontoNumber'] == 768) {
                        $taxableSubventions += $res['type'] == KontoTypes::active ? $res['debit'] - $res['credit'] : $res['credit'] - $res['debit'];
                        $taxableSubventionsKontos[$res['kontoNumber']] = $res['kontoName'];
                    } else if ($res['kontoNumber'] == 785) {
                        $otherSubventions += $res['type'] == KontoTypes::active ? $res['debit'] - $res['credit'] : $res['credit'] - $res['debit'];
                        $otherSubventionsKontos[$res['kontoNumber']] = $res['kontoName'];
                    } else {
                        $otherIncomes += $res['type'] == KontoTypes::active ? $res['debit'] - $res['credit'] : $res['credit'] - $res['debit'];
                        $otherIncomesKontos[$res['kontoNumber']] = $res['kontoName'];
                    }
                    break;

                // Expenses
                case 40:
                case 41:
                    $incomingInvoices += $res['type'] == KontoTypes::active ? $res['debit'] - $res['credit'] : $res['credit'] - $res['debit'];
                    $incomingInvoicesKontos[$res['kontoNumber']] = $res['kontoName'];
                    break;

                case 43:
                case 44:
                case 45:
                case 47:
                case 48:
                case 49:
                case 70:
                case 71:
                case 72:
                case 74:
                case 75:
                    if ($res['kontoNumber'] == 486) {
                        $dailyExpenses += $res['type'] == KontoTypes::active ? $res['debit'] - $res['credit'] : $res['credit'] - $res['debit'];
                        $dailyExpensesKontos[$res['kontoNumber']] = $res['kontoName'];
                    } else if ($res['kontoNumber'] == 484) {
                        $socialSecurity += $res['type'] == KontoTypes::active ? $res['debit'] - $res['credit'] : $res['credit'] - $res['debit'];
                        $socialSecurityKontos[$res['kontoNumber']] = $res['kontoName'];
                    } else {
                        $otherExpenses += $res['type'] == KontoTypes::active ? $res['debit'] - $res['credit'] : $res['credit'] - $res['debit'];
                        $otherExpensesKontos[$res['kontoNumber']] = $res['kontoName'];
                    }
                    break;

                case 81:
                    if ($res['kontoNumber'] == 810) {
                        $incomeTax += $res['type'] == KontoTypes::active ? $res['debit'] - $res['credit'] : $res['credit'] - $res['debit'];
                        $incomeTaxKontos[$res['kontoNumber']] = $res['kontoName'];
                    }
                    break;

                case 11:
                    $bank += $res['type'] == KontoTypes::active ? $res['debit'] - $res['credit'] : $res['credit'] - $res['debit'];
                    break;
                case 12:
                    $debts += $res['type'] == KontoTypes::active ? $res['debit'] - $res['credit'] : $res['credit'] - $res['debit'];
                    break;
                case 28:
                    $debts += $res['type'] == KontoTypes::active ? $res['debit'] - $res['credit'] : $res['credit'] - $res['debit'];
                    break;
                case 91:
                    $cash += $res['type'] == KontoTypes::active ? $res['debit'] - $res['credit'] : $res['credit'] - $res['debit'];
                    break;
                default:
                    break;
            }
        }
        return [
            'invoices' => $invoices,
            'invoicesKontos' => $invoicesKontos,
            'taxableSubventions' => $taxableSubventions,
            'taxableSubventionsKontos' => $taxableSubventionsKontos,
            'otherSubventions' => $otherSubventions,
            'otherSubventionsKontos' => $otherSubventionsKontos,
            'otherIncomes' => $otherIncomes,
            'otherIncomesKontos' => $otherIncomesKontos,
            'income' => $invoices + $taxableSubventions + $otherIncomes + $otherSubventions,

            'incomingInvoices' => $incomingInvoices,
            'incomingInvoicesKontos' => $incomingInvoicesKontos,
            'socialSecurity' => $socialSecurity,
            'socialSecurityKontos' => $socialSecurityKontos,
            'dailyExpenses' => $dailyExpenses,
            'dailyExpensesKontos' => $dailyExpensesKontos,
            'incomeTax' => $incomeTax,
            'incomeTaxKontos' => $incomeTaxKontos,
            'other' => $otherExpenses,
            'otherKontos' => $otherExpensesKontos,
            'expenses' => $incomingInvoices + $socialSecurity + $dailyExpenses + $otherExpenses,

            'bank' => $bank,
            'debts' => $debts,
            'cash' => $cash,
            'outcome' => ($invoices + $taxableSubventions + $otherIncomes + $otherSubventions) - ($incomingInvoices + $socialSecurity + $dailyExpenses + $otherExpenses)
        ];
    }

    private function getKontoReport(array $organizationIds, ?String $dateFrom, ?String $dateTo, EntityManagerInterface $em): array
    {
        $qb = $em->createQueryBuilder();
        $qb->select([
            'k.id',
            'k.number',
            'k.name',
            'k.type AS type',
            'SUM(CASE WHEN t.debitKonto = k.id THEN t.sum ELSE 0 END) AS debit',
            'SUM(CASE WHEN t.creditKonto = k.id THEN t.sum ELSE 0 END) AS credit'
        ])
            ->from('App\Entity\Konto\Konto', 'k', 'k.id')
            ->leftJoin('App\Entity\Transaction\Transaction', 't', 'WITH', '(t.debitKonto = k.id OR t.creditKonto = k.id)')
            ->where('t.id IS NOT NULL'); // ->andWhere ( 't.hidden = 0' );
        $this->restrictToOrganizations($qb, 't.organization', $organizationIds);
        if ($dateFrom !== null)
            $qb->andWhere('t.date >= :dateFrom');
        if ($dateTo !== null)
            $qb->andWhere('t.date <= :dateTo');
        $qb->addGroupBy('k.id');
        ;
        if ($dateFrom !== null)
            $qb->setParameter('dateFrom', date('Y-m-d G:i:s', $dateFrom));
        if ($dateTo !== null)
            $qb->setParameter('dateTo', date('Y-m-d G:i:s', $dateTo));
        $query = $qb->getQuery();
        $result = $query->getArrayResult();
        $report = [
            'kontos' => []
        ];
        foreach ($result as $konto) {
            $konto['sum'] = $konto['type'] == KontoTypes::active ? $konto['debit'] - $konto['credit'] : $konto['credit'] - $konto['debit'];
            array_push($report['kontos'], $konto);
        }
        return $report;
    }

    private function getClientReport(array $organizationIds, ?String $dateFrom, ?String $dateTo, EntityManagerInterface $em): array
    {
        // $sql = 'SELECT c.id, c.name, COUNT(i.id), SUM(i.total_price) AS total, SUM(CASE WHEN i.state=30 THEN i.total_price ELSE 0 END) AS paid,
        // SUM(CASE WHEN i.state=20 THEN i.total_price ELSE 0 END) AS open
        // FROM partner AS c
        // LEFT OUTER JOIN invoice AS i ON i.recepient_id = c.id AND i.state IN (20, 30)
        // WHERE c.is_client = 1
        // AND i.issuer_id IN ("2acaf66b-4103-11e9-ad9e-68f7280713e5", "2accfd44-4103-11e9-ad9e-68f7280713e5")
        // GROUP BY c.id
        // ORDER BY total DESC';
        $qb = $em->createQueryBuilder();
        $qb->select([
            'c.id',
            'c.name',
            'COUNT(i.id) AS number',
            'SUM(i.totalPrice) AS total',
            'SUM(CASE WHEN i.state = 30 THEN i.totalPrice ELSE 0 END) AS paid',
            'SUM(CASE WHEN i.state = 20 THEN i.totalPrice ELSE 0 END) AS open'
        ])
            ->from('App\Entity\Organization\Partner', 'c', 'c.id')
            ->leftJoin('App\Entity\Invoice\Invoice', 'i', 'WITH', 'i.recepient = c.id AND i.state IN (20, 30)')
            ->where('c.isClient = 1');
        $this->restrictToOrganizations($qb, 'i.issuer', $organizationIds);
        if ($dateFrom !== null)
            $qb->andWhere('i.dateOfIssue >= :dateFrom');
        if ($dateTo !== null)
            $qb->andWhere('i.dateOfIssue <= :dateTo');
        $qb->addGroupBy('c.id')->addOrderBy('total', 'DESC');
        if ($dateFrom !== null)
            $qb->setParameter('dateFrom', date('Y-m-d G:i:s', $dateFrom));
        if ($dateTo !== null)
            $qb->setParameter('dateTo', date('Y-m-d G:i:s', $dateTo));

        $query = $qb->getQuery();
        $result = $query->getArrayResult();
        $totalNumber = 0;
        $totalTotal = 0;
        $totalPaid = 0;
        $totalOpen = 0;
        $totalPercent = 0;
        $clients = [];
        foreach ($result as $c) {
            $totalNumber += $c['number'];
            $totalTotal += $c['total'];
            $totalPaid += $c['paid'];
            $totalOpen += $c['open'];
        }
        foreach ($result as $c) {
            $c['percent'] = $totalTotal == 0 ? 0 : $c['total'] / $totalTotal;
            $totalPercent += $c['percent'];
            array_push($clients, $c);
        }

        $sum = [
            'number' => $totalNumber,
            'total' => $totalTotal,
            'paid' => $totalPaid,
            'open' => $totalOpen,
            'percent' => $totalPercent
        ];

        $report = [
            'clients' => $clients,
            'sum' => $sum
        ];

        return $report;
    }

    private function getPartnerReport(array $organizationIds, ?String $dateFrom, ?String $dateTo, EntityManagerInterface $em): array
    {
        // $sql = 'SELECT c.id, c.name, COUNT(i.id), SUM(i.total_price) AS total, SUM(CASE WHEN i.state=30 THEN i.total_price ELSE 0 END) AS paid,
        // SUM(CASE WHEN i.state=20 THEN i.total_price ELSE 0 END) AS open
        // FROM partner AS c
        // LEFT OUTER JOIN invoice AS i ON i.recepient_id = c.id AND i.state IN (20, 30)
        // WHERE c.is_client = 1
        // AND i.issuer_id IN ("2acaf66b-4103-11e9-ad9e-68f7280713e5", "2accfd44-4103-11e9-ad9e-68f7280713e5")
        // GROUP BY c.id
        // ORDER BY total DESC';
        $qb = $em->createQueryBuilder();
        $qb->select([
            'c.id',
            'c.name',
            'COUNT(i.id) AS number',
            'SUM(i.price) AS total',
            'SUM(CASE WHEN i.state = 30 THEN i.price ELSE 0 END) AS paid',
            'SUM(CASE WHEN i.state = 20 THEN i.price ELSE 0 END) AS open'
        ])
            ->from('App\Entity\Organization\Partner', 'c', 'c.id')
            ->leftJoin('App\Entity\IncomingInvoice\IncomingInvoice', 'i', 'WITH', 'i.issuer = c.id AND i.state IN (20, 30)')
            ->where('c.isSupplier = 1');
        $this->restrictToOrganizations($qb, 'i.recepient', $organizationIds);
        if ($dateFrom !== null)
            $qb->andWhere('i.dateOfIssue >= :dateFrom');
        if ($dateTo !== null)
            $qb->andWhere('i.dateOfIssue <= :dateTo');
        $qb->addGroupBy('c.id')->addOrderBy('total', 'DESC');
        if ($dateFrom !== null)
            $qb->setParameter('dateFrom', date('Y-m-d G:i:s', $dateFrom));
        if ($dateTo !== null)
            $qb->setParameter('dateTo', date('Y-m-d G:i:s', $dateTo));

        $query = $qb->getQuery();
        $result = $query->getArrayResult();
        $totalNumber = 0;
        $totalTotal = 0;
        $totalPaid = 0;
        $totalOpen = 0;
        $totalPercent = 0;
        $clients = [];
        foreach ($result as $c) {
            $totalNumber += $c['number'];
            $totalTotal += $c['total'];
            $totalPaid += $c['paid'];
            $totalOpen += $c['open'];
        }
        foreach ($result as $c) {
            $c['percent'] = $totalTotal == 0 ? 0 : $c['total'] / $totalTotal;
            $totalPercent += $c['percent'];
            array_push($clients, $c);
        }

        $sum = [
            'number' => $totalNumber,
            'total' => $totalTotal,
            'paid' => $totalPaid,
            'open' => $totalOpen,
            'percent' => $totalPercent
        ];

        $report = [
            'clients' => $clients,
            'sum' => $sum
        ];

        return $report;
    }

    private function getDDDReport(array $organizationIds, ?String $dateFrom, ?String $dateTo, EntityManagerInterface $em): DDDDDD
    {
        $report = new DDDDDD();
        $qb = $em->createQueryBuilder();
        $qb->select([
            'k.id',
            'kc.number AS categoryNumber',
            'k.name',
            'k.number AS kontoNumber',
            'k.type AS type',
            'SUM(CASE WHEN t.debitKonto = k.id THEN t.sum ELSE 0 END) AS debit',
            'SUM(CASE WHEN t.creditKonto = k.id THEN t.sum ELSE 0 END) AS credit'
        ])
            ->from('App\Entity\Konto\Konto', 'k', 'k.id')
            ->leftJoin('App\Entity\Konto\KontoCategory', 'kc', 'WITH', 'k.category = kc.id')
            ->leftJoin('App\Entity\Transaction\Transaction', 't', 'WITH', '(t.debitKonto = k.id OR t.creditKonto = k.id)')
            ->Where('t.hidden = 0');
        $this->restrictToOrganizations($qb, 't.organization', $organizationIds);
        if ($dateFrom !== null)
            $qb->andWhere('t.date >= :dateFrom');
        if ($dateTo !== null)
            $qb->andWhere('t.date <= :dateTo');
        $qb->groupBy('k.id');
        if ($dateFrom !== null)
            $qb->setParameter('dateFrom', date('Y-m-d G:i:s', $dateFrom));
        if ($dateTo !== null)
            $qb->setParameter('dateTo', date('Y-m-d G:i:s', $dateTo));
        $query = $qb->getQuery();
        $result = $query->getArrayResult();

        foreach ($result as $res) {
            switch ($res['categoryNumber']) {
                // Income
                case 76:
                case 77:
                    $report->a += $res['type'] == KontoTypes::active ? $res['debit'] - $res['credit'] : $res['credit'] - $res['debit'];
                    break;

                case 78:
                    $report->a += $res['type'] == KontoTypes::active ? $res['debit'] - $res['credit'] : $res['credit'] - $res['debit'];
                    $report->b8 += $res['type'] == KontoTypes::active ? $res['debit'] - $res['credit'] : $res['credit'] - $res['debit'];
                    break;

                // Expenses
                case 40:
                case 41:
                case 43:
                case 44:
                case 47:
                case 48:
                case 49:
                    $report->e += $res['type'] == KontoTypes::active ? $res['debit'] - $res['credit'] : $res['credit'] - $res['debit'];
                    break;

                // Interests
                case 45:
                    $report->e += $res['type'] == KontoTypes::active ? $res['debit'] - $res['credit'] : $res['credit'] - $res['debit'];
                    $report->f13 += $res['type'] == KontoTypes::active ? $res['debit'] - $res['credit'] : $res['credit'] - $res['debit'];
                    break;
            }

            switch ($res['kontoNumber']) {
                case 810:
                    $report->y += $res['type'] == KontoTypes::active ? $res['debit'] - $res['credit'] : $res['credit'] - $res['debit'];
                    break;
            }
        }

        // The constants should be updated yearly...
        $exemption = 0;
        // 2019
        if (explode("-", date('Y-m-d G:i:s', $dateFrom))[0] == 2019 && explode("-", date('Y-m-d G:i:s', $dateTo))[0] == 2019)
            $exemption = ($report->a <= 11166.37) ? 6519.82 : (($report->a <= 13316.83) ? (3302.7 + (19922.15 - (1.49601 * $report->a))) : 3302.7);
        // 2020
        if (explode("-", date('Y-m-d G:i:s', $dateFrom))[0] == 2020 && explode("-", date('Y-m-d G:i:s', $dateTo))[0] == 2020)
            $exemption = ($report->a <= 13316.83) ? (3500.0 + (18700.38 - (1.40427 * $report->a))) : 3500.0;

        $report->q1 = $exemption;
        $report->u = 0;
        $report->v = 0;

        $report->recalculate();
        return $report;
    }

    /**
     * @param string[] $organizationIds an empty list matches no rows
     */
    private function restrictToOrganizations(QueryBuilder $qb, string $field, array $organizationIds): void
    {
        if ($organizationIds === []) {
            $qb->andWhere('1 = 0');
            return;
        }
        $qb->andWhere($field . ' IN (:orgIds)')->setParameter('orgIds', array_values($organizationIds));
    }

}
