<?php

namespace App\Tests\Rental;

use App\Entity\Invoice\Enumerators\States as InvoiceStates;
use App\Entity\Invoice\Invoice;
use App\Entity\Organization\Organization;
use App\Entity\Organization\Partner;
use App\Entity\Rental\CreateRentalCommand;
use App\Entity\Rental\CreateRentalLineCommand;
use App\Entity\Rental\CreateRentalProductCommand;
use App\Entity\Rental\Enumerators\Documents;
use App\Entity\Rental\Enumerators\States;
use App\Entity\Rental\Rental;
use App\Entity\Rental\RentalProduct;
use App\Entity\Rental\UpdateRentalCommand;
use App\Entity\Rental\UpdateRentalProductCommand;
use App\Entity\User\User;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

class RentalTest extends TestCase
{
    private User $user;
    private Organization $organization;
    private Partner $client;

    protected function setUp(): void
    {
        $this->user = $this->createMock(User::class);
        $this->organization = $this->createMock(Organization::class);
        $this->client = $this->createMock(Partner::class);
    }

    public function testTotalsOfARentalOfSeveralDays(): void
    {
        $speaker = $this->product(['name' => 'Speaker', 'priceFirstDay' => 80]);
        $transport = $this->product(['name' => 'Transport', 'unit' => 'km', 'perDay' => false, 'priceFirstDay' => 0.5]);

        $rental = $this->rental('2026-05-08', '2026-05-10', [
            $this->line(['product' => $speaker, 'quantity' => 2]),
            $this->line(['product' => $transport, 'quantity' => 100]),
        ], 10);

        $this->assertSame(3, $rental->getDays());
        [$first, $second] = $rental->getLines()->toArray();
        $this->assertSame('Speaker', $first->getName());
        $this->assertSame(16.0, $first->getPriceExtraDay());
        // 80 for the first day and 16 for each of the two further ones.
        $this->assertSame(112.0, $first->getUnitPrice());
        $this->assertSame(224.0, $first->getTotal());
        $this->assertSame('km', $second->getUnit());
        $this->assertFalse($second->isPerDay());
        $this->assertSame(0.5, $second->getUnitPrice());
        $this->assertSame(50.0, $second->getTotal());
        $this->assertSame(274.0, $rental->getSubtotal());
        $this->assertSame(246.6, $rental->getTotal());
        $this->assertSame([1, 2], [$first->getPosition(), $second->getPosition()]);
    }

    public function testALineKeepsThePricesItWasQuotedAt(): void
    {
        $speaker = $this->product(['name' => 'Speaker', 'priceFirstDay' => 80]);
        $rental = $this->rental('2026-05-08', '2026-05-09', [$this->line(['product' => $speaker])]);

        $change = $speaker->mapTo(new UpdateRentalProductCommand());
        $change->name = 'Speaker (new)';
        $change->priceFirstDay = 120;
        $change->priceExtraDay = 30;
        $speaker->update($change, $this->user);

        $line = $rental->getLines()->first();
        $this->assertSame('Speaker', $line->getName());
        $this->assertSame(96.0, $line->getUnitPrice());
    }

    public function testPricesOfALineCanDifferFromThePriceList(): void
    {
        $speaker = $this->product(['name' => 'Speaker', 'priceFirstDay' => 80]);

        $rental = $this->rental('2026-05-08', '2026-05-10', [
            $this->line(['product' => $speaker, 'name' => 'Speaker, friends rate', 'priceFirstDay' => '60', 'priceExtraDay' => '10', 'discount' => 50]),
        ]);

        $line = $rental->getLines()->first();
        $this->assertSame('Speaker, friends rate', $line->getName());
        $this->assertSame(80.0, $line->getUnitPrice());
        $this->assertSame(40.0, $line->getTotal());
    }

    public function testALineWrittenByHandIsPerDayOnlyWithAPriceForFurtherDays(): void
    {
        $rental = $this->rental('2026-05-08', '2026-05-10', [
            $this->line(['name' => 'Setup', 'unit' => 'h', 'quantity' => 2, 'priceFirstDay' => 25]),
            $this->line(['name' => 'Borrowed lamp', 'priceFirstDay' => 10, 'priceExtraDay' => 5]),
        ]);

        [$setup, $lamp] = $rental->getLines()->toArray();
        $this->assertFalse($setup->isPerDay());
        $this->assertSame(50.0, $setup->getTotal());
        $this->assertTrue($lamp->isPerDay());
        $this->assertSame('kos', $lamp->getUnit());
        $this->assertSame(20.0, $lamp->getTotal());
    }

    public function testALineNeedsANameAndAQuantity(): void
    {
        try {
            $this->rental('2026-05-08', '2026-05-08', [$this->line(['name' => ' ', 'priceFirstDay' => 10])]);
            $this->fail('A line without a name was accepted.');
        } catch (\InvalidArgumentException) {
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->rental('2026-05-08', '2026-05-08', [$this->line(['name' => 'Lamp', 'quantity' => 0, 'priceFirstDay' => 10])]);
    }

    public function testAnItemOfAnotherOrganizationIsRefused(): void
    {
        $command = new CreateRentalProductCommand();
        $command->organization = $this->createMock(Organization::class);
        $command->name = 'Foreign speaker';
        $command->priceFirstDay = 80;
        $foreign = new RentalProduct($command, $this->user);

        $this->expectException(\InvalidArgumentException::class);
        $this->rental('2026-05-08', '2026-05-08', [$this->line(['product' => $foreign])]);
    }

    public function testCannotEndBeforeItStarts(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->rental('2026-05-10', '2026-05-08', []);
    }

    public function testCrossRentCostPerPartner(): void
    {
        $partner = $this->supplier();
        $other = $this->supplier();
        $own = $this->product(['name' => 'Speaker', 'priceFirstDay' => 80]);
        $hired = $this->product(['name' => 'Truss', 'supplier' => $partner, 'priceFirstDay' => 70, 'supplierPriceFirstDay' => 50]);
        $flat = $this->product(['name' => 'Rigging', 'supplier' => $partner, 'perDay' => false, 'priceFirstDay' => 90, 'supplierPriceFirstDay' => 60]);
        $unpriced = $this->product(['name' => 'Screen', 'supplier' => $other, 'priceFirstDay' => 200]);

        $rental = $this->rental('2026-05-08', '2026-05-10', [
            $this->line(['product' => $own, 'quantity' => 2]),
            $this->line(['product' => $hired, 'quantity' => 2]),
            $this->line(['product' => $flat]),
            $this->line(['product' => $unpriced]),
        ]);

        $crossRent = $rental->getCrossRent();
        $this->assertCount(2, $crossRent);
        $this->assertSame($partner, $crossRent[0]['supplier']);
        $this->assertCount(2, $crossRent[0]['lines']);
        // Truss: 2 x (50 + 2 x 10); rigging: 60 once.
        $this->assertSame(200.0, $crossRent[0]['cost']);
        $this->assertTrue($crossRent[0]['priced']);
        $this->assertSame($other, $crossRent[1]['supplier']);
        $this->assertFalse($crossRent[1]['priced']);
        $this->assertSame(0.0, $crossRent[1]['cost']);
        $this->assertNull($rental->getLines()->first()->getSupplierCost());
    }

    public function testWhatAPartnerChargesOnlyCountsForWhatIsHiredFromOne(): void
    {
        $own = $this->product(['name' => 'Speaker', 'priceFirstDay' => 80, 'supplierPriceFirstDay' => 50, 'supplierPriceExtraDay' => 10]);

        $this->assertFalse($own->isCrossRent());
        $this->assertNull($own->getSupplierPriceFirstDay());
        $this->assertNull($own->getSupplierPriceExtraDay());
    }

    public function testStatesFromQuoteToReturned(): void
    {
        $rental = $this->rental('2026-05-08', '2026-05-10', [$this->line(['name' => 'Lamp', 'priceFirstDay' => 10])]);
        $this->assertSame(States::quote, $rental->getState());
        $this->assertTrue($rental->isEditable());
        $this->assertFalse($rental->canBeInvoiced());

        $rental->confirm($this->user);
        $this->assertSame(States::confirmed, $rental->getState());
        $this->assertTrue($rental->isEditable());
        $this->assertTrue($rental->canBeInvoiced());
        $this->assertFalse($rental->isOverdue(new \DateTime('2026-05-10')));
        $this->assertTrue($rental->isOverdue(new \DateTime('2026-05-11')));

        $rental->markReturned(new \DateTime('2026-05-11'), $this->user);
        $this->assertSame(States::returned, $rental->getState());
        $this->assertFalse($rental->isEditable());
        $this->assertFalse($rental->isOverdue(new \DateTime('2026-05-12')));
        $this->assertTrue($rental->canBeInvoiced());

        $rental->reopen($this->user);
        $this->assertSame(States::confirmed, $rental->getState());
        $this->assertNull($rental->getReturnedOn());
    }

    public function testEquipmentCannotComeBackBeforeItWentOut(): void
    {
        $rental = $this->rental('2026-05-08', '2026-05-10', [$this->line(['name' => 'Lamp', 'priceFirstDay' => 10])]);
        $rental->confirm($this->user);

        $this->expectException(\InvalidArgumentException::class);
        $rental->markReturned(new \DateTime('2026-05-07'), $this->user);
    }

    public function testAQuoteCannotBeReturnedAndAReturnedRentalCannotBeCancelled(): void
    {
        $rental = $this->rental('2026-05-08', '2026-05-10', [$this->line(['name' => 'Lamp', 'priceFirstDay' => 10])]);
        try {
            $rental->markReturned(new \DateTime('2026-05-10'), $this->user);
            $this->fail('A quote was marked as returned.');
        } catch (\LogicException) {
        }

        $rental->confirm($this->user);
        $rental->markReturned(new \DateTime('2026-05-10'), $this->user);

        $this->expectException(\LogicException::class);
        $rental->cancel($this->user);
    }

    public function testACancelledRentalIsClosed(): void
    {
        $rental = $this->rental('2026-05-08', '2026-05-10', [$this->line(['name' => 'Lamp', 'priceFirstDay' => 10])]);
        $rental->cancel($this->user);

        $this->assertSame(States::cancelled, $rental->getState());
        $this->assertNotNull($rental->getDateCancelled());
        $this->assertFalse($rental->isEditable());
        $this->assertFalse($rental->canBeInvoiced());

        $this->expectException(\LogicException::class);
        $rental->update($rental->mapTo(new UpdateRentalCommand()), $this->user);
    }

    public function testUpdateRewritesTheLines(): void
    {
        $rental = $this->rental('2026-05-08', '2026-05-10', [
            $this->line(['name' => 'Lamp', 'priceFirstDay' => 10]),
            $this->line(['name' => 'Cable', 'priceFirstDay' => 2]),
        ]);

        $command = $rental->mapTo(new UpdateRentalCommand());
        $this->assertCount(2, $command->lineCommands);
        $command->dateTo = new \DateTime('2026-05-08');
        $command->title = ' Wedding ';
        array_shift($command->lineCommands);
        $rental->update($command, $this->user);

        $this->assertSame('Wedding', $rental->getTitle());
        $this->assertSame(1, $rental->getDays());
        $this->assertCount(1, $rental->getLines());
        $this->assertSame('Cable', $rental->getLines()->first()->getName());
        $this->assertSame(1, $rental->getLines()->first()->getPosition());
        $this->assertSame(2.0, $rental->getTotal());
    }

    public function testAnInvoicedRentalIsLockedUntilTheInvoiceIsCancelled(): void
    {
        $rental = $this->rental('2026-05-08', '2026-05-10', [$this->line(['name' => 'Lamp', 'priceFirstDay' => 10])]);
        $rental->confirm($this->user);

        $state = InvoiceStates::new;
        $invoice = $this->createMock(Invoice::class);
        $invoice->method('getIssuer')->willReturn($this->organization);
        $invoice->method('getState')->willReturnCallback(function () use (&$state) {
            return $state;
        });
        $rental->attachInvoice($invoice, $this->user);

        $this->assertTrue($rental->hasLiveInvoice());
        $this->assertFalse($rental->isEditable());
        $this->assertFalse($rental->canBeInvoiced());
        try {
            $rental->cancel($this->user);
            $this->fail('An invoiced rental was cancelled.');
        } catch (\LogicException) {
        }

        // Once the invoice is cancelled the rental can be changed and invoiced again.
        $state = InvoiceStates::cancelled;
        $this->assertFalse($rental->hasLiveInvoice());
        $this->assertTrue($rental->isEditable());
        $this->assertTrue($rental->canBeInvoiced());
    }

    public function testAnInvoiceOfAnotherOrganizationIsRefused(): void
    {
        $rental = $this->rental('2026-05-08', '2026-05-10', [$this->line(['name' => 'Lamp', 'priceFirstDay' => 10])]);
        $rental->confirm($this->user);
        $invoice = $this->createMock(Invoice::class);
        $invoice->method('getIssuer')->willReturn($this->createMock(Organization::class));

        $this->expectException(\InvalidArgumentException::class);
        $rental->attachInvoice($invoice, $this->user);
    }

    public function testARentalKeepsTheNumberItWasGiven(): void
    {
        $rental = $this->rental('2026-05-08', '2026-05-08', [$this->line(['name' => 'Lamp', 'priceFirstDay' => 10])]);
        $this->assertNull($rental->getNumber());

        $rental->assignNumber('2026-0007');
        $this->assertSame('2026-0007', $rental->getNumber());

        try {
            $rental->assignNumber('2026-0008');
            $this->fail('A numbered rental was numbered again.');
        } catch (\LogicException) {
            $this->assertSame('2026-0007', $rental->getNumber());
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->rental('2026-05-08', '2026-05-08', [$this->line(['name' => 'Lamp', 'priceFirstDay' => 10])])->assignNumber(' ');
    }

    public function testOnlyWhatIsTakenAwayIsHandedOver(): void
    {
        $speaker = $this->product(['name' => 'Speaker', 'quantity' => 2, 'priceFirstDay' => 80]);
        $hired = $this->product(['name' => 'Truss', 'supplier' => $this->supplier(), 'priceFirstDay' => 15]);
        $transport = $this->product(['name' => 'Transport', 'unit' => 'km', 'perDay' => false, 'priceFirstDay' => 0.5]);
        $stage = $this->product(['name' => 'Stage, flat fee', 'quantity' => 1, 'perDay' => false, 'priceFirstDay' => 200]);

        $rental = $this->rental('2026-05-08', '2026-05-10', [
            $this->line(['product' => $speaker, 'quantity' => 2]),
            $this->line(['product' => $transport, 'quantity' => 100]),
            $this->line(['product' => $hired, 'quantity' => 4]),
            $this->line(['product' => $stage]),
            // Written by hand and with one price only: it could be a thing, so it is listed.
            $this->line(['name' => 'Fog machine', 'priceFirstDay' => 20]),
        ]);

        $this->assertSame(
            ['Speaker', 'Truss', 'Stage, flat fee', 'Fog machine'],
            array_map(fn ($line) => $line->getName(), $rental->getHandoverLines()),
        );
        $this->assertFalse($rental->getLines()->get(1)->isHandedOver());
    }

    public function testWhatCanBePrintedFollowsTheState(): void
    {
        $speaker = $this->product(['name' => 'Speaker', 'priceFirstDay' => 80]);
        $rental = $this->rental('2026-05-08', '2026-05-08', [$this->line(['product' => $speaker])]);

        $printable = fn () => array_values(array_filter(Documents::all, fn (string $kind) => $rental->canPrint($kind)));

        // Nothing has left the house on a quote, so there is nothing to sign for.
        $this->assertSame([Documents::quote], $printable());
        $rental->confirm($this->user);
        $this->assertSame(Documents::all, $printable());
        $rental->markReturned(new \DateTime('2026-05-09'), $this->user);
        $this->assertSame(Documents::all, $printable());
        $this->assertFalse($rental->canPrint('invoice'));

        $calledOff = $this->rental('2026-05-08', '2026-05-08', [$this->line(['product' => $speaker])]);
        $calledOff->cancel($this->user);
        $this->assertFalse($calledOff->canPrint(Documents::quote));

        // Work and transport alone are not handed over.
        $transport = $this->product(['name' => 'Transport', 'unit' => 'km', 'perDay' => false, 'priceFirstDay' => 0.5]);
        $service = $this->rental('2026-05-08', '2026-05-08', [$this->line(['product' => $transport, 'quantity' => 30])]);
        $service->confirm($this->user);
        $this->assertSame([Documents::quote], array_values(array_filter(Documents::all, fn (string $kind) => $service->canPrint($kind))));
    }

    private function supplier(): Partner
    {
        $partner = $this->createMock(Partner::class);
        $partner->method('getId')->willReturn(Uuid::uuid6());

        return $partner;
    }

    private function product(array $values): RentalProduct
    {
        $command = new CreateRentalProductCommand();
        $command->organization = $this->organization;
        foreach ($values as $name => $value) {
            $command->$name = $value;
        }

        return new RentalProduct($command, $this->user);
    }

    private function line(array $values): CreateRentalLineCommand
    {
        $command = new CreateRentalLineCommand();
        foreach ($values as $name => $value) {
            $command->$name = $value;
        }

        return $command;
    }

    private function rental(string $from, string $to, array $lines, float $discount = 0): Rental
    {
        $command = new CreateRentalCommand();
        $command->organization = $this->organization;
        $command->client = $this->client;
        $command->dateFrom = new \DateTime($from);
        $command->dateTo = new \DateTime($to);
        $command->discount = $discount;
        $command->lineCommands = $lines;

        return new Rental($command, $this->user);
    }
}
