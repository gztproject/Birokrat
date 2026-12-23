<?php 
namespace App\Controller\Invoice;

use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use App\Entity\Invoice\Invoice;
use App\Repository\Invoice\InvoiceRepository;
use App\Repository\Invoice\InvoiceItemRepository;
use Symfony\Component\Form\Extension\Core\DataTransformer\NumberToLocalizedStringTransformer;
use App\Entity\Invoice\InvoiceNumberFactory;
use App\Entity\Organization\Organization;
use Qipsius\TCPDFBundle\Controller\TCPDFController;
use Exception;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Contracts\Translation\TranslatorInterface;
use Knp\Component\Pager\PaginatorInterface;
use App\Entity\Invoice\InvoicePdfFactory;
use App\Http\InfiniteListResponder;
use App\Security\OrganizationVoter;
use App\Security\OrganizationMemberVoter;
use App\Entity\Invoice\Enumerators\States;
use App\Service\Invoice\EslogExportException;
use App\Service\Invoice\EslogInvoiceWriter;
use Symfony\Component\HttpFoundation\HeaderUtils;

class InvoiceQueryController extends AbstractController
{    
    #[Route(path: "/dashboard/invoice", methods: ["GET"], name: "invoice_index")]
	public function index(InvoiceRepository $invoices, Request $request, PaginatorInterface $paginator, InfiniteListResponder $list): Response
    {   		
    	$queryBuilder = $invoices->getQuery($this->getUser());
    	$pagination = $list->paginate($paginator, $queryBuilder, $request);

    	if ($list->isPartial($request)) {
    		return $list->json($pagination, 'dashboard/invoice/_rows.html.twig', 'dashboard/invoice/_cards.html.twig', 'invoices');
    	}

    	return $this->render('dashboard/invoice/index.html.twig', [
    			'pagination' => $pagination,
    			'last_page' => $list->lastPage($pagination),
    	]);
    } 
    
    #[Route(path: "/dashboard/invoice/getNewNumber", methods: ["POST"], name: "invoice_getNewNumber")]
    public function getNewNumber(Request $request, ManagerRegistry $doctrine): JsonResponse
    {   
    	$issuer = $doctrine->getRepository(Organization::class)->findOneBy(['id'=>$request->request->get('issuerId', null)]);
    	if (!$issuer instanceof Organization || !$this->isGranted(OrganizationVoter::SHOW, $issuer)) {
    		return $this->issuerNotAccessible();
    	}
    	$dateOfIssue = new \Datetime($request->request->get('dateOfIssue', 'now'));
    	$state = $request->request->get('state', 10);
    	try {
    		$data = InvoiceNumberFactory::factory($issuer, $state, $dateOfIssue, $doctrine)->generate();
    		$status = "ok";
    	} 
    	catch (Exception $e) 
    	{
    		$status = "error";
    		$data = $e->getMessage();    				
    	}
    	
    	return new JsonResponse(
    			array(
    					array(
    							'status'=>$status,
    							'data'=>array(
    									$data
    									)
    							)
    					)
    			);
    }
    
    #[Route(path: "/dashboard/invoice/getDefaultDueInDays", methods: ["POST"], name: "invoice_getDefaultDueInDays")]
    public function getDefaultDueInDays(Request $request, ManagerRegistry $doctrine): JsonResponse
    {    	
    	$issuer = $doctrine->getRepository(Organization::class)->findOneBy(['id'=>$request->request->get('issuerId', null)]);
    	if (!$issuer instanceof Organization || !$this->isGranted(OrganizationVoter::SHOW, $issuer)) {
    		return $this->issuerNotAccessible();
    	}
    	try {
    		$data = $issuer->getOrganizationSettings()!=null?$issuer->getOrganizationSettings()->getDefaultPaymentDueIn():15;
    		$status = "ok";
    	}
    	catch (Exception $e)
    	{
    		$status = "error";
    		$data = $e->getMessage();
    	}
    	
    	return new JsonResponse(
    			array(
    					array(
    							'status'=>$status,
    							'data'=>array(
    									$data
    							)
    					)
    			)
    			);
    }

    /**
     * Lines the issuer has invoiced before, for the suggestions in the invoice form.
     */
    #[Route(path: "/dashboard/invoice/getItemSuggestions", methods: ["POST"], name: "invoice_getItemSuggestions")]
    public function getItemSuggestions(Request $request, ManagerRegistry $doctrine, InvoiceItemRepository $items): JsonResponse
    {
    	$issuer = $doctrine->getRepository(Organization::class)->findOneBy(['id'=>$request->request->get('issuerId', null)]);
    	// These are the contents of the issuer's invoices: the same check as for opening one.
    	if (!$issuer instanceof Organization || !$this->isGranted(OrganizationMemberVoter::MEMBER, $issuer)) {
    		return $this->issuerNotAccessible();
    	}

    	// The price as the form's own price field writes it, so that a suggestion put into
    	// the field is read back as the same number.
    	$priceFormat = new NumberToLocalizedStringTransformer();
    	$data = array_map(
    			static fn (array $line): array => [
    					'name' => $line['name'],
    					'unit' => $line['unit'],
    					'price' => $priceFormat->transform((float) $line['price']),
    			],
    			$items->findSuggestions($issuer)
    	);

    	return new JsonResponse(
    			array(
    					array(
    							'status'=>'ok',
    							'data'=>$data
    					)
    			)
    	);
    }

    private function issuerNotAccessible(): JsonResponse
    {
    	return new JsonResponse(
    			array(
    					array(
    							'status'=>'error',
    							'data'=>array(
    									'Issuer not found.'
    							)
    					)
    			),
    			Response::HTTP_FORBIDDEN
    	);
    }
    
    #[Route(path: "/dashboard/invoice/{id<[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}>}/pdf", methods: ["GET"], name: "invoice_pdf")]
    public function getPdf(Invoice $invoice, TCPDFController $tcpdf, TranslatorInterface $translator): Response
    {
    	$this->denyAccessUnlessGranted(OrganizationMemberVoter::MEMBER, $invoice);
    	$content = InvoicePdfFactory::factory($invoice, $translator, $tcpdf, 'S', false, $this->getParameter('signatures_directory'))->generate();

    	return new Response((string) $content, 200, [
    		'Content-Type' => 'application/pdf',
    		'Content-Disposition' => 'inline; filename="invoice.pdf"',
    	]);
    }
    
    /**
     * The issued invoice as an e-SLOG 2.0 e-invoice, to be handed to whoever delivers it.
     */
    #[Route(path: "/dashboard/invoice/{id<[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}>}/eslog", methods: ["GET"], name: "invoice_eslog")]
    public function getEslog(Invoice $invoice, EslogInvoiceWriter $writer): Response
    {
    	$this->denyAccessUnlessGranted(OrganizationMemberVoter::MEMBER, $invoice);
    	if (!in_array($invoice->getState(), [States::issued, States::paid], true)) {
    		throw $this->createNotFoundException();
    	}

    	try {
    		$xml = $writer->write($invoice);
    	} catch (EslogExportException $e) {
    		$this->addFlash('warning', $e->getMessage());

    		return $this->redirectToRoute('invoice_show', ['id' => $invoice->getId()]);
    	}

    	$response = new Response($xml, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    	$response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, EslogInvoiceWriter::fileName($invoice)));

    	return $response;
    }
    
    #[Route(path: "/dashboard/invoice/{id<[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}>}/print", methods: ["GET"], name: "invoice_print")]
    public function print(Invoice $invoice, TCPDFController $tcpdf, TranslatorInterface $translator): Response
    {
    	$this->denyAccessUnlessGranted(OrganizationMemberVoter::MEMBER, $invoice);
    	$content = InvoicePdfFactory::factory($invoice, $translator, $tcpdf, 'S', true, $this->getParameter('signatures_directory'))->generate();

    	return new Response((string) $content, 200, [
    		'Content-Type' => 'application/pdf',
    		'Content-Disposition' => 'inline; filename="invoice.pdf"',
    	]);
    }
    
    #[Route(path: "/dashboard/invoice/{id<[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}>}/show", methods: ["GET"], name: "invoice_show")]
    public function show(Invoice $invoice): Response
    {
    	$this->denyAccessUnlessGranted(OrganizationMemberVoter::MEMBER, $invoice);
    	return $this->render('dashboard/invoice/show.html.twig', [
    			'invoice' => $invoice
    	]);    	    	
    }
}