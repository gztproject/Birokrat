<?php

namespace App\Service\Rental;

/**
 * What stands on one paper of a rental, as texts ready to print: the quote,
 * the reverz or the return sheet. Drawing it is left to RentalPdfWriter.
 */
final class RentalDocument
{
    /**
     * @param array{name: string, lines: string[], contact: array<int, array{0: string, 1: string}>} $issuer
     * @param array{label: string, name: string, lines: string[]}                                   $party
     * @param array<int, array{0: string, 1: string}>                                               $details    label and value, printed beside the heading
     * @param array<int, array{label: string, width: float, align: string}>                         $columns    widths in millimetres, 180 in all
     * @param array<int, string[]>                                                                  $rows       one text for each column
     * @param array<int, array{label: string, value: string, strong: bool}>                         $sums
     * @param string[]                                                                              $paragraphs
     * @param array<int, array{label: string, name: string}>                                        $signatures who signs, with room left above each name
     * @param string|null                                                                           $placeAndDate label of the line the place and the date are written on
     * @param string|null                                                                           $preparedBy   printed instead of signatures on a paper nobody signs
     * @param bool                                                                                  $grid        ruled rows with room to write in by hand
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $title,
        public readonly string $heading,
        public readonly string $fileName,
        public readonly string $author,
        public readonly array $issuer,
        public readonly array $party,
        public readonly array $details,
        public readonly array $columns,
        public readonly array $rows,
        public readonly array $sums,
        public readonly array $paragraphs,
        public readonly array $signatures,
        public readonly ?string $placeAndDate,
        public readonly ?string $preparedBy,
        public readonly bool $grid,
    ) {
    }
}
