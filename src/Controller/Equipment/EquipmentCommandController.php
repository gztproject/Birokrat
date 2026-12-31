<?php

namespace App\Controller\Equipment;

use App\Entity\Equipment\CreateEquipmentItemCommand;
use App\Entity\Equipment\EquipmentItem;
use App\Entity\Equipment\UpdateEquipmentItemCommand;
use App\Entity\Organization\Organization;
use App\Form\Equipment\EquipmentItemType;
use App\Form\Equipment\SpreadsheetImportType;
use App\Repository\Equipment\EquipmentItemRepository;
use App\Repository\Rental\RentalProductRepository;
use App\Security\OrganizationMemberVoter;
use App\Security\OrganizationScope;
use App\Service\Equipment\EquipmentImporter;
use App\Service\Equipment\InventorySpreadsheetReader;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

class EquipmentCommandController extends AbstractController
{
	private const UUID = '[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}';

	#[Route(path: "/dashboard/equipment/new", methods: ["GET", "POST"], name: "equipment_new")]
	public function new(Request $request, ManagerRegistry $doctrine, EquipmentItemRepository $items, RentalProductRepository $products, OrganizationScope $orgScope, TranslatorInterface $translator): Response
	{
		$c = new CreateEquipmentItemCommand();
		$c->purchaseDate = new \DateTime('today');
		$c->organization = array_values($orgScope->organizations())[0] ?? null;

		$form = $this->createForm(EquipmentItemType::class, $c, [
			'products' => $this->ownProducts($products, $orgScope),
		]);
		$form->handleRequest($request);

		if ($form->isSubmitted() && $form->isValid() && $this->check($form, $c, $c->organization, null, $items, $translator)) {
			$this->denyAccessUnlessGranted(OrganizationMemberVoter::MEMBER, $c->organization);
			$item = $this->getUser()->createEquipmentItem($c);

			$em = $doctrine->getManager();
			$em->persist($item);
			$em->flush();

			return $this->redirectToRoute('equipment_show', ['id' => $item->getId()]);
		}

		return $this->render('dashboard/equipment/new.html.twig', [
			'form' => $form->createView(),
			'categories' => $items->categories($orgScope->ids(null)),
		]);
	}

	#[Route(path: "/dashboard/equipment/{id<".self::UUID.">}/edit", methods: ["GET", "POST"], name: "equipment_edit")]
	public function edit(Request $request, EquipmentItem $item, ManagerRegistry $doctrine, EquipmentItemRepository $items, RentalProductRepository $products, OrganizationScope $orgScope, TranslatorInterface $translator): Response
	{
		$this->denyAccessUnlessGranted(OrganizationMemberVoter::MEMBER, $item);
		$c = new UpdateEquipmentItemCommand();
		$item->mapTo($c);

		$form = $this->createForm(EquipmentItemType::class, $c, [
			'organization_locked' => true,
			'products' => $this->ownProducts($products, $orgScope, $item->getOrganization()),
		]);
		$form->handleRequest($request);

		if ($form->isSubmitted() && $form->isValid() && $this->check($form, $c, $item->getOrganization(), $item, $items, $translator)) {
			$item->update($c, $this->getUser());
			$doctrine->getManager()->flush();

			return $this->redirectToRoute('equipment_show', ['id' => $item->getId()]);
		}

		return $this->render('dashboard/equipment/edit.html.twig', [
			'item' => $item,
			'form' => $form->createView(),
			'categories' => $items->categories($orgScope->ids(null)),
		]);
	}

	#[Route(path: "/dashboard/equipment/{id<".self::UUID.">}/writeOff", methods: ["POST"], name: "equipment_write_off")]
	public function writeOff(Request $request, EquipmentItem $item, ManagerRegistry $doctrine): Response
	{
		$this->denyAccessUnlessGranted(OrganizationMemberVoter::MEMBER, $item);
		if (!$this->isCsrfTokenValid('equipment_'.$item->getId()->toString(), (string) $request->request->get('token', '')))
			throw $this->createAccessDeniedException();

		$date = \DateTime::createFromFormat('!Y-m-d', (string) $request->request->get('date', ''));
		if ($date === false) {
			$this->addFlash('warning', 'equipment.write_off_needs_date');
		} elseif (!$item->isWrittenOff()) {
			$item->writeOff($date, mb_substr(trim((string) $request->request->get('reason', '')), 0, 255), $this->getUser());
			$doctrine->getManager()->flush();
		}

		return $this->redirectToRoute('equipment_show', ['id' => $item->getId()]);
	}

	#[Route(path: "/dashboard/equipment/{id<".self::UUID.">}/restore", methods: ["POST"], name: "equipment_restore")]
	public function restore(Request $request, EquipmentItem $item, ManagerRegistry $doctrine): Response
	{
		$this->denyAccessUnlessGranted(OrganizationMemberVoter::MEMBER, $item);
		if (!$this->isCsrfTokenValid('equipment_'.$item->getId()->toString(), (string) $request->request->get('token', '')))
			throw $this->createAccessDeniedException();

		if ($item->isWrittenOff()) {
			$item->restore($this->getUser());
			$doctrine->getManager()->flush();
		}

		return $this->redirectToRoute('equipment_show', ['id' => $item->getId()]);
	}

	#[Route(path: "/dashboard/equipment/{id<".self::UUID.">}/delete", methods: ["POST"], name: "equipment_delete")]
	public function delete(Request $request, EquipmentItem $item, ManagerRegistry $doctrine): Response
	{
		$this->denyAccessUnlessGranted(OrganizationMemberVoter::MEMBER, $item);
		if (!$this->isCsrfTokenValid('equipment_'.$item->getId()->toString(), (string) $request->request->get('token', '')))
			throw $this->createAccessDeniedException();

		$em = $doctrine->getManager();
		$em->remove($item);
		$em->flush();
		$this->addFlash('success', 'equipment.deleted');

		return $this->redirectToRoute('equipment_index');
	}

	#[Route(path: "/dashboard/equipment/import", methods: ["GET", "POST"], name: "equipment_import")]
	public function import(Request $request, InventorySpreadsheetReader $reader, EquipmentImporter $importer, TranslatorInterface $translator): Response
	{
		$form = $this->createForm(SpreadsheetImportType::class);
		$form->handleRequest($request);
		$result = null;

		if ($form->isSubmitted() && $form->isValid()) {
			/** @var Organization $organization */
			$organization = $form->get('organization')->getData();
			$this->denyAccessUnlessGranted(OrganizationMemberVoter::MEMBER, $organization);
			/** @var UploadedFile $file */
			$file = $form->get('file')->getData();

			try {
				$sheet = $reader->read($file->getPathname(), $file->getClientOriginalExtension());
				$result = $importer->import($organization, $sheet['items'], $this->getUser()) + ['warnings' => $sheet['warnings']];
			} catch (\InvalidArgumentException $e) {
				$form->get('file')->addError(new FormError($translator->trans('equipment.import.unreadable')));
			}
		}

		return $this->render('dashboard/equipment/import.html.twig', [
			'form' => $form->createView(),
			'result' => $result,
		]);
	}

	/**
	 * What the form's own constraints cannot see: the inventory number is the
	 * organization's own, and so is the price-list item.
	 */
	private function check(FormInterface $form, CreateEquipmentItemCommand $c, ?Organization $organization, ?EquipmentItem $item, EquipmentItemRepository $items, TranslatorInterface $translator): bool
	{
		if ($organization === null)
			return false;

		$number = trim((string) $c->inventoryNumber);
		if ($number !== '' && $items->inventoryNumberTaken($organization, $number, $item))
			$form->get('inventoryNumber')->addError(new FormError($translator->trans('equipment.inventory_number_taken')));

		if ($c->rentalProduct !== null && $c->rentalProduct->getOrganization() !== $organization)
			$form->get('rentalProduct')->addError(new FormError($translator->trans('equipment.product_of_other_organization')));

		return $form->isValid();
	}

	/**
	 * The price-list items equipment can be rented out as: the organization's own, not what it hires from partners.
	 *
	 * @return \App\Entity\Rental\RentalProduct[]
	 */
	private function ownProducts(RentalProductRepository $products, OrganizationScope $orgScope, ?Organization $organization = null): array
	{
		$ids = $organization !== null ? [$organization->getId()->toString()] : $orgScope->ids(null);

		return array_values(array_filter(
			$products->findPriceList($ids, true),
			static fn ($product) => !$product->isCrossRent(),
		));
	}
}
