<?php

namespace App\Service\Rental;

use App\Entity\Organization\Organization;
use App\Entity\Organization\Partner;
use App\Entity\Rental\CreateRentalProductCommand;
use App\Entity\User\User;
use App\Repository\Organization\PartnerRepository;
use App\Repository\Rental\RentalProductRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Enters the rows read from a spreadsheet in the rental price list of an organization.
 */
final class PriceListImporter
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RentalProductRepository $products,
        private readonly PartnerRepository $partners,
    ) {
    }

    /**
     * Rows without an owner, or owned by the organization itself, become its
     * own items. Any other owner has to be a partner, found by its name or
     * short name; rows of an owner that is not found are left out and reported.
     * For a partner's equipment the price in the list is also taken as what the
     * partner charges, unless the sheet says that in its own columns.
     *
     * An item the price list already has under the same name and owner is left out.
     *
     * @param array<int, array{row: int, owner: ?string, name: string, unit: ?string, quantity: ?int, replacementValue: ?float, priceFirstDay: float, priceExtraDay: ?float, supplierPriceFirstDay: ?float, supplierPriceExtraDay: ?float}> $rows
     *
     * @return array{imported: int, skipped: int, unknownOwners: string[]}
     */
    public function import(Organization $organization, array $rows, User $user): array
    {
        $present = [];
        foreach ($this->products->findBy(['organization' => $organization]) as $product) {
            $present[self::key($product->getName(), $product->getSupplier())] = true;
        }

        $owners = [];
        $unknown = [];
        $imported = 0;
        $skipped = 0;
        foreach ($rows as $row) {
            $label = $row['owner'];
            $supplier = null;
            if ($label !== null && !$this->isOrganization($label, $organization)) {
                $ownerKey = mb_strtolower($label);
                if (!array_key_exists($ownerKey, $owners)) {
                    $owners[$ownerKey] = $this->findPartner($label);
                }
                $supplier = $owners[$ownerKey];
                if ($supplier === null) {
                    $unknown[$ownerKey] = $label;
                    continue;
                }
            }

            $key = self::key($row['name'], $supplier);
            if (isset($present[$key])) {
                ++$skipped;
                continue;
            }
            $present[$key] = true;

            $c = new CreateRentalProductCommand();
            $c->organization = $organization;
            $c->supplier = $supplier;
            $c->name = $row['name'];
            $c->unit = $row['unit'] ?? 'kos';
            $c->perDay = true;
            $c->quantity = $row['quantity'];
            $c->replacementValue = $row['replacementValue'];
            $c->priceFirstDay = $row['priceFirstDay'];
            $c->priceExtraDay = $row['priceExtraDay'];
            if ($supplier !== null) {
                $c->supplierPriceFirstDay = $row['supplierPriceFirstDay'] ?? $row['priceFirstDay'];
                $c->supplierPriceExtraDay = $row['supplierPriceExtraDay'] ?? ($row['supplierPriceFirstDay'] === null ? $row['priceExtraDay'] : null);
            }
            $c->active = true;

            $this->em->persist($user->createRentalProduct($c));
            ++$imported;
        }
        $this->em->flush();

        return ['imported' => $imported, 'skipped' => $skipped, 'unknownOwners' => array_values($unknown)];
    }

    private function isOrganization(string $label, Organization $organization): bool
    {
        $label = mb_strtolower(trim($label));
        foreach ([$organization->getShortName(), $organization->getName(), $organization->getCode()] as $name) {
            $name = mb_strtolower(trim((string) $name));
            if ($name === '') {
                continue;
            }
            // A short label stands for the full name that starts with it ("Acme" for "Acme d.o.o.").
            if ($name === $label || preg_match('/^'.preg_quote($label, '/').'\b/u', $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The partner named so, or the only one whose name starts with the label.
     */
    private function findPartner(string $label): ?Partner
    {
        $label = mb_strtolower(trim($label));
        $starting = [];
        foreach ($this->partners->findAll() as $partner) {
            foreach ([$partner->getShortName(), $partner->getName()] as $name) {
                $name = mb_strtolower(trim((string) $name));
                if ($name === $label) {
                    return $partner;
                }
                if ($name !== '' && preg_match('/^'.preg_quote($label, '/').'\b/u', $name)) {
                    $starting[$partner->getId()->toString()] = $partner;
                }
            }
        }

        return count($starting) === 1 ? reset($starting) : null;
    }

    private static function key(string $name, ?Partner $supplier): string
    {
        return mb_strtolower(trim($name)).'|'.($supplier?->getId()->toString() ?? '');
    }
}
