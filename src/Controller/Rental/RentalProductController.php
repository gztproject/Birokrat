<?php

namespace App\Controller\Rental;

use App\Entity\Organization\Organization;
use App\Entity\Rental\CreateRentalProductCommand;
use App\Entity\Rental\RentalProduct;
use App\Entity\Rental\UpdateRentalProductCommand;
use App\Form\Equipment\SpreadsheetImportType;
use App\Form\Rental\RentalProductType;
use App\Repository\Rental\RentalProductRepository;
use App\Security\OrganizationMemberVoter;
use App\Security\OrganizationScope;
use App\Service\Rental\PriceListImporter;
use App\Service\Rental\PriceListSpreadsheetReader;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The rental price list: what can be hired, own or from a partner, and at what price.
 */
class RentalProductController extends AbstractController
{
	private const UUID = '[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}';

	#[Route(path: "/dashboard/rental/priceList", methods: ["GET"], name: "rentalProduct_index")]
	public function index(Request $request, RentalProductRepository $products, OrganizationScope $orgScope): Response
	{
		$withInactive = $request->query->getBoolean('inactive');
		$list = $products->findPriceList($orgScope->ids($request->query->get('organization')), $withInactive);

		// Own equipment first, then one group per partner the rest is hired from.
		$groups = [];
		foreach ($list as $product) {
			$supplier = $product->getSupplier();
			$key = $supplier?->getId()->toString() ?? '';
			$groups[$key] ??= ['supplier' => $supplier, 'products' => []];
			$groups[$key]['products'][] = $product;
		}

		return $this->render('dashboard/rentalProduct/index.html.twig', [
			'groups' => array_values($groups),
			'count' => count($list),
			'with_inactive' => $withInactive,
		]);
	}

	#[Route(path: "/dashboard/rental/priceList/new", methods: ["GET", "POST"], name: "rentalProduct_new")]
	public function new(Request $request, ManagerRegistry $doctrine, OrganizationScope $orgScope): Response
	{
		$c = new CreateRentalProductCommand();
		$c->organization = array_values($orgScope->organizations())[0] ?? null;

		$form = $this->createForm(RentalProductType::class, $c);
		$form->handleRequest($request);

		if ($form->isSubmitted() && $form->isValid()) {
			$this->denyAccessUnlessGranted(OrganizationMemberVoter::MEMBER, $c->organization);
			$product = $this->getUser()->createRentalProduct($c);

			$em = $doctrine->getManager();
			$em->persist($product);
			$em->flush();

			return $this->redirectToRoute('rentalProduct_index');
		}

		return $this->render('dashboard/rentalProduct/new.html.twig', [
			'form' => $form->createView(),
		]);
	}

	#[Route(path: "/dashboard/rental/priceList/{id<".self::UUID.">}/edit", methods: ["GET", "POST"], name: "rentalProduct_edit")]
	public function edit(Request $request, RentalProduct $product, ManagerRegistry $doctrine): Response
	{
		$this->denyAccessUnlessGranted(OrganizationMemberVoter::MEMBER, $product);
		$c = new UpdateRentalProductCommand();
		$product->mapTo($c);

		$form = $this->createForm(RentalProductType::class, $c, ['organization_locked' => true]);
		$form->handleRequest($request);

		if ($form->isSubmitted() && $form->isValid()) {
			$product->update($c, $this->getUser());
			$doctrine->getManager()->flush();

			return $this->redirectToRoute('rentalProduct_index', $product->isActive() ? [] : ['inactive' => 1]);
		}

		return $this->render('dashboard/rentalProduct/edit.html.twig', [
			'product' => $product,
			'form' => $form->createView(),
		]);
	}

	#[Route(path: "/dashboard/rental/priceList/import", methods: ["GET", "POST"], name: "rentalProduct_import")]
	public function import(Request $request, PriceListSpreadsheetReader $reader, PriceListImporter $importer, TranslatorInterface $translator): Response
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
				$form->get('file')->addError(new FormError($translator->trans('rentalProduct.import.unreadable')));
			}
		}

		return $this->render('dashboard/rentalProduct/import.html.twig', [
			'form' => $form->createView(),
			'result' => $result,
		]);
	}
}
