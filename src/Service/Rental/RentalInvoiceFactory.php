<?php

namespace App\Service\Rental;

use App\Entity\Invoice\CreateInvoiceCommand;
use App\Entity\Invoice\CreateInvoiceItemCommand;
use App\Entity\Invoice\Enumerators\States as InvoiceStates;
use App\Entity\Invoice\Invoice;
use App\Entity\Invoice\InvoiceNumberFactory;
use App\Entity\Rental\Rental;
use App\Entity\User\User;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Writes the invoice for a rental: a new, not yet issued invoice with a line
 * for every line of the rental, which can still be changed before it is issued.
 */
final class RentalInvoiceFactory
{
    public function __construct(
        private readonly ManagerRegistry $doctrine,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * Creates the invoice, ties it to the rental and hands both to the entity
     * manager. Nothing is flushed.
     */
    public function create(Rental $rental, User $user, ?\DateTime $dateOfIssue = null): Invoice
    {
        if (!$rental->canBeInvoiced()) {
            throw new \LogicException('This rental cannot be invoiced.');
        }

        $issuer = $rental->getOrganization();
        $dateOfIssue = $dateOfIssue ?? new \DateTime('today');
        $dueInDays = $issuer->getOrganizationSettings()?->getDefaultPaymentDueIn() ?? 15;

        $c = new CreateInvoiceCommand();
        $c->issuer = $issuer;
        $c->recepient = $rental->getClient();
        $c->dateOfIssue = $dateOfIssue;
        $c->dateServiceRenderedFrom = \DateTime::createFromInterface($rental->getDateFrom());
        $c->dateServiceRenderedTo = \DateTime::createFromInterface($rental->getDateTo());
        $c->dueDate = (clone $dateOfIssue)->modify('+'.$dueInDays.' days');
        $c->discount = $rental->getDiscount();
        // Only a preview: the number is allocated when the invoice is issued.
        $c->number = InvoiceNumberFactory::factory($issuer, InvoiceStates::new, $dateOfIssue, $this->doctrine)->generate();

        $invoice = $user->createInvoice($c);
        $em = $this->doctrine->getManager();
        $days = $rental->getDays();
        foreach ($rental->getLines() as $line) {
            $item = new CreateInvoiceItemCommand();
            $item->code = (string) $line->getPosition();
            $item->name = mb_substr($this->lineName($line->getName(), $line->isPerDay(), $days), 0, 255);
            $item->quantity = $line->getQuantity();
            $item->unit = $line->getUnit();
            $item->price = $line->getUnitPrice();
            $item->discount = $line->getDiscount();
            $em->persist($invoice->createInvoiceItem($item));
        }

        $rental->attachInvoice($invoice, $user);
        $em->persist($invoice);
        $em->persist($rental);

        return $invoice;
    }

    /**
     * What is charged per day says for how many days it was hired.
     */
    private function lineName(string $name, bool $perDay, int $days): string
    {
        if (!$perDay) {
            return $name;
        }

        return $this->translator->trans('rental.invoice_line', [
            '%name%' => $name,
            '%days%' => $this->translator->trans('rental.days', ['%count%' => $days]),
        ]);
    }
}
