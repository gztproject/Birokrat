<?php

namespace App\Entity\Invoice;

use App\Money\MoneyFormatter;
use App\Pdf\IssuerLogo;
use App\Formatting\SlovenianFormat;
use Symfony\Contracts\Translation\TranslatorInterface;
use Qipsius\TCPDFBundle\Controller\TCPDFController;

class InvoicePdfFactory
{
	private $__invoice = null;
	private $__translator = null;
	private $__tcpdf = null;
	private $__dest = null;
	private $__print = false;
	private $__signaturesDirectory = null;

	public function __construct(Invoice $invoice, TranslatorInterface $translator, TCPDFController $tcpdf, string $dest, bool $print = false, ?string $signaturesDirectory = null)
   	{
   		$this->__invoice = $invoice;
   		$this->__translator = $translator;
   		$this->__tcpdf = $tcpdf;
   		$this->__dest = $dest;
   		$this->__print = $print;
   		$this->__signaturesDirectory = $signaturesDirectory;
   	}

   	/**
   	 * 
   	 * @param Invoice $invoice
   	 * @param TranslatorInterface $translator
   	 * @param TCPDFController $tcpdf
   	 * @param string $dest (Inline, Download, String, Email); file destinations are not supported
   	 * @return InvoicePdfFactory
   	 */
   	public static function factory(Invoice $invoice, TranslatorInterface $translator, TCPDFController $tcpdf, string $dest = "I", bool $print = false, ?string $signaturesDirectory = null): InvoicePdfFactory
   	{
   		$validDests = array('I', 'D', 'S', 'E');
   		return new InvoicePdfFactory($invoice, $translator, $tcpdf, in_array($dest, $validDests) ? $dest : 'I', $print, $signaturesDirectory);
   	}

   	public function generate()
   	{
   		$title = $this->__translator->trans('title.invoice').' '.$this->__invoice->getNumber();
   		
   		$pdf = $this->__tcpdf->create(PDF_PAGE_ORIENTATION, PDF_UNIT, PDF_PAGE_FORMAT, true, 'utf-8', false);
   		
   		// set document information
   		$pdf->SetCreator(PDF_CREATOR);
   		$pdf->SetAuthor($this->__invoice->getCreatedBy()->getFullname());
   		$pdf->SetTitle($title);
   		$pdf->SetSubject($this->__invoice->getNumber());
   		$pdf->SetKeywords($this->__translator->trans('title.invoice').','.$this->__invoice->getNumber());
   		
   		// remove default header/footer
   		$pdf->setPrintHeader(false);
   		$pdf->setPrintFooter(false);
   		
   		// set default monospaced font
   		$pdf->SetDefaultMonospacedFont(PDF_FONT_MONOSPACED);
   		
   		// set margins
   		$pdf->SetMargins(PDF_MARGIN_LEFT, PDF_MARGIN_TOP, PDF_MARGIN_RIGHT);
   		
   		// set auto page breaks
   		$pdf->SetAutoPageBreak(TRUE, PDF_MARGIN_BOTTOM);
   		
   		// set image scale factor
   		$pdf->setImageScale(PDF_IMAGE_SCALE_RATIO);
   		
   		// ---------------------------------------------------------
   		
   		// set font
   		$pdf->SetFont('dejavusans', '', 10);
   		
   		// add a page
   		$pdf->AddPage();
   		//ToDo: Get from OrganizationSettings
   		//$imgdata = base64_decode('iVBORw0KGgoAAAANSUhEUgAAASwAAAEsCAYAAAB5fY51AAAABHNCSVQICAgIfAhkiAAABuNJREFUeJzt3V1z2joUhlGT6f//ydG5aJlyCGmMv6RXe62ZXjZxGPSwZWy4tdbaAhDgo/cBAKwlWEAMwQJiCBYQQ7CAGIIFxBAsIIZgATEEC4ghWEAMwQJiCBYQQ7CAGIIFxBAsIIZgATEEC4ghWEAMwQJiCBYQQ7CAGIIFxBAsIIZgATEEC4ghWEAMwQJiCBYQQ7CAGIIFxBAsIIZgATEEC4ghWEAMwQJiCBYQQ7CAGIIFxBAsIIZgATEEC4ghWEAMwQJiCBYQQ7CAGIIFxBAsIMav3gfAsnzcbrv+/2drBx0JjO3Wmmf7lfbGaS0RY0aCdbKrAvUTAWMGgnWSUUL1iniRSrAONHKkviNeJBGsAySG6plwkUCwdpohVs/Ei1EJ1kYzhuqZcDEaF45uUCFWy1Ln7ySHC0ffYAFDXyaslcQK+jNhrXB2rLacKxJQKhKsH5wRhiNOZr/6GSLG7ATrH44OwNnvuj3+fPFiRoL1jSMXfI/LA8SLGQnWC0ct8FGuY7ofh3CRzruEJxklVo8+WxvyuGAtE9aTCh+mZ+IilQnrQYVYPTJxkUawDpK88JOPnVoE648909UMC960RQLBWsTq0Wx/D3MRLL4QLUZV/vOwTFeQw4S1kVjB9UoHy3VIkKV0sLYyXUEfggXEKBusrdtB0xX0UzZYQB7BeoPpCvoqGSzvDkKmksHawnQF/QkWEEOwgBjlguX8FeQqF6wtnL+CMQgWEEOwgBiCBcQQLCBGqWBteYfQCXcYR6lgAdkEC4ghWEAMwQJiCBYQQ7CAGL96HwBf3d64/MKt3Ou5RCWfYA3otixLW8QIntkSDuoeLeAvwRqYaMH/CdbgRAv+EqwAogW/CRYQQ7BCmLJAsKKIFtUJ1g9G+5Yd0aIywQokWlRVKlipt2a0F/+WRbSox605AxIieK3UhAVkM2ENqJ20dU3+Eo7R3vygDxPWChZLX0c8/qOEl30Ei6GJFY/KBcuTF3KVCxY5TFc8E6yVnMe6lljximAxHC8OfKdksLa+8lpIOUxXcyoZLMZlK8i/CNabTFnnESt+UjZYntiQp2yw9jBlHc90xRqlg+UJPgaxYq3SwdrDlHUMjyPvKB+sPa/MFtsYTFd1lA8W/dgK8i7BWkxZPYgVWwjWAUQLriFYf+x9tRat9UxXbCVYBxKtn4kVewjWgyMWwsftJlzf8Liwl2A9OerV2+I8h+mqNsF64choCddvtoIcwdd8XeC+WHstuN7RFCuOIljf+Gzt8IV+Zbh6RwrOcGtnfWvnJK5Y+CNfuDrC5R6mK+4Ea4XK00rvmIoVj5x0X+GzNQvnTZUjz3kE6w2idS2PN89sCTeoMD3YCjIi7xJucF9MM4ZrhJPs8B1bwh1mmgJGOk83ynEwHlvCgyROFkeHwVaQswnWCUaO11lBECuu4BzWCUY7xyUEzMKEdaGrAnZ1oExXXEWwOtu72HsvdLHiSraEnSUv1lG2vNThsga6Sg421xMsNrEVpAfB4m1iRS+CBcQQLN5iuqInwWI1saI3wWIVlzAwAsHiMqYr9hIsfmQryCjcmjMx27hziG8/JiwghmABMQQLiCFYQAzBAmIIFhBDsIAYggXEECwghmABMQQLiOFewuKuvLF56+9y7x53JqzCfAoDaQSrKJ/kQCLBYjPTFVcTrIJsBUklWMWIFckEC4ghWIWYrkgnWEWIFTMQrAJcwsAsBItVTFeMQLAmZyvITARrYmLFbAQLiCFYkzJdMSPBmpBYMSvBmoxLGJiZYPGF6YpRCdZEbAWZnWBNQqyoQLCAGII1AdMVVQhWOLGiEsEK5hIGqhGs4kxXJBGsULaCVCRYgWwFqUqwijJdkUiwwtgKUtmtNc/eJLaD+wl2LhMWEEOwgBiCBcQQLCCGYAExBAuIIVhADMECYggWEEOwgBiCBcQQLCCGYAExfFoDl9n6SRM+XYE7ExYQQ7CAGIIFxBAsIIZgATEEC4ghWEAMwQJiCBYQQ7CAGIIFxBAsIIZgATEEC4ghWEAMwQJiCBYQQ7CAGIIFxBAsIIZgATEEC4ghWEAMwQJiCBYQQ7CAGIIFxBAsIIZgATEEC4ghWEAMwQJiCBYQQ7CAGIIFxBAsIIZgATEEC4ghWEAMwQJiCBYQQ7CAGIIFxBAsIIZgATEEC4hxa6213gcBsIYJC4ghWEAMwQJiCBYQQ7CAGIIFxBAsIIZgATEEC4ghWEAMwQJiCBYQQ7CAGIIFxBAsIIZgATEEC4ghWEAMwQJiCBYQQ7CAGIIFxBAsIIZgATEEC4ghWEAMwQJiCBYQQ7CAGIIFxBAsIIZgATEEC4ghWEAMwQJiCBYQQ7CAGIIFxBAsIIZgATH+Ayo4+vg8pm3EAAAAAElFTkSuQmCC==');
   		$imgdata = IssuerLogo::png();
   		
   		//Image( $file, $x = '', $y = '', $w = 0, $h = 0, $type = '', $link = '', $align = '', $resize = false, $dpi = 300, $palign = '', $ismask = false, $imgmask = false,
   		//$border = 0, $fitbox = false, $hidden = false, $fitonpage = false, $alt = false, $altimgs = array() )
   		//$pdf->Image('@'.$imgdata, '', '', 20, 20, 'png', '', 'T');
   		$pdf->Image('@'.$imgdata, '', '', 11, 25, 'png', '', 'T');
   		
   		// TCPDF fetches remote resources referenced by markup, so stored values must never become tags.
   		$name = self::escapeHtml($this->__invoice->getIssuerName());
   		$address = "";
   		for($i = 0; $i<count($this->__invoice->getIssuerFormattedAddress())-1; $i++)
   		{
   			if($address != "")	$address.= '<br>';
   			$address .= self::escapeHtml($this->__invoice->getIssuerFormattedAddress()[$i]);
   		}
   		$html = "<h2>$name</h2></br><b>$address</b>";
   		$pdf->writeHTMLCell(80,'','','',$html, 0);
   		$pdf->SetFontSize(8);
   		//MultiCell( $w, $h, $txt, $border = 0, $align = 'J', $fill = false, $ln = 1, $x = '', $y = '', $reseth = true, $stretch = 0,
   		//	$ishtml = false, $autopadding = true, $maxh = 0, $valign = 'T', $fitcell = false )
   		$pdf->MultiCell(20, '', "WWW:\nE-mail:\nGSM:\n".$this->__translator->trans('label.taxNumber').":\nTRR:\nBIC:", 0, 'R', 0, 0);
   		
   		$orgData = $this->__invoice->getIssuer()->getWww() . "\n";
   		$orgData .= $this->__invoice->getIssuer()->getEmail(). "\n";
   		$orgData .= $this->__invoice->getIssuer()->getMobile(). "\n";
   		$orgData .= $this->__invoice->getIssuerTaxNumber(). "\n";
   		$orgData .= $this->__invoice->getIssuerAccountNumber(). "\n";
   		$orgData .= $this->__invoice->getIssuerBic(). "\n";
   		$pdf->MultiCell(60, '', $orgData, 0, 'L', 0, 1);
   		
   		$pdf->Ln(15);
   		
   		$pdf->Cell(80, '', $this->__translator->trans('label.recepient').':', 0, 0, '', 0, '', 0, false, 'T', 'M' );
   		
   		$pdf->SetFont('dejavusans', 'B', 12);
   		$pdf->Cell(40, '', $this->__translator->trans('title.invoice').' '.$this->__translator->trans('label.no.').':', 0, 0, 'R', 0, '', 0, false, 'T', 'M' );
   		$pdf->Cell(60, '', $this->__invoice->getNumber(), 0, 0, 'L', 0, '', 0, false, 'T', 'M' );
   		
   		$pdf->Ln(10);
   		
   		$pdf->SetFontSize(10);
   		$name = $this->__invoice->getRecepientName();
   		$address = "";
   		for($i = 0; $i<count($this->__invoice->getRecepientFormattedAddress())-1; $i++)
   		{
   			if($address != "")	$address.= "\n";
   			$address .= $this->__invoice->getRecepientFormattedAddress()[$i];
   		}
   		$pdf->MultiCell(80, '', $name."\n \n".$address, 0, 'L', 0, 0);
   		$pdf->SetFont('dejavusans', '', 8);
   		$pdf->MultiCell(40, '', $this->__invoice->getIssuerPostName().
   				",\n\n".$this->__translator->trans('label.dueInDays').
   				":\n".$this->__translator->trans('label.dueDate').
   				":\n".$this->__translator->trans('label.reference').
   				":\n".$this->__translator->trans('label.dateServiceRendered').":", 0, 'R', 0, 0);
   		
   		$invData = $this->__invoice->getDateOfIssueString() . "\n\n";
   		$invData .= $this->__invoice->getDueInDays()."\n";
   		$invData .= $this->__invoice->getDueDateString()."\n";
   		$invData .= $this->__invoice->getReferenceNumber()."\n";
   		$invData .= $this->__invoice->getDateServiceRenderedString();
   		$pdf->MultiCell(60, '', $invData, 0, 'L', 0, 1);
   		$pdf->Ln(7);
   		$pdf->Cell( 80, 0, $this->__translator->trans('label.taxNumber').": ".$this->__invoice->getRecepientTaxNumber(), 0, 0, '', 0, '', 0, false, 'T', 'M' );   		
   		$pdf->Ln(7);
   		
   		// ---------ITEMS
   		$discount = false;
   		foreach ($this->__invoice->getInvoiceItems() as $ii){
   			if($ii->getDiscount() != 0)
   				$discount = true;
   		}
   		
   		$tableWidths = [20, 90, 15, 15, 20, 0, 20];
   		if($discount)
   			$tableWidths = [20, 70, 15, 15, 20, 20, 20];
   			
   			$pdf->SetFontSize(8);
   			$pdf->SetFillColor(200, 200, 200);
   			$fill = true;
   			//print a Cell( $w, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = false, $link = '', $stretch = 0, $ignore_min_height = false, $calign = 'T', $valign = 'M' )
   			$pdf->Cell( $tableWidths[0], 0, $this->__translator->trans('label.code'), 1, 0, '', $fill, '', 0, false, 'T', 'M' );
   			$pdf->Cell( $tableWidths[1], 0, $this->__translator->trans('label.name'), 1, 0, '', $fill, '', 0, false, 'T', 'M' );   			
   			$pdf->Cell( $tableWidths[2], 0, $this->__translator->trans('label.quantity'), 1, 0, '', $fill, '', 0, false, 'T', 'M' );
   			$pdf->Cell( $tableWidths[3], 0, $this->__translator->trans('label.unit'), 1, 0, 'C', $fill, '', 0, false, 'T', 'M' );
   			$pdf->Cell( $tableWidths[4], 0, $this->__translator->trans('label.price'), 1, 0, '', $fill, '', 0, false, 'T', 'M' );
   			if($discount)
   				$pdf->Cell( $tableWidths[5], 0, $this->__translator->trans('label.discount'), 1, 0, '', $fill, '', 0, false, 'T', 'M' );
   			$pdf->Cell( $tableWidths[6], 0, $this->__translator->trans('label.value'), 1, 0, '', $fill, '', 0, false, 'T', 'M' );
   				
   			$pdf->Ln(7);
   			$pdf->SetFillColor(220, 220, 220);
   			foreach ($this->__invoice->getInvoiceItems() as $ii){
   				$fill = !$fill;
   				//$pdf->Cell( $tableWidths[0], 0, $ii->getCode(), 0, 0, '', $fill, '', 0, false, 'T', 'M' );
   				$pdf->MultiCell($tableWidths[0], 0, $ii->getCode(), 0, '', $fill, 0, '', '', true, 0, false, true, 0);
   				//$pdf->Cell( $tableWidths[1], 0, $ii->getName(), 0, 0, '', $fill, '', 0, false, 'T', 'M' );
   				$pdf->MultiCell($tableWidths[1], 0, $ii->getName(), 0, '', $fill, 0, '', '', false, 0, false, true, 0);
   				//$pdf->Cell( $tableWidths[2], 0, number_format($ii->getQuantity(), 2, ',', '.'), 0, 0, 'R', $fill, '', 0, false, 'T', 'M' );
   				$pdf->MultiCell($tableWidths[2], 0, SlovenianFormat::number($ii->getQuantity()), 0, '', $fill, 0, '', '', false, 0, false, true, 0);
   				//$pdf->Cell( $tableWidths[3], 0, $ii->getUnit(), 0, 0, '', $fill, 'C', 0, false, 'T', 'M' );
   				$pdf->MultiCell($tableWidths[3], 0, $ii->getUnit(), 0, '', $fill, 0, '', '', false, 0, false, true, 0);
   				//$pdf->Cell( $tableWidths[4], 0, number_format($ii->getPrice(), 2, ',', '.').' €', 0, 0, 'R', $fill, '', 0, false, 'T', 'M' );
   				$pdf->MultiCell($tableWidths[4], 0, MoneyFormatter::format($ii->getPrice()), 0, '', $fill, 0, '', '', false, 0, false, true, 0);
   				if($discount)   						
   					//$pdf->Cell( $tableWidths[5], 0, number_format($ii->getDiscount()*100, 2, ',', '.').' %', 0, 0, '', $fill, '', 0, false, 'T', 'M' );
   					$pdf->MultiCell($tableWidths[5], 0, SlovenianFormat::number($ii->getDiscount()*100).' %', 0, '', $fill, 0, '', '', false, 0, false, true, 0);
   				//$pdf->Cell( $tableWidths[6], 0, number_format($ii->getPrice()*$ii->getQuantity()*(1-$ii->getDiscount()), 2, ',', '.').' €', 0, 1, 'R', $fill, '', 0, false, 'T', 'M' );
   					$pdf->MultiCell($tableWidths[6], 0, MoneyFormatter::format($ii->getPrice()*$ii->getQuantity()*(1-$ii->getDiscount())), 0, '', $fill, 1, '', '', false, 0, false, true, 0);
   				}
   				
   				//--------- End Items
   				$pdf->SetFillColor(200, 200, 200);
   				$pdf->SetXY(5, -75);
   				$pdf->Ln();
   				if($this->__invoice->getDiscount()>0 || true)
   				{
   					$pdf->Cell( 120, 0, '', 0, 0, '', 0, '', 0, false, 'T', 'B' );
   					$pdf->Cell( 30, 0, $this->__translator->trans('label.value').":", 0, 0, '', 0, '', 0, false, 'T', 'B' );
   					$pdf->Cell( 30, 0, MoneyFormatter::format($this->__invoice->getTotalValue()), 0, 1, 'R', 0, '', 0, false, 'T', 'B' );
   					
   					
   					$pdf->Cell( 120, 0, '', 0, 0, '', 0, '', 0, false, 'T', 'B' );
   					$pdf->Cell( 20, 0, $this->__translator->trans('label.discount').":", 0, 0, '', 0, '', 0, false, 'T', 'B' );
   					$pdf->Cell( 20, 0, SlovenianFormat::number($this->__invoice->getDiscount()*100) . " %", 0, 0, 'C', 0, '', 0, false, 'T', 'B' );
   					$pdf->Cell( 20, 0, MoneyFormatter::format($this->__invoice->getTotalValue()*$this->__invoice->getDiscount()), 0, 1, 'R', 0, '', 0, false, 'T', 'B' );
   				}
   				
   				$pdf->Cell( 120, 0, '', 0, 0, '', 0, '', 0, false, 'T', 'B' );
   				$pdf->Cell( 30, 0, $this->__translator->trans('label.toPay').":", 0, 0, '', 1, '', 0, false, 'T', 'B' );
   				$pdf->Cell( 30, 0, MoneyFormatter::format($this->__invoice->getTotalPrice()), 0, 1, 'R', 1, '', 0, false, 'T', 'B' );
   				   				
   				//ToDo: Get this from organizaion settings
   				$pdf->Cell( 120, 0, 'V skladu s prvim odstavkom 94. člena ZDDV-1 DDV ni obračunan.', 0, 1, '', 0, '', 0, false, 'T', 'B' );   				
   				$pdf->Ln(7);
   				$pdf->Cell( 120, 0, $this->__translator->trans('label.preparedBy').':', 0, 1, '', 0, '', 0, false, 'T', 'B' );
   				$pdf->Cell( 120, 0, $this->__invoice->getCreatedBy()->getFullname(), 0, 0, '', 0, '', 0, false, 'T', 'B' );
   				if($this->__signaturesDirectory !== null && ($this->__invoice->getState() === 20 || $this->__invoice->getState() === 30))
   				{
   					if(substr($this->__invoice->getCreatedBy()->getSignatureFilename(), -4) === "jpeg")
   						$pdf->Image($this->__signaturesDirectory.'/'.$this->__invoice->getCreatedBy()->getSignatureFilename(), 40, 250, 0, 22, 'JPG', 'signature', '', true, 150, '', false, false, 0, false, false, false);
   					elseif(substr($this->__invoice->getCreatedBy()->getSignatureFilename(), -3) === "png")
   						$pdf->Image($this->__signaturesDirectory.'/'.$this->__invoice->getCreatedBy()->getSignatureFilename(), 40, 250, 0, 22, 'PNG', 'signature', '', true, 150, '', false, false, 0, false, false, false);
   				}
   				// set style for barcode
   				$style = array(
   						'border' => false,
   						'padding' => 0,
   						'fgcolor' => array(0,0,0),
   						'bgcolor' => false,
   				);
   				// Payment fields come from data copied onto the invoice (what the PDF prints),
   				// never from live Organization/Partner records. See UPN QR programmer notes:
   				// https://www.upn-qr.si/uploads/files/NavodilaZaProgramerjeUPNQR.pdf
   				$qrString = $this->buildUpnQrString();
   				if($qrString !== null)
   					$pdf->write2DBarcode($qrString, 'QRCODE,M', 135, 242, 30, 30, $style, 'N');
   				// ---------------------------------------------------------
   				
   				//Close and output PDF document
				if($this->__print) $pdf->IncludeJS("print();");
				$dest = $this->__dest === 'I' ? 'S' : $this->__dest;

				return $pdf->Output($title.'.pdf', $dest);
   	}

   	private static function escapeHtml(?string $text): string
   	{
   		return htmlspecialchars($text ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
   	}

	/**
	 * Builds the UPN QR payload from the data stored on the invoice when it was created, so it
	 * always matches the printed page. Returns null when a valid payload can't be produced.
	 */
	private function buildUpnQrString(): ?string
	{
		$invoice = $this->__invoice;

		$iban = strtoupper(preg_replace('/\s+/u', '', $invoice->getIssuerAccountNumber()) ?? '');
		if(!preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/', $iban))
			return null;

		$amount = (int) round($invoice->getTotalPrice() * 100);
		if($amount < 0 || $amount > 99999999999)
			return null;

		[$recepientStreet, $recepientPost] = self::splitStoredAddress($invoice->getRecepientAddress());
		[$issuerStreet, $issuerPost] = self::splitStoredAddress($invoice->getIssuerAddress());

		$fields = [
			'UPNQR',															//1
			'',																	//2
			'',																	//3
			'',																	//4
			'',																	//5
			self::upnField($invoice->getRecepientName(), 33),					//6
			self::upnField($recepientStreet, 33),								//7
			self::upnField($recepientPost, 33),									//8
			sprintf('%011d', $amount),											//9
			'',																	//10
			'',																	//11
			'IVPT',																//12
			self::upnField(sprintf('Plačilo računa %s', $invoice->getNumber()), 42),	//13
			$invoice->getDueDate()->format('d.m.Y'),							//14
			$iban,																//15
			self::upnField(str_replace(' ', '', $invoice->getReferenceNumber()), 26),	//16
			self::upnField($invoice->getIssuerName(), 33),						//17
			self::upnField($issuerStreet, 33),									//18
			self::upnField($issuerPost, 33),									//19
		];

		$qrString = implode("\n", $fields)."\n";
		$qrString .= sprintf("%03d\n", strlen($qrString));					//20

		$lines = explode("\n", $qrString);
		if(count($lines) !== 21 || $lines[20] !== '' || $lines[14] !== $iban || strlen($qrString) > 411)
			return null;

		return str_pad($qrString, 411, ' ');
	}

	/**
	 * Splits an address stored as "street[, line2], ZIP post, country" into street and ZIP + post.
	 * @return array{0: string, 1: string}
	 */
	private static function splitStoredAddress(string $address): array
	{
		$parts = explode(', ', $address);
		if(count($parts) < 3)
			return [$parts[0] ?? '', $parts[1] ?? ''];
		return [implode(', ', array_slice($parts, 0, -2)), $parts[count($parts) - 2]];
	}

	/**
	 * Reduces a value to a single line of printable ASCII no longer than $maxLength.
	 * Control/format/separator characters become spaces so no field can add or shift a line.
	 */
	private static function upnField(?string $value, int $maxLength): string
	{
		$value = (string) $value;
		if (\function_exists('mb_scrub')) {
			$value = mb_scrub($value, 'UTF-8');
		}
		$value = preg_replace('/[\p{C}\p{Z}]+/u', ' ', $value) ?? '';
		$value = str_replace(['Š', 'š', 'Č', 'č', 'Ž', 'ž', 'Ć', 'ć', 'Đ', 'đ'], ['S', 's', 'C', 'c', 'Z', 'z', 'C', 'c', 'D', 'd'], $value);
		$value = preg_replace('/[^\x20-\x7E]/u', '?', $value) ?? '';
		$value = preg_replace('/[^\x20-\x7E]/', '', $value) ?? '';
		return trim(substr(trim($value), 0, $maxLength));
	}
   
}