<?php

namespace App\Entity\Settings;

class CreateOrganizationSettingsCommand
{
    public $invoicePrefix;
    public $defaultPaymentDueIn;
    public $referenceModel;
    public $travelExpenseRate;
    public $autoCreatePerDiem;
    public $perDiemValue;
    public $autoCreateLunch;
    public $lunchValue;
    public $IssueInvoiceDebit;
    public $IssueInvoiceCredit;
    public $InvoicePaidDebit;
    public $InvoicePaidCredit;
    public $IncurredTravelExpenseDebit;
    public $IncurredTravelExpenseCredit;
    public $PaidTravelExpenseDebit;
    public $PaidTravelExpenseCredit;
    public $ReceivedHomeIncomingInvoiceCredit;
    public $ReceivedForeignIncomingInvoiceCredit;
    public $ReceivedIncomingInvoiceDebit;
    public $PaidCashIncomingInvoiceCredit;
    public $PaidTransactionIncomingInvoiceCredit;
    public $PaidIncomingInvoiceCredit;
    public $PaidIncomingInvoiceDebit;
    public $RefundedIncomingInvoiceCredit;
    public $RefundedIncomingInvoiceDebit;
    public $RejectedIncomingInvoiceCredit;
    public $RejectedIncomingInvoiceDebit;
    public $BankFeeDebit;
    public $BankFeeCredit;
    public $flatRateFromYear;
    public $insuredFromActivity = true;
    /** Names of the modules that are switched on; null leaves them as they are. */
    public $enabledModules;
    
    public function __get($name) {
    	return $this->$name;
    }
    
    public function __set($name, $value) {
    	$this->$name = $value;
    } 
}
