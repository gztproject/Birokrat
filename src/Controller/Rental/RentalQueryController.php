<?php

namespace App\Controller\Rental;

use App\Entity\Organization\Organization;
use App\Entity\Rental\Rental;
use App\Http\InfiniteListResponder;
use App\Repository\Rental\RentalRepository;
use App\Security\OrganizationMemberVoter;
use App\Security\OrganizationScope;
use App\Service\Rental\RentalAvailability;
use App\Service\Rental\RentalDocumentBuilder;
use App\Service\Rental\RentalPdfWriter;
use Doctrine\Persistence\ManagerRegistry;
use Knp\Component\Pager\PaginatorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class RentalQueryController extends AbstractController
{
	private const UUID = '[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}';

	#[Route(path: "/dashboard/rental", methods: ["GET"], name: "rental_index")]
	public function index(RentalRepository $rentals, Request $request, PaginatorInterface $paginator, InfiniteListResponder $list, OrganizationScope $orgScope): Response
	{
		$show = $request->query->get('show') === RentalRepository::SHOW_ALL ? RentalRepository::SHOW_ALL : RentalRepository::SHOW_OPEN;
		$query = $rentals->getFilteredQuery($orgScope->ids($request->query->get('organization')), $show);
		$pagination = $list->paginate($paginator, $query, $request);

		if ($list->isPartial($request)) {
			return $list->json($pagination, 'dashboard/rental/_rows.html.twig', 'dashboard/rental/_cards.html.twig', 'rentals');
		}

		return $this->render('dashboard/rental/index.html.twig', [
			'pagination' => $pagination,
			'last_page' => $list->lastPage($pagination),
			'show' => $show,
		]);
	}

	#[Route(path: "/dashboard/rental/{id<".self::UUID.">}", methods: ["GET"], name: "rental_show")]
	public function show(Rental $rental, RentalAvailability $availability): Response
	{
		$this->denyAccessUnlessGranted(OrganizationMemberVoter::MEMBER, $rental);

		return $this->render('dashboard/rental/show.html.twig', [
			'rental' => $rental,
			// A rental that is over or called off no longer competes for equipment.
			'shortages' => $rental->isEditable() ? $availability->shortages($rental) : [],
			'today' => new \DateTime('today'),
		]);
	}

	/**
	 * The rental as a PDF to print or send: its quote, its reverz or its return sheet.
	 */
	#[Route(path: "/dashboard/rental/{id<".self::UUID.">}/document/{kind<quote|handover|return>}", methods: ["GET"], name: "rental_document")]
	public function document(Rental $rental, string $kind, RentalDocumentBuilder $builder, RentalPdfWriter $writer): Response
	{
		$this->denyAccessUnlessGranted(OrganizationMemberVoter::MEMBER, $rental);
		if (!$rental->canPrint($kind))
			throw $this->createNotFoundException();

		$document = $builder->build($rental, $kind);
		$response = new Response($writer->write($document), 200, ['Content-Type' => 'application/pdf']);
		$response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $document->fileName));

		return $response;
	}

	/**
	 * Free units of the organization's price-list items in a period, for the rental form.
	 */
	#[Route(path: "/dashboard/rental/availability", methods: ["GET"], name: "rental_availability")]
	public function availability(Request $request, ManagerRegistry $doctrine, RentalAvailability $availability): JsonResponse
	{
		$organization = $this->uuid($request->query->get('organization')) ? $doctrine->getRepository(Organization::class)->find($request->query->get('organization')) : null;
		if (!$organization instanceof Organization || !$this->isGranted(OrganizationMemberVoter::MEMBER, $organization))
			return new JsonResponse(['error' => 'organization'], Response::HTTP_FORBIDDEN);

		$from = \DateTime::createFromFormat('!Y-m-d', (string) $request->query->get('from', ''));
		$to = \DateTime::createFromFormat('!Y-m-d', (string) $request->query->get('to', ''));
		if ($from === false || $to === false || $to < $from)
			return new JsonResponse(['free' => new \stdClass()]);

		$except = $this->uuid($request->query->get('except')) ? $doctrine->getRepository(Rental::class)->find($request->query->get('except')) : null;
		if ($except instanceof Rental && $except->getOrganization() !== $organization)
			$except = null;

		return new JsonResponse(['free' => (object) $availability->free($organization, $from, $to, $except)]);
	}

	private function uuid(mixed $value): bool
	{
		return is_string($value) && preg_match('/^'.self::UUID.'$/', $value) === 1;
	}
}
