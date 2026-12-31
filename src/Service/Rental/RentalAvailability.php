<?php

namespace App\Service\Rental;

use App\Entity\Organization\Organization;
use App\Entity\Rental\Rental;
use App\Repository\Rental\RentalProductRepository;
use App\Repository\Rental\RentalRepository;

/**
 * How many units of each price-list item are free in a period.
 */
final class RentalAvailability
{
    public function __construct(
        private readonly RentalRepository $rentals,
        private readonly RentalProductRepository $products,
    ) {
    }

    /**
     * Free units of every item of the organization whose quantity is limited,
     * after what other rentals hold in the period. Never below zero, also
     * when the other rentals already hold more than there is.
     *
     * @param Rental|null $except the rental being written, which does not compete with itself
     *
     * @return array<string, float> keyed by price-list item id; items without a limit are left out
     */
    public function free(Organization $organization, \DateTimeInterface $from, \DateTimeInterface $to, ?Rental $except = null): array
    {
        $held = $this->rentals->heldQuantities($organization, $from, $to, $except);

        $free = [];
        foreach ($this->products->findBy(['organization' => $organization]) as $product) {
            if ($product->getQuantity() === null) {
                continue;
            }
            $id = $product->getId()->toString();
            $free[$id] = max(0.0, round($product->getQuantity() - ($held[$id] ?? 0.0), 2));
        }

        return $free;
    }

    /**
     * The lines of a rental that ask for more than is free on its days.
     *
     * @return array<string, array{name: string, needed: float, free: float}> keyed by price-list item id
     */
    public function shortages(Rental $rental): array
    {
        $free = $this->free($rental->getOrganization(), $rental->getDateFrom(), $rental->getDateTo(), $rental);

        $needed = [];
        $names = [];
        foreach ($rental->getLines() as $line) {
            $product = $line->getProduct();
            if ($product === null) {
                continue;
            }
            $id = $product->getId()->toString();
            $needed[$id] = ($needed[$id] ?? 0.0) + $line->getQuantity();
            $names[$id] = $product->getName();
        }

        $short = [];
        foreach ($needed as $id => $quantity) {
            if (isset($free[$id]) && $quantity > $free[$id]) {
                $short[$id] = ['name' => $names[$id], 'needed' => $quantity, 'free' => $free[$id]];
            }
        }

        return $short;
    }
}
