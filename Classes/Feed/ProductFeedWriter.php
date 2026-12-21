<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Feed;

/**
 * Feed items as Google Merchant Center RSS 2.0 (namespace g:) or as CSV with the attribute names as header (idealo,
 * billiger.de and most portals map the columns once). Lists (additional_image_link) become repeated elements in XML
 * and a comma-separated cell in CSV.
 */
final class ProductFeedWriter
{
    public const COLUMNS = [
        'id', 'item_group_id', 'title', 'description', 'link', 'image_link', 'additional_image_link', 'availability', 'price',
        'sale_price', 'brand', 'gtin', 'mpn', 'identifier_exists', 'condition', 'product_type', 'shipping_weight',
    ];

    /** @param iterable<array<string, string|list<string>>> $items */
    public function xml(iterable $items, string $title, string $link, string $description): string
    {
        $xml = new \XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('rss');
        $xml->writeAttribute('version', '2.0');
        $xml->writeAttribute('xmlns:g', 'http://base.google.com/ns/1.0');
        $xml->startElement('channel');
        $xml->writeElement('title', $title);
        $xml->writeElement('link', $link);
        $xml->writeElement('description', $description);
        foreach ($items as $item) {
            $xml->startElement('item');
            foreach ($item as $name => $value) {
                foreach ((array)$value as $single) {
                    $xml->writeElement('g:' . $name, self::clean((string)$single));
                }
            }
            $xml->endElement();
        }
        $xml->endElement();
        $xml->endElement();
        $xml->endDocument();
        return $xml->outputMemory();
    }

    /**
     * @param iterable<array<string, string|list<string>>> $items
     * @return string UTF-8 with BOM (spreadsheets), comma-separated, RFC 4180 quoting
     */
    public function csv(iterable $items): string
    {
        $rows = [];
        $columns = self::COLUMNS;
        foreach ($items as $item) {
            // attributes added by listeners get their own column after the standard ones
            foreach (array_keys($item) as $name) {
                if (!in_array($name, $columns, true)) {
                    $columns[] = $name;
                }
            }
            $rows[] = $item;
        }
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, $columns, ',', '"', '');
        foreach ($rows as $item) {
            fputcsv($stream, array_map(static fn(string $column) => self::clean(implode(',', (array)($item[$column] ?? ''))), $columns), ',', '"', '');
        }
        rewind($stream);
        $csv = (string)stream_get_contents($stream);
        fclose($stream);
        return $csv;
    }

    /** No control characters (invalid in XML 1.0, line breaks in a CSV cell confuse importers). */
    private static function clean(string $value): string
    {
        return (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value);
    }
}
