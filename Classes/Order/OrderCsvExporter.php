<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Order;

/**
 * Orders as CSV for accounting and spreadsheets: UTF-8 with BOM, semicolon, amounts with a dot (unambiguous for
 * imports), dates as Y-m-d H:i. Cells starting with = + - @ (or tab/CR) get a leading apostrophe, so a customer
 * name like "=HYPERLINK(…)" stays text in Excel/LibreOffice (CSV injection).
 */
final class OrderCsvExporter
{
    private const ORDER_COLUMNS = [
        'order_number', 'crdate', 'status', 'payment_status', 'email', 'phone', 'buyer_reference', 'buyer_vat_id',
        'billing_company', 'billing_first_name', 'billing_last_name', 'billing_street', 'billing_zip', 'billing_city', 'billing_region', 'billing_country',
        'shipping_company', 'shipping_first_name', 'shipping_last_name', 'shipping_street', 'shipping_zip', 'shipping_city', 'shipping_region', 'shipping_country',
        'shipping_title', 'payment_title', 'currency', 'prices_include_tax',
        'subtotal', 'discount_total', 'coupon_code', 'shipping_total', 'payment_fee', 'tax_total', 'grand_total',
        'tracking_number', 'paid_at', 'shipped_at', 'completed_at', 'canceled_at', 'comment', 'additional_fields',
    ];
    private const ITEM_COLUMNS = ['sku', 'title', 'details', 'quantity', 'unit_price', 'row_total', 'discount_amount', 'tax_rate', 'tax_amount'];
    private const DATES = ['crdate', 'paid_at', 'shipped_at', 'completed_at', 'canceled_at'];
    private const AMOUNTS = ['subtotal', 'discount_total', 'discount_amount', 'shipping_total', 'payment_fee', 'tax_total', 'grand_total', 'unit_price', 'row_total', 'tax_rate', 'tax_amount'];

    /** @param list<array<string, mixed>> $orders */
    public function orders(array $orders): string
    {
        $lines = [self::ORDER_COLUMNS];
        foreach ($orders as $order) {
            $lines[] = $this->values($order, self::ORDER_COLUMNS);
        }
        return $this->csv($lines);
    }

    /**
     * One row per item with the order number, date, status and customer in front.
     *
     * @param list<array<string, mixed>> $orders
     * @param callable(int): list<array<string, mixed>> $items
     */
    public function items(array $orders, callable $items): string
    {
        $head = ['order_number', 'crdate', 'status', 'payment_status', 'email', 'billing_last_name', 'currency'];
        $lines = [[...$head, ...self::ITEM_COLUMNS]];
        foreach ($orders as $order) {
            $front = $this->values($order, $head);
            foreach ($items((int)$order['uid']) as $item) {
                $lines[] = [...$front, ...$this->values($item, self::ITEM_COLUMNS)];
            }
        }
        return $this->csv($lines);
    }

    /** @return list<string> */
    private function values(array $row, array $columns): array
    {
        $values = [];
        foreach ($columns as $column) {
            $value = $row[$column] ?? '';
            if ($column === 'additional_fields') {
                // fields the integrator added to the checkout: "Label: value | Label: value"
                $fields = json_decode((string)$value, true) ?: [];
                $checked = ($GLOBALS['LANG'] ?? null)?->sL('LLL:EXT:ws_commerce/Resources/Private/Language/locallang.xlf:additionalField.checked') ?: 'yes';
                $value = implode(' | ', array_map(static fn(array $f) => $f['label'] . ': ' . (($f['type'] ?? '') === 'checkbox' ? $checked : str_replace(["\r", "\n"], ' ', (string)$f['value'])), $fields));
            } elseif (in_array($column, self::DATES, true)) {
                $value = (int)$value > 0 ? date('Y-m-d H:i', (int)$value) : '';
            } elseif (in_array($column, self::AMOUNTS, true)) {
                // decimal(12,4) → 2 places; stored amounts are already rounded to cents, tax rates have at most 2 places
                $value = bcadd(is_numeric($value) ? (string)$value : '0', '0', 2);
            }
            $values[] = (string)$value;
        }
        return $values;
    }

    /** @param list<list<string>> $lines */
    /**
     * Any table in the same format (reports): first line = column names.
     *
     * @param list<list<string>> $lines
     */
    public function table(array $lines): string
    {
        return $this->csv(array_map(static fn(array $line) => array_map('strval', $line), $lines));
    }

    private function csv(array $lines): string
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");
        foreach ($lines as $line) {
            fputcsv($handle, array_map($this->neutralize(...), $line), ';', '"', '');
        }
        rewind($handle);
        $csv = (string)stream_get_contents($handle);
        fclose($handle);
        return $csv;
    }

    private function neutralize(string $value): string
    {
        // amounts like -5.00 stay numbers
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) && !is_numeric($value)) {
            return "'" . $value;
        }
        return $value;
    }
}
