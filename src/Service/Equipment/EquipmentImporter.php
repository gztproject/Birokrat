<?php

namespace App\Service\Equipment;

use App\Entity\Equipment\CreateEquipmentItemCommand;
use App\Entity\Equipment\EquipmentItem;
use App\Entity\Organization\Organization;
use App\Entity\User\User;
use App\Repository\Equipment\EquipmentItemRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Enters the rows read from a spreadsheet in the register of an organization.
 */
final class EquipmentImporter
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly EquipmentItemRepository $items,
    ) {
    }

    /**
     * A row the register already holds is left out, so the same spreadsheet can
     * be imported again after rows were added to it. Rows that are alike are
     * counted: five identical stands in the sheet and three in the register add two.
     *
     * @param CreateEquipmentItemCommand[] $commands
     *
     * @return array{imported: int, skipped: int}
     */
    public function import(Organization $organization, array $commands, User $user): array
    {
        $present = [];
        foreach ($this->items->findBy(['organization' => $organization]) as $item) {
            $key = self::key($item->getManufacturer(), $item->getModel(), $item->getSerialNumber(), $item->getPurchaseDate(), $item->getPurchasePrice(), $item->getQuantity());
            $present[$key] = ($present[$key] ?? 0) + 1;
        }

        $takenNumbers = [];
        foreach ($this->items->findBy(['organization' => $organization]) as $item) {
            if ($item->getInventoryNumber() !== null) {
                $takenNumbers[mb_strtolower($item->getInventoryNumber())] = true;
            }
        }

        $imported = 0;
        $skipped = 0;
        foreach ($commands as $c) {
            $key = self::key($c->manufacturer, $c->model, $c->serialNumber, $c->purchaseDate, $c->purchasePrice, (int) $c->quantity);
            if (($present[$key] ?? 0) > 0) {
                --$present[$key];
                ++$skipped;
                continue;
            }

            // An inventory number is unique in the organization; one that is taken is dropped, not the item.
            if ($c->inventoryNumber !== null) {
                $number = mb_strtolower($c->inventoryNumber);
                if (isset($takenNumbers[$number])) {
                    $c->inventoryNumber = null;
                } else {
                    $takenNumbers[$number] = true;
                }
            }

            $c->organization = $organization;
            $this->em->persist($user->createEquipmentItem($c));
            ++$imported;
        }
        $this->em->flush();

        return ['imported' => $imported, 'skipped' => $skipped];
    }

    private static function key(?string $manufacturer, ?string $model, ?string $serialNumber, ?\DateTimeInterface $purchaseDate, ?float $purchasePrice, int $quantity): string
    {
        return implode('|', [
            mb_strtolower(trim((string) $manufacturer)),
            mb_strtolower(trim((string) $model)),
            mb_strtolower(trim((string) $serialNumber)),
            $purchaseDate?->format('Y-m-d') ?? '',
            $purchasePrice === null ? '' : number_format($purchasePrice, 2, '.', ''),
            $quantity,
        ]);
    }
}
