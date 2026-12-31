<?php

namespace App\Tests\Equipment;

use App\Entity\Equipment\CreateEquipmentItemCommand;
use App\Entity\Equipment\EquipmentItem;
use App\Entity\Equipment\UpdateEquipmentItemCommand;
use App\Entity\Organization\Organization;
use App\Entity\Rental\CreateRentalProductCommand;
use App\Entity\Rental\RentalProduct;
use App\Entity\User\User;
use PHPUnit\Framework\TestCase;

class EquipmentItemTest extends TestCase
{
    private User $user;
    private Organization $organization;

    protected function setUp(): void
    {
        $this->user = $this->createMock(User::class);
        $this->organization = $this->createMock(Organization::class);
    }

    public function testNameIsManufacturerAndModel(): void
    {
        $item = $this->item(['manufacturer' => ' Shure ', 'model' => ' SM58 ', 'serialNumber' => '', 'category' => 'Mikrofoni']);

        $this->assertSame('Shure SM58', $item->getName());
        $this->assertNull($item->getSerialNumber());
        $this->assertSame('Mikrofoni', $item->getCategory());
        $this->assertSame('SM58', $this->item(['manufacturer' => null, 'model' => 'SM58'])->getName());
    }

    public function testAModelIsRequired(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->item(['model' => '  ']);
    }

    public function testALotHasAtLeastOnePiece(): void
    {
        $this->assertSame(12, $this->item(['quantity' => 12])->getQuantity());
        $this->assertSame(1, $this->item(['quantity' => 0])->getQuantity());
        $this->assertSame(1, $this->item(['quantity' => null])->getQuantity());
    }

    public function testRateDefaultsByPrice(): void
    {
        $this->assertSame(50.0, $this->item(['purchasePrice' => 1200])->getDepreciationRate());
        $this->assertNull($this->item(['purchasePrice' => 300])->getDepreciationRate());
        $this->assertNull($this->item(['purchasePrice' => null])->getDepreciationRate());
        // A rate that is entered stands, whatever the price.
        $this->assertSame(25.0, $this->item(['purchasePrice' => 1200, 'depreciationRate' => 25])->getDepreciationRate());
        $this->assertSame(20.0, $this->item(['purchasePrice' => 300, 'depreciationRate' => '20'])->getDepreciationRate());
    }

    public function testBookValue(): void
    {
        $item = $this->item(['purchasePrice' => 1200, 'purchaseDate' => new \DateTime('2025-06-01')]);

        $this->assertSame(600.0, $item->getBookValue(new \DateTime('2026-05-31')));
        $this->assertSame(0.0, $item->getBookValue(new \DateTime('2026-06-01')));
        $this->assertSame(1, $item->getAge(new \DateTime('2026-12-31')));
        $this->assertSame([600.0, 600.0], $item->getYearlyCharges());

        $small = $this->item(['purchasePrice' => 300, 'purchaseDate' => new \DateTime('2026-06-01')]);
        $this->assertSame(0.0, $small->getBookValue(new \DateTime('2026-06-01')));
        $this->assertSame([300.0], $small->getYearlyCharges());
    }

    public function testWrittenOffEquipmentHasNoValue(): void
    {
        $item = $this->item(['purchasePrice' => 1200, 'purchaseDate' => new \DateTime('2026-06-01')]);
        $this->assertFalse($item->isWrittenOff());
        $this->assertSame(600.0, $item->getBookValue(new \DateTime('2026-07-01')));

        $item->writeOff(new \DateTime('2026-06-20'), ' stolen ', $this->user);

        $this->assertTrue($item->isWrittenOff());
        $this->assertSame('stolen', $item->getWriteOffReason());
        $this->assertSame(0.0, $item->getBookValue(new \DateTime('2026-07-01')));

        $item->restore($this->user);

        $this->assertFalse($item->isWrittenOff());
        $this->assertNull($item->getWriteOffReason());
        $this->assertSame(600.0, $item->getBookValue(new \DateTime('2026-07-01')));
    }

    public function testCannotBeWrittenOffTwice(): void
    {
        $item = $this->item([]);
        $item->writeOff(new \DateTime('2026-06-20'), null, $this->user);

        $this->expectException(\LogicException::class);
        $item->writeOff(new \DateTime('2026-06-21'), null, $this->user);
    }

    public function testImportedWriteOffDateIsKept(): void
    {
        $item = $this->item(['writtenOffOn' => new \DateTime('2023-02-01')]);

        $this->assertTrue($item->isWrittenOff());
    }

    public function testUpdateKeepsTheWriteOffAndTheOrganization(): void
    {
        $item = $this->item(['model' => 'SM58', 'purchasePrice' => 100]);
        $item->writeOff(new \DateTime('2026-06-20'), 'lost', $this->user);

        $command = $item->mapTo(new UpdateEquipmentItemCommand());
        $command->model = 'SM58 LC';
        $command->purchasePrice = '650.50';
        $command->depreciationRate = null;
        $command->organization = $this->createMock(Organization::class);
        $item->update($command, $this->user);

        $this->assertSame('SM58 LC', $item->getModel());
        $this->assertSame(650.5, $item->getPurchasePrice());
        $this->assertSame(50.0, $item->getDepreciationRate());
        $this->assertTrue($item->isWrittenOff());
        $this->assertSame($this->organization, $item->getOrganization());
    }

    public function testCannotBeRentedAsAnItemOfAnotherOrganization(): void
    {
        $command = new CreateRentalProductCommand();
        $command->organization = $this->createMock(Organization::class);
        $command->name = 'Speaker';
        $command->priceFirstDay = 40;
        $foreign = new RentalProduct($command, $this->user);

        $this->expectException(\InvalidArgumentException::class);
        $this->item(['rentalProduct' => $foreign]);
    }

    private function item(array $values): EquipmentItem
    {
        $command = new CreateEquipmentItemCommand();
        $command->organization = $this->organization;
        $command->model = 'Thing';
        foreach ($values as $name => $value) {
            $command->$name = $value;
        }

        return new EquipmentItem($command, $this->user);
    }
}
