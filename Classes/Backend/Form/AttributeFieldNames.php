<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Backend\Form;

/**
 * Names of the virtual attribute fields in the product form: tx_wscattr_<attribute uid> for the value of the record's
 * language, tx_wscattr_<attribute uid>_s<hash> for the value in one store (site identifiers may contain characters
 * FormEngine does not like in field names, hence a short hash).
 */
final class AttributeFieldNames
{
    public const PREFIX = 'tx_wscattr_';

    public static function general(int $attribute): string
    {
        return self::PREFIX . $attribute;
    }

    public static function store(int $attribute, string $site): string
    {
        return self::PREFIX . $attribute . '_s' . self::siteHash($site);
    }

    public static function siteHash(string $site): string
    {
        return substr(md5($site), 0, 8);
    }

    /** @return array{attribute: int, siteHash: string}|null siteHash '' = general field */
    public static function parse(string $field): ?array
    {
        if (!preg_match('/^' . self::PREFIX . '(\d+)(?:_s([0-9a-f]{8}))?$/', $field, $m)) {
            return null;
        }
        return ['attribute' => (int)$m[1], 'siteHash' => $m[2] ?? ''];
    }
}
