<?php

namespace App\Controller\Rental;

use App\Entity\Organization\Organization;
use App\Entity\Rental\CreateRentalCommand;
use App\Entity\Rental\CreateRentalLineCommand;
use App\Entity\Rental\Enumerators\States;
use App\Entity\Rental\Rental;
use App\Entity\Rental\UpdateRentalCommand;
use App\Form\Rental\RentalType;
use App\Repository\Rental\RentalProductRepository;
use App\Security\OrganizationMemberVoter;
use App\Security\OrganizationScope;
use App\Service\Rental\RentalInvoiceFactory;
use App\Service\Rental\RentalNumberAllocator;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

class RentalCommandController extends AbstractController
{
	private const UUID = '[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}';

	#[Route(path: "/dashboard/rental/new", methods: ["GET", "POST"], name: "rental_new")]
	public function new(Request $request, ManagerRegistry $doctrine, RentalProductRepository $products, OrganizationScope $orgScope, TranslatorInterface $translator, RentalNumberAllocator $numbers): Response
	{
		$c = new CreateRentalCommand();
		$c->organization = array_values($orgScope->organizations())[0] ?? null;
		$c->dateFrom = new \DateTime('today');
		$c->dateTo = new \DateTime('today');
		$c->lineCommands[] = new CreateRentalLineCommand();

		$form = $this->createForm(RentalType::class, $c, [
			'products' => $products->findPriceList($orgScope->ids(null)),
		]);
		$form->handleRequest($request);

		if ($form->isSubmitted() && $form->isValid() && $this->check($form, $c, $c->organization, $translator)) {
			$this->denyAccessUnlessGranted(OrganizationMemberVoter::MEMBER, $c->organization);
			$rental = $this->getUser()->createRental($c);

			// The number is taken and stored in one transaction, so that two rentals never get the same one.
			$doctrine->getManager()->wrapInTransaction(function (EntityManagerInterface $em) use ($rental, $numbers) {
				$rental->assignNumber($numbers->allocate($rental->getOrganization(), $rental->getCreatedOn()));
				$em->persist($rental);
			});

			return $this->redirectToRoute('rental_show', ['id' => $rental->getId()]);
		}

		return $this->render('dashboard/rental/new.html.twig', [
			'form' => $form->createView(),
		]);
	}

	#[Route(path: "/dashboard/rental/{id<".self::UUID.">}/edit", methods: ["GET", "POST"], name: "rental_edit")]
	public function edit(Request $request, Rental $rental, ManagerRegistry $doctrine, RentalProductRepository $products, TranslatorInterface $translator): Response
	{
		$this->denyAccessUnlessGranted(OrganizationMemberVoter::MEMBER, $rental);
		if (!$rental->isEditable()) {
			$this->addFlash('warning', 'rental.not_editable');

			return $this->redirectToRoute('rental_show', ['id' => $rental->getId()]);
		}

		$c = new UpdateRentalCommand();
		$rental->mapTo($c);

		// The organization's price list, and whatever the rental already has from it even if no longer listed.
		$choices = [];
		foreach ($products->findPriceList([$rental->getOrganization()->getId()->toString()]) as $product)
			$choices[$product->getId()->toString()] = $product;
		foreach ($rental->getLines() as $line) {
			if ($line->getProduct() !== null)
				$choices[$line->getProduct()->getId()->toString()] ??= $line->getProduct();
		}

		$form = $this->createForm(RentalType::class, $c, [
			'organization_locked' => true,
			'products' => array_values($choices),
		]);
		$form->handleRequest($request);

		if ($form->isSubmitted() && $form->isValid() && $this->check($form, $c, $rental->getOrganization(), $translator)) {
			$rental->update($c, $this->getUser());
			$doctrine->getManager()->flush();

			return $this->redirectToRoute('rental_show', ['id' => $rental->getId()]);
		}

		return $this->render('dashboard/rental/edit.html.twig', [
			'rental' => $rental,
			'form' => $form->createView(),
		]);
	}

	#[Route(path: "/dashboard/rental/{id<".self::UUID.">}/confirm", methods: ["POST"], name: "rental_confirm")]
	public function confirm(Request $request, Rental $rental, ManagerRegistry $doctrine): Response
	{
		$this->guard($request, $rental);
		if ($rental->getState() == States::quote) {
			$rental->confirm($this->getUser());
			$doctrine->getManager()->flush();
		}

		return $this->redirectToRoute('rental_show', ['id' => $rental->getId()]);
	}

	#[Route(path: "/dashboard/rental/{id<".self::UUID.">}/return", methods: ["POST"], name: "rental_return")]
	public function markReturned(Request $request, Rental $rental, ManagerRegistry $doctrine): Response
	{
		$this->guard($request, $rental);
		$date = \DateTime::createFromFormat('!Y-m-d', (string) $request->request->get('date', ''));
		if ($date === false || $date < $rental->getDateFrom()) {
			$this->addFlash('warning', 'rental.return_needs_date');
		} elseif ($rental->getState() == States::confirmed) {
			$rental->markReturned($date, $this->getUser());
			$doctrine->getManager()->flush();
		}

		return $this->redirectToRoute('rental_show', ['id' => $rental->getId()]);
	}

	#[Route(path: "/dashboard/rental/{id<".self::UUID.">}/reopen", methods: ["POST"], name: "rental_reopen")]
	public function reopen(Request $request, Rental $rental, ManagerRegistry $doctrine): Response
	{
		$this->guard($request, $rental);
		if ($rental->getState() == States::returned) {
			$rental->reopen($this->getUser());
			$doctrine->getManager()->flush();
		}

		return $this->redirectToRoute('rental_show', ['id' => $rental->getId()]);
	}

	#[Route(path: "/dashboard/rental/{id<".self::UUID.">}/cancel", methods: ["POST"], name: "rental_cancel")]
	public function cancel(Request $request, Rental $rental, ManagerRegistry $doctrine): Response
	{
		$this->guard($request, $rental);
		if ($rental->hasLiveInvoice()) {
			$this->addFlash('warning', 'rental.cancel_invoice_first');
		} elseif (in_array($rental->getState(), [States::quote, States::confirmed], true)) {
			$rental->cancel($this->getUser());
			$doctrine->getManager()->flush();
		}

		return $this->redirectToRoute('rental_show', ['id' => $rental->getId()]);
	}

	/**
	 * Writes the invoice for the rental and opens it: it is not issued yet and can still be changed.
	 */
	#[Route(path: "/dashboard/rental/{id<".self::UUID.">}/invoice", methods: ["POST"], name: "rental_invoice")]
	public function invoice(Request $request, Rental $rental, ManagerRegistry $doctrine, RentalInvoiceFactory $factory): Response
	{
		$this->guard($request, $rental);
		if (!$rental->canBeInvoiced()) {
			$this->addFlash('warning', 'rental.cannot_be_invoiced');

			return $this->redirectToRoute('rental_show', ['id' => $rental->getId()]);
		}

		$invoice = $factory->create($rental, $this->getUser());
		$doctrine->getManager()->flush();

		return $this->redirectToRoute('invoice_show', ['id' => $invoice->getId()]);
	}

	private function guard(Request $request, Rental $rental): void
	{
		$this->denyAccessUnlessGranted(OrganizationMemberVoter::MEMBER, $rental);
		if (!$this->isCsrfTokenValid('rental_'.$rental->getId()->toString(), (string) $request->request->get('token', '')))
			throw $this->createAccessDeniedException();
	}

	/**
	 * What the form's own constraints cannot see: the days are in order, every
	 * line can be priced, and its price-list item is the organization's own.
	 */
	private function check(FormInterface $form, CreateRentalCommand $c, ?Organization $organization, TranslatorInterface $translator): bool
	{
		if ($organization === null)
			return false;

		if ($c->dateFrom !== null && $c->dateTo !== null && $c->dateTo < $c->dateFrom)
			$form->get('dateTo')->addError(new FormError($translator->trans('rental.ends_before_it_starts')));

		foreach ($form->get('lineCommands') as $lineForm) {
			/** @var CreateRentalLineCommand $line */
			$line = $lineForm->getData();
			if ($line->product !== null && $line->product->getOrganization() !== $organization)
				$lineForm->get('product')->addError(new FormError($translator->trans('rental.product_of_other_organization')));
			if ($line->product === null && trim((string) $line->name) === '')
				$lineForm->get('name')->addError(new FormError($translator->trans('rental.line_needs_name')));
			if ($line->product === null && ($line->priceFirstDay === null || $line->priceFirstDay === ''))
				$lineForm->get('priceFirstDay')->addError(new FormError($translator->trans('rental.line_needs_price')));
		}

		return $form->isValid();
	}
}
