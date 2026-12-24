<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\ImportExport;

/**
 * The CSV format of the product import/export (Magento: catalog_product import).
 *
 * One row per product (SKU). A header row names the columns: the fixed columns below, every other column is an
 * attribute code. Rows with "store" and/or "language" set are additional rows for an existing SKU: "store" (site
 * identifier) carries store prices and the values of attributes with "value per store", "language" (sys_language_uid)
 * the translated title/slug and the values of translatable attributes.
 *
 * Cells: empty = leave unchanged, __EMPTY__ = clear. Lists are separated by "|". Option attributes use the option
 * labels of the default language. Categories are paths "Parent/Child", images FAL identifiers "1:/folder/file.jpg".
 * Tier prices: "qty:value" with optional "%" (discount in percent), "@customer group title" and "#store", e.g.
 * "10:9.50|50:5%@Retailers#ch".
 */
final class ProductCsv
{
    public const EMPTY = '__EMPTY__';
    public const LIST = '|';

    /** product record fields written as they are (scalar columns of the product table) */
    public const FIELDS = ['product_type', 'title', 'slug', 'price', 'special_price', 'special_from', 'special_to', 'tax_class', 'stock', 'min_sale_qty', 'max_sale_qty', 'qty_increments', 'backorders', 'manage_stock', 'weight', 'length', 'width', 'height', 'request_only', 'price_type', 'sites', 'hidden', 'visibility', 'msrp', 'short_description', 'description', 'meta_title', 'meta_description'];

    /** columns resolved by the importer */
    public const RELATIONS = ['attribute_set', 'parent_sku', 'categories', 'images', 'related_skus', 'upsell_skus', 'crosssell_skus', 'grouped_skus', 'tier_prices'];

    public const SCOPE = ['store', 'language'];

    /** columns allowed in a store row / a language row besides sku and the scope */
    public const STORE_FIELDS = ['price', 'special_price'];
    public const LANGUAGE_FIELDS = ['title', 'slug', 'short_description', 'description', 'meta_title', 'meta_description'];

    /** link columns → link_type of tx_wscommerce_domain_model_productlink */
    public const LINKS = ['related_skus' => 'related', 'upsell_skus' => 'upsell', 'crosssell_skus' => 'crosssell', 'grouped_skus' => 'grouped'];

    /** @return list<string> */
    public static function fixedColumns(): array
    {
        return ['sku', ...self::SCOPE, ...self::FIELDS, ...self::RELATIONS];
    }

    /** @return list<string> */
    public static function split(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(self::LIST, $value)), static fn(string $v) => $v !== ''));
    }

    /** Delimiter of the header line: ";" (Excel in German locales) or ",". */
    public static function detectDelimiter(string $headerLine): string
    {
        return substr_count($headerLine, ';') >= substr_count($headerLine, ',') ? ';' : ',';
    }

    /**
     * A cell for the export: guards against formula injection in spreadsheet programs (=, +, -, @ at the start),
     * except numbers like "-5" or "+41 44 …".
     */
    public static function cell(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) && !is_numeric($value)) {
            return "'" . $value;
        }
        return $value;
    }
}
