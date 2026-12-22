<?php 
namespace App\Controller\IncomingInvoice;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use App\Entity\IncomingInvoice\IncomingInvoice;
use App\Form\IncomingInvoice\IncomingInvoiceType;
use App\Entity\IncomingInvoice\CreateIncomingInvoiceCommand;
use App\Entity\IncomingInvoice\UpdateIncomingInvoiceCommand;
use App\Entity\Transaction\Transaction;
use App\Service\Ledger\BankFeeFactory;
use App\Entity\Settings\MissingOrganizationSettingsException;
use App\Service\Organization\MissingOrganizationSettingsNotice;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Form\FormError;
use Symfony\Contracts\Translation\TranslatorInterface;


class IncomingInvoiceCommandController extends AbstractController
{    
       
    #[Route(path: "/dashboard/incomingInvoice/new", methods: ["GET", "POST"], name: "incomingInvoice_new")]
    public function new(Request $request, ManagerRegistry $doctrine, BankFeeFactory $bankFees, MissingOrganizationSettingsNotice $settingsNotice, TranslatorInterface $translator): Response
    {
    	$c = new CreateIncomingInvoiceCommand();
    	
    	$form = $this->createForm(IncomingInvoiceType::class, $c, [
    			'organizations' => array_values($this->getUser()->getOrganizations()->toArray()),
    	]);
    	
    	$form->handleRequest($request);
    	$missingSettings = null;

    	if ($form->isSubmitted()) {
    		// Paid on receipt is booked straight to cash or the bank account, so it has to say which.
    		if ($c->paidOnSpot && $c->paymentMethod === null) {
    			$form->get('paymentMethod')->addError(new FormError($translator->trans('Choose a payment method.', [], 'validators')));
    		}
    		// The form hides the due date for an invoice paid on receipt: it fell due the day it was issued.
    		if ($c->dueDate === null && $c->paidOnSpot && $c->dateOfIssue instanceof \DateTimeInterface) {
    			$c->dueDate = \DateTime::createFromInterface($c->dateOfIssue);
    		}
    		if ($c->dueDate === null && !$c->paidOnSpot) {
    			$form->get('dueDate')->addError(new FormError($translator->trans('Enter a due date.', [], 'validators')));
    		}
    	}
    	
    	if ($form->isSubmitted() && $form->isValid()) {
    		$c->scanFilename = $this->storeIncomingInvoiceScan($form->get('scan')->getData());
    		try {
    			$invoice = $this->getUser()->createIncomingInvoice($c);
    			$allocations = $c->allocations ?? [];
    			if($c->paidOnSpot)
    				$transactions = $invoice->setReceivedAndPaid(new \DateTime('now'), $this->getUser(), $c->paymentMethod, $c->debitKonto, $allocations);
    			else
    				$transactions = $invoice->setReceived(new \DateTime('now'), $this->getUser(), $c->debitKonto, $allocations);

    			$em = $doctrine->getManager();
    			$em->persist($invoice);
    			BankFeeFactory::persist($em, $transactions);
    			$fee = $bankFees->createIfNeeded($invoice->getRecepient(), new \DateTime('now'), $c->bankCost ?? 0, $this->getUser(), $invoice, $transactions[0]);
    			if ($fee) {
    				$em->persist($fee);
    			}
    			$em->flush();

    			return $this->redirectToRoute('incomingInvoice_show', array('id'=> $invoice->getId()));
    		} catch (MissingOrganizationSettingsException $e) {
    			// Nothing was saved: show the form again, as entered, with what the organization lacks.
    			$this->discardIncomingInvoiceScan($c->scanFilename);
    			$c->scanFilename = null;
    			$missingSettings = $settingsNotice->view($e);
    		}
    	}
    	
    	return $this->render('dashboard/incomingInvoice/new.html.twig', [
    			'form' => $form->createView(),
    			'missing_settings' => $missingSettings,
    	]);
    }
    
    #[Route(path: "/dashboard/incomingInvoice/{id<[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}>}/clone", methods: ["GET", "POST"], name: "incomingInvoice_clone")]
    public function clone(Request $request, IncomingInvoice $invoice, ManagerRegistry $doctrine, MissingOrganizationSettingsNotice $settingsNotice): Response
    {
    	if (!$this->getUser()->belongsTo($invoice->getRecepient()))
    		throw $this->createNotFoundException();

    	$clone = $invoice->clone($this->getUser());
    	
    	$c = new UpdateIncomingInvoiceCommand();
    	$clone->mapTo($c);
    	
    	
    	$form = $this->createForm(IncomingInvoiceType::class, $c, [
    			'organizations' => array_values($this->getUser()->getOrganizations()->toArray()),
    	]);
    	
    	$form->handleRequest($request);
    	$missingSettings = null;
    	
    	if ($form->isSubmitted() && $form->isValid()) {
    		$uploaded = $this->storeIncomingInvoiceScan($form->get('scan')->getData());
    		if ($uploaded) {
    			$c->scanFilename = $uploaded;
    		}
    		try {
    			$clone->update($c, $this->getUser());
    			$transactions = $clone->setReceived(new \DateTime('now'), $this->getUser(), $c->debitKonto ?? null, $c->allocations ?? []);
    			$em = $doctrine->getManager();

    			$em->persist($clone);
    			BankFeeFactory::persist($em, $transactions);
    			$em->flush();

    			return $this->redirectToRoute('incomingInvoice_show', array('id'=> $clone->getId()));
    		} catch (MissingOrganizationSettingsException $e) {
    			// Only the scan uploaded with this attempt goes; one copied from the original invoice stays.
    			$this->discardIncomingInvoiceScan($uploaded);
    			$missingSettings = $settingsNotice->view($e);
    		}
    	}
    	
    	return $this->render('dashboard/incomingInvoice/edit.html.twig', [
    			'invoice' => $clone,
    			'form' => $form->createView(),
    			'missing_settings' => $missingSettings,
    	]);
    }

    /** Removes a scan stored for an invoice that was then not saved, so it is not left behind unowned. */
    private function discardIncomingInvoiceScan(?string $filename): void
    {
    	if (!$filename) {
    		return;
    	}
    	$path = $this->getParameter('incoming_scans_directory').'/'.basename($filename);
    	if (is_file($path)) {
    		@unlink($path);
    	}
    }

    private function storeIncomingInvoiceScan(?UploadedFile $scanFile): ?string
    {
    	if (!$scanFile) {
    		return null;
    	}

    	$originalFilename = pathinfo($scanFile->getClientOriginalName(), PATHINFO_FILENAME);
    	$safeFilename = transliterator_transliterate('Any-Latin; Latin-ASCII; [^A-Za-z0-9_] remove; Lower()', $originalFilename);
    	$newFilename = $safeFilename.'-'.uniqid().'.'.$scanFile->guessExtension();
    	$directory = $this->getParameter('incoming_scans_directory');
    	if (!is_dir($directory)) {
    		mkdir($directory, 0775, true);
    	}

    	try {
    		$scanFile->move(
    			$directory,
    			$newFilename
    		);
    	} catch (FileException $e) {
    		$this->addFlash('warning', 'File Exception: '.$e->getMessage());
    		return null;
    	}

    	return $newFilename;
    }
    
       
    #[Route(path: "/dashboard/incomingInvoice/pay", methods: ["POST"], name: "incomingInvoice_pay")]
    public function pay(Request $request, ManagerRegistry $doctrine, BankFeeFactory $bankFees): Response
    {
    	$date = new \DateTime($request->request->get('date', null));    	

    	$doctrine->getManager()->wrapInTransaction(function (EntityManagerInterface $entityManager) use ($request, $bankFees, $date): void {
    		$invoice = $this->lockOwnInvoice($entityManager, $request->request->get('id', null));
    		$transaction = $invoice->setPaid($date, $this->getUser(), $request->request->get('mode', null));

    		$entityManager->persist($invoice);
    		$entityManager->persist($transaction);
    		$fee = $bankFees->createIfNeeded($invoice->getRecepient(), $date, $request->request->get('bankCost', 0), $this->getUser(), $invoice, $transaction);
    		if ($fee) {
    			$entityManager->persist($fee);
    		}
    	});

    	return $this->redirectToRoute('incomingInvoice_index');
    }

    #[Route(path: "/dashboard/incomingInvoice/reject", methods: ["POST"], name: "incomingInvoice_reject")]
    public function reject(Request $request, ManagerRegistry $doctrine): Response
    {
    	$doctrine->getManager()->wrapInTransaction(function (EntityManagerInterface $entityManager) use ($request): void {
    		$invoice = $this->lockOwnInvoice($entityManager, $request->request->get('id', null));
    		$posted = $entityManager->getRepository(Transaction::class)->findBy(['incomingInvoice' => $invoice]);
    		$reversals = $invoice->reject($request->request->get('reason', ""), $this->getUser(), $posted);

    		$entityManager->persist($invoice);
    		BankFeeFactory::persist($entityManager, $reversals);
    	});

    	return $this->redirectToRoute('incomingInvoice_index');
    }

    /**
     * Loads the invoice with a row lock so concurrent pay/reject requests see each other's state and journal lines.
     * Must be called inside a transaction. Membership is checked after the lock so foreign bills stay 404.
     */
    private function lockOwnInvoice(EntityManagerInterface $entityManager, mixed $id): IncomingInvoice
    {
    	if (!is_string($id) || !Uuid::isValid($id)) {
    		throw $this->createNotFoundException();
    	}
    	$invoice = $entityManager->find(IncomingInvoice::class, $id, LockMode::PESSIMISTIC_WRITE);
    	if (!$invoice instanceof IncomingInvoice || !$this->getUser()->belongsTo($invoice->getRecepient())) {
    		throw $this->createNotFoundException();
    	}

    	return $invoice;
    }
    
    //ToDo: Add a refund handler...
}
