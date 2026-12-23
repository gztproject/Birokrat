<?php

declare(strict_types=1);

namespace App\Service\Report;

/**
 * Where each account of the chart lands in the sole trader's balance sheet
 * (Priloga 3) and income statement (Priloga 4). Both statements read this one
 * table, so an account is counted in exactly one line or reported as unmapped.
 *
 * An account is looked up by its own number first, then by its two-digit
 * group. The side of the target line decides the sign: assets and expenses are
 * debit minus credit, liabilities and revenue are credit minus debit. An
 * account's own active/passive flag plays no part, so a value adjustment kept
 * among the assets lowers them whichever way it is flagged.
 */
final class StatementMap
{
    /** Balance sheet lines that are debit minus credit. */
    public const ASSET = 'asset';
    /** Balance sheet lines that are credit minus debit. */
    public const LIABILITY = 'liability';
    /** Income statement lines that are credit minus debit. */
    public const REVENUE = 'revenue';
    /** Income statement lines that are debit minus credit. */
    public const EXPENSE = 'expense';
    /** A result already booked by closing entries; shown as AOP 070 or 071. */
    public const BOOKED_RESULT = 'booked_result';
    /**
     * Costs moved into inventories and the cost of what was sold out of them.
     * Their net is the period's change in inventories of products and work in
     * progress: AOP 121 when it grew, AOP 122 when it shrank.
     */
    public const INVENTORY_CHANGE = 'inventory_change';
    /** Off-balance accounts: shown, never part of the totals. */
    public const OFF_BALANCE_ASSET = 'off_balance_asset';
    public const OFF_BALANCE_LIABILITY = 'off_balance_liability';

    private const GROUPS = [
        // Long-term assets
        0 => [self::ASSET, 'p004'],
        1 => [self::ASSET, 'p018'],
        2 => [self::ASSET, 'p010'],
        3 => [self::ASSET, 'p010'],
        4 => [self::ASSET, 'p010'],
        5 => [self::ASSET, 'p010'],
        6 => [self::ASSET, 'p020'],
        7 => [self::ASSET, 'p024'],
        8 => [self::ASSET, 'p027'],
        // Short-term assets
        10 => [self::ASSET, 'p052'],
        11 => [self::ASSET, 'p052'],
        12 => [self::ASSET, 'p048'],
        13 => [self::ASSET, 'p048'],
        14 => [self::ASSET, 'p048'],
        15 => [self::ASSET, 'p048'],
        16 => [self::ASSET, 'p048'],
        17 => [self::ASSET, 'p041'],
        18 => [self::ASSET, 'p045'],
        19 => [self::ASSET, 'p053'],
        // Short-term liabilities
        21 => [self::LIABILITY, 'p086'],
        22 => [self::LIABILITY, 'p091'],
        23 => [self::LIABILITY, 'p091'],
        24 => [self::LIABILITY, 'p091'],
        25 => [self::LIABILITY, 'p091'],
        26 => [self::LIABILITY, 'p091'],
        27 => [self::LIABILITY, 'p087'],
        28 => [self::LIABILITY, 'p091'],
        29 => [self::LIABILITY, 'p095'],
        // Inventories
        30 => [self::ASSET, 'p035'],
        31 => [self::ASSET, 'p035'],
        32 => [self::ASSET, 'p035'],
        60 => [self::ASSET, 'p036'],
        61 => [self::ASSET, 'p037'],
        63 => [self::ASSET, 'p037'],
        65 => [self::ASSET, 'p038'],
        66 => [self::ASSET, 'p038'],
        67 => [self::ASSET, 'p033'],
        // Costs
        40 => [self::EXPENSE, 'p130'],
        41 => [self::EXPENSE, 'p134'],
        43 => [self::EXPENSE, 'p145'],
        44 => [self::EXPENSE, 'p148b'],
        45 => [self::EXPENSE, 'p169'],
        47 => [self::EXPENSE, 'p143'],
        48 => [self::EXPENSE, 'p148b'],
        // Costs carried over (49 credit) and the cost of goods sold (70/71 debit): the
        // itemised costs of class 4 stay the ones shown, and the net is the change in inventories.
        49 => [self::INVENTORY_CHANGE, 'inventory'],
        70 => [self::INVENTORY_CHANGE, 'inventory'],
        71 => [self::INVENTORY_CHANGE, 'inventory'],
        72 => [self::EXPENSE, 'p147'],
        74 => [self::EXPENSE, 'p169'],
        75 => [self::EXPENSE, 'p181'],
        // Revenue
        76 => [self::REVENUE, 'p125'],
        77 => [self::REVENUE, 'p163'],
        78 => [self::REVENUE, 'p180'],
        79 => [self::REVENUE, 'p123'],
        // Result accounts. A sole trader's income tax is the owner's own: it leaves the capital, not the result.
        80 => [self::BOOKED_RESULT, 'result'],
        81 => [self::LIABILITY, 'p060b'],
        82 => [self::BOOKED_RESULT, 'result'],
        89 => [self::BOOKED_RESULT, 'result'],
        // Capital and long-term liabilities
        90 => [self::LIABILITY, 'p058'],
        93 => [self::BOOKED_RESULT, 'result'],
        94 => [self::LIABILITY, 'p067'],
        95 => [self::LIABILITY, 'p301'],
        96 => [self::LIABILITY, 'p073'],
        97 => [self::LIABILITY, 'p076'],
        98 => [self::LIABILITY, 'p080'],
    ];

    private const ACCOUNTS = [
        7 => [self::ASSET, 'p009'],
        130 => [self::ASSET, 'p010'],
        131 => [self::ASSET, 'p004'],
        132 => [self::ASSET, 'p039'],
        // Staff costs
        470 => [self::EXPENSE, 'p140'],
        471 => [self::EXPENSE, 'p140'],
        472 => [self::EXPENSE, 'p141'],
        473 => [self::EXPENSE, 'p140'],
        474 => [self::EXPENSE, 'p142'],
        475 => [self::EXPENSE, 'p140'],
        476 => [self::EXPENSE, 'p140'],
        477 => [self::EXPENSE, 'p140'],
        478 => [self::EXPENSE, 'p143'],
        484 => [self::EXPENSE, 'p148a'],
        702 => [self::EXPENSE, 'p129'],
        703 => [self::EXPENSE, 'p148b'],
        704 => [self::EXPENSE, 'p148b'],
        711 => [self::EXPENSE, 'p129'],
        720 => [self::EXPENSE, 'p146'],
        744 => [self::EXPENSE, 'p174'],
        745 => [self::EXPENSE, 'p174'],
        746 => [self::EXPENSE, 'p174'],
        747 => [self::EXPENSE, 'p168'],
        748 => [self::EXPENSE, 'p168'],
        749 => [self::EXPENSE, 'p168'],
        // Sales
        760 => [self::REVENUE, 'p111'],
        761 => [self::REVENUE, 'p115'],
        762 => [self::REVENUE, 'p111'],
        763 => [self::REVENUE, 'p115'],
        768 => [self::REVENUE, 'p124'],
        770 => [self::REVENUE, 'p155'],
        771 => [self::REVENUE, 'p155'],
        772 => [self::REVENUE, 'p155'],
        773 => [self::REVENUE, 'p155'],
        774 => [self::REVENUE, 'p160'],
        775 => [self::REVENUE, 'p160'],
        778 => [self::REVENUE, 'p155'],
        779 => [self::REVENUE, 'p155'],
        785 => [self::REVENUE, 'p179'],
        815 => [self::BOOKED_RESULT, 'result'],
        // Capital movements of the owner
        918 => [self::LIABILITY, 'p060a'],
        919 => [self::LIABILITY, 'p060b'],
        // A sole trader has no retained earnings line: results carried over sit in the owner's capital.
        930 => [self::LIABILITY, 'p060b'],
        931 => [self::LIABILITY, 'p060b'],
        966 => [self::LIABILITY, 'p074'],
        967 => [self::LIABILITY, 'p074'],
        968 => [self::LIABILITY, 'p074'],
        // Off-balance records
        990 => [self::OFF_BALANCE_ASSET, 'p054'],
        991 => [self::OFF_BALANCE_ASSET, 'p054'],
        992 => [self::OFF_BALANCE_ASSET, 'p054'],
        993 => [self::OFF_BALANCE_ASSET, 'p054'],
        994 => [self::OFF_BALANCE_ASSET, 'p054'],
        995 => [self::OFF_BALANCE_LIABILITY, 'p096'],
        996 => [self::OFF_BALANCE_LIABILITY, 'p096'],
        997 => [self::OFF_BALANCE_LIABILITY, 'p096'],
        998 => [self::OFF_BALANCE_LIABILITY, 'p096'],
        999 => [self::OFF_BALANCE_LIABILITY, 'p096'],
    ];

    /**
     * @return array{0: string, 1: string}|null the side and the line, or null when the account has no line
     */
    public static function lineFor(int $accountNumber, int $groupNumber): ?array
    {
        return self::ACCOUNTS[$accountNumber]
            // A four-digit sub-account follows its three-digit parent.
            ?? ($accountNumber >= 1000 ? self::ACCOUNTS[intdiv($accountNumber, 10)] ?? null : null)
            ?? self::GROUPS[$groupNumber]
            ?? null;
    }

    /**
     * Income and expense accounts (classes 4 and 7) make up the year's result.
     */
    public static function isResultAccount(int $groupNumber): bool
    {
        $class = intdiv($groupNumber, 10);

        return $class === 4 || $class === 7;
    }

    public static function isDebitSide(string $side): bool
    {
        return in_array($side, [self::ASSET, self::EXPENSE, self::OFF_BALANCE_ASSET], true);
    }
}
