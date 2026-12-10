<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tax;

/**
 * Tax classes of products, shipping and payment fees. The rate per country is a record (taxrate); a class without
 * rate for the country (and without a rate for "all countries") is taxed at 0 %.
 * CH: standard 8.1 %, reduced 2.6 % (food, books, medicines), special 3.8 % (accommodation).
 */
final class TaxClass
{
    public const STANDARD = 'standard';
    public const REDUCED = 'reduced';
    public const SPECIAL = 'special';
    public const EXEMPT = 'exempt';

    /** @return list<array{label: string, value: string}> select items for TCA */
    public static function tcaItems(): array
    {
        $ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:tax_class.';
        return array_map(
            static fn(string $class) => ['label' => $ll . $class, 'value' => $class],
            [self::STANDARD, self::REDUCED, self::SPECIAL, self::EXEMPT]
        );
    }
}
