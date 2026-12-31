<?php

namespace App\Controller\Equipment;

use App\Entity\Equipment\EquipmentItem;
use App\Http\InfiniteListResponder;
use App\Repository\Equipment\EquipmentItemRepository;
use App\Security\OrganizationMemberVoter;
use App\Security\OrganizationScope;
use Knp\Component\Pager\PaginatorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class EquipmentQueryController extends AbstractController
{
	#[Route(path: "/dashboard/equipment", methods: ["GET"], name: "equipment_index")]
	public function index(EquipmentItemRepository $items, Request $request, PaginatorInterface $paginator, InfiniteListResponder $list, OrganizationScope $orgScope): Response
	{
		$organizationIds = $orgScope->ids($request->query->get('organization'));
		$search = trim((string) $request->query->get('q', ''));
		$category = trim((string) $request->query->get('category', ''));
		$status = (string) $request->query->get('status', EquipmentItemRepository::STATUS_ACTIVE);
		if (!in_array($status, [EquipmentItemRepository::STATUS_ACTIVE, EquipmentItemRepository::STATUS_WRITTEN_OFF, EquipmentItemRepository::STATUS_ALL], true))
			$status = EquipmentItemRepository::STATUS_ACTIVE;

		$pagination = $list->paginate($paginator, $items->getFilteredQuery($organizationIds, $search, $category, $status), $request);

		if ($list->isPartial($request)) {
			return $list->json($pagination, 'dashboard/equipment/_rows.html.twig', 'dashboard/equipment/_cards.html.twig', 'items');
		}

		return $this->render('dashboard/equipment/index.html.twig', [
			'pagination' => $pagination,
			'last_page' => $list->lastPage($pagination),
			'totals' => $items->totals($organizationIds, $search, $category, $status),
			'categories' => $items->categories($orgScope->ids(null)),
			'organizations' => $orgScope->organizations(),
			'filter' => [
				'organization' => (string) $request->query->get('organization', ''),
				'q' => $search,
				'category' => $category,
				'status' => $status,
			],
		]);
	}

	#[Route(path: "/dashboard/equipment/{id<[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}>}", methods: ["GET"], name: "equipment_show")]
	public function show(EquipmentItem $item): Response
	{
		$this->denyAccessUnlessGranted(OrganizationMemberVoter::MEMBER, $item);

		return $this->render('dashboard/equipment/show.html.twig', [
			'item' => $item,
			'today' => new \DateTime('today'),
		]);
	}
}
