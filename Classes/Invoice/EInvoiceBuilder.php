<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Invoice;

use horstoeko\zugferd\ZugferdDocumentBuilder;
use horstoeko\zugferd\ZugferdProfiles;
use TYPO3\CMS\Core\Site\Entity\Site;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Order\OrderRepository;

/**
 * Structured invoice data (EN 16931, UN/CEFACT CII) of an order, for ZUGFeRD/Factur-X (profile EN 16931, embedded in
 * a PDF/A-3) and XRechnung 3 (plain XML). Built with horstoeko/zugferd.
 *
 * Amounts: EN 16931 works with net amounts. For shops with gross prices the net amount of every line is
 * row total − discount share − tax share (all stored on the order item), shipping and payment fee are document level
 * charges with their stored tax share. The tax per rate is the stored one; net bases are the sums of the parts – so
 * lines + charges + tax add up exactly to the grand total. Cart discounts are already contained in the line amounts.
 */
final readonly class EInvoiceBuilder
{
    public function __construct(
        private OrderRepository $orders,
        private \WapplerSystems\Commerce\Refund\CreditMemoRepository $memos,
    ) {}

    /** Number of the invoice: own invoice number range, else the order number. */
    public static function invoiceNumber(array $order): string
    {
        return trim((string)($order['invoice_number'] ?? '')) ?: (string)$order['order_number'];
    }

    /** E-invoices switched on for the site and the seller data complete. */
    public static function isEnabledFor(Site $site): bool
    {
        $invoice = InvoiceSettings::fromSite($site);
        return $invoice->eInvoice && self::missingSettings($invoice, CheckoutSettings::fromSite($site)) === [];
    }

    /** Missing seller data for a valid e-invoice; empty = ready. */
    public static function missingSettings(InvoiceSettings $invoice, CheckoutSettings $checkout): array
    {
        $missing = [];
        foreach (['creditorName' => $invoice->creditorName, 'creditorStreet' => $invoice->creditorStreet, 'creditorZip' => $invoice->creditorZip,
            'creditorCity' => $invoice->creditorCity, 'vatId' => $invoice->vatId] as $key => $value) {
            if (trim($value) === '') {
                $missing[] = $key;
            }
        }
        if (($invoice->contactEmail ?: $checkout->shopEmail) === '') {
            $missing[] = 'contactEmail';
        }
        return $missing;
    }

    /**
     * @param array<string, mixed> $order
     * @param array<string, mixed>|null $memo a credit memo of the order: credit note (381) with its lines and totals
     */
    public function build(array $order, Site $site, bool $xrechnung = false, ?array $memo = null): ZugferdDocumentBuilder
    {
        $creditNote = $memo !== null;
        $items = null;
        $invoiceNumber = self::invoiceNumber($order);
        if ($memo !== null) {
            ['order' => $order, 'items' => $items] = $this->memos->asDocument($order, $memo);
        }
        $invoice = InvoiceSettings::fromSite($site, (int)($order['order_language'] ?? 0));
        $checkout = CheckoutSettings::fromSite($site, (int)($order['order_language'] ?? 0));
        $currency = (string)$order['currency'];
        $inclTax = (bool)$order['prices_include_tax'];
        // EU reverse charge: category AE ("VAT reverse charge") at 0 %, with the exemption reason
        $reverseCharge = (bool)($order['reverse_charge'] ?? false);
        $category = static fn(string $rate): string => $reverseCharge ? 'AE' : self::category($rate);
        $date = (new \DateTimeImmutable())->setTimestamp((int)$order['crdate']);
        $doc = ZugferdDocumentBuilder::createNew($xrechnung ? ZugferdProfiles::PROFILE_XRECHNUNG_3 : ZugferdProfiles::PROFILE_EN16931);
        if ($memo !== null) {
            // credit note: own number and date, refers to the invoice (BT-25/26), amounts stay positive
            $doc->setDocumentInformation((string)$memo['number'], '381', (new \DateTimeImmutable())->setTimestamp((int)$memo['crdate']), $currency);
            $doc->setDocumentInvoiceReferencedDocument($invoiceNumber, null, $date);
        } else {
            $doc->setDocumentInformation($invoiceNumber, '380', $date, $currency);
        }
        // BT-10: the buyer's reference / Leitweg-ID; XRechnung requires one – without it, the order number
        $doc->setDocumentBuyerReference(trim((string)($order['buyer_reference'] ?? '')) ?: (string)$order['order_number']);

        $email = $invoice->contactEmail ?: $checkout->shopEmail;
        $doc->setDocumentSeller($invoice->creditorName)
            ->setDocumentSellerAddress(trim($invoice->creditorStreet . ' ' . $invoice->creditorBuildingNumber), null, null, $invoice->creditorZip, $invoice->creditorCity, $invoice->creditorCountry)
            ->addDocumentSellerTaxRegistration('VA', $invoice->vatId)
            ->setDocumentSellerContact($invoice->contactName ?: $invoice->creditorName, null, $invoice->contactPhone ?: null, null, $email)
            ->setDocumentSellerCommunication('EM', $email);

        $buyerName = trim((string)$order['billing_company']) !== ''
            ? (string)$order['billing_company']
            : trim($order['billing_first_name'] . ' ' . $order['billing_last_name']);
        $doc->setDocumentBuyer($buyerName)
            ->setDocumentBuyerAddress((string)$order['billing_street'], trim((string)$order['billing_company']) !== '' ? trim($order['billing_first_name'] . ' ' . $order['billing_last_name']) : null, null, (string)$order['billing_zip'], (string)$order['billing_city'], (string)$order['billing_country'], ((string)($order['billing_region'] ?? '')) ?: null)
            ->setDocumentBuyerCommunication('EM', (string)$order['email']);
        if (trim((string)($order['buyer_vat_id'] ?? '')) !== '') {
            $doc->addDocumentBuyerTaxRegistration('VA', (string)$order['buyer_vat_id']);
        }
        if ((string)$order['shipping_last_name'] !== '') {
            $doc->setDocumentShipTo(trim(((string)$order['shipping_company'] !== '' ? $order['shipping_company'] . ', ' : '') . $order['shipping_first_name'] . ' ' . $order['shipping_last_name']))
                ->setDocumentShipToAddress((string)$order['shipping_street'], null, null, (string)$order['shipping_zip'], (string)$order['shipping_city'], (string)$order['shipping_country'], ((string)($order['shipping_region'] ?? '')) ?: null);
        }
        // BT-72 delivery date: shipped date, else the order date
        $doc->setDocumentSupplyChainEvent((new \DateTimeImmutable())->setTimestamp((int)($order['shipped_at'] ?? 0) ?: (int)$order['crdate']));

        $bases = [];
        $lineTotal = '0.00';
        $position = 0;
        $items ??= $this->orders->findItems((int)$order['uid']);
        foreach ($items as $item) {
            $rate = self::rate((string)$item['tax_rate']);
            $net = bcsub((string)$item['row_total'], (string)$item['discount_amount'], 2);
            if ($inclTax) {
                $net = bcsub($net, (string)$item['tax_amount'], 2);
            }
            $quantity = max(1, (int)$item['quantity']);
            $doc->addNewPosition((string)++$position)
                ->setDocumentPositionProductDetails((string)$item['title'], trim((string)$item['details']) !== '' ? (string)$item['details'] : null, (string)$item['sku'] !== '' ? (string)$item['sku'] : null)
                ->setDocumentPositionNetPrice((float)bcdiv($net, (string)$quantity, 4))
                ->setDocumentPositionQuantity((float)$quantity, 'H87')
                ->addDocumentPositionTax($category($rate), 'VAT', (float)$rate)
                ->setDocumentPositionLineSummation((float)$net);
            $bases[$rate] = bcadd($bases[$rate] ?? '0.00', $net, 2);
            $lineTotal = bcadd($lineTotal, $net, 2);
        }

        $chargeTotal = '0.00';
        foreach ($this->charges($order, $items) as [$amount, $tax, $rate, $reason]) {
            $net = $inclTax ? bcsub($amount, $tax, 2) : $amount;
            $doc->addDocumentAllowanceCharge((float)$net, true, $category($rate), 'VAT', (float)$rate, null, null, null, null, null, null, $reason);
            $bases[$rate] = bcadd($bases[$rate] ?? '0.00', $net, 2);
            $chargeTotal = bcadd($chargeTotal, $net, 2);
        }

        $taxes = [];
        foreach (json_decode((string)$order['tax_breakdown'], true) ?: [] as $line) {
            $taxes[self::rate((string)$line['rate'])] = bcadd('0', (string)$line['amount'], 2);
        }
        ksort($bases, SORT_NUMERIC);
        $taxTotal = '0.00';
        foreach ($bases as $rate => $basis) {
            $tax = $taxes[$rate] ?? '0.00';
            $reverseCharge
                ? $doc->addDocumentTax('AE', 'VAT', (float)$basis, 0.0, 0.0, 'Reverse charge', 'VATEX-EU-AE')
                : $doc->addDocumentTax(self::category((string)$rate), 'VAT', (float)$basis, (float)$tax, (float)$rate);
            $taxTotal = bcadd($taxTotal, $tax, 2);
        }

        $basisTotal = bcadd($lineTotal, $chargeTotal, 2);
        $grand = bcadd($basisTotal, $taxTotal, 2);
        // a credit note is "paid" to the buyer: the full amount is due (refund), nothing prepaid
        $paid = !$creditNote && $order['payment_status'] === 'paid';
        $doc->setDocumentSummation((float)$grand, $paid ? 0.0 : (float)$grand, (float)$lineTotal, (float)$chargeTotal, 0.0, (float)$basisTotal, (float)$taxTotal, null, $paid ? (float)$grand : 0.0);

        // payment instructions (BG-16) are mandatory in XRechnung – also for paid invoices and credit notes
        if ($creditNote) {
            $doc->addDocumentPaymentMean('1', 'Refund / Erstattung');
        } elseif (SwissQrBill::isValidIban($invoice->iban) && (string)$order['payment_provider'] !== 'cash') {
            // SEPA credit transfer only for EUR; a CHF account is an ordinary credit transfer (30)
            $currency === 'EUR'
                ? $doc->addDocumentPaymentMeanToCreditTransfer($invoice->iban, $invoice->creditorName, null, null, (string)$order['order_number'])
                : $doc->addDocumentPaymentMeanToCreditTransferNonSepa($invoice->iban, $invoice->creditorName, null, null, (string)$order['order_number']);
        } elseif ((string)$order['payment_provider'] === 'cash') {
            $doc->addDocumentPaymentMean('10', (string)$order['payment_title']);
        } else {
            $doc->addDocumentPaymentMean('1', (string)$order['payment_title']);
        }
        $due = $date->modify('+' . $invoice->paymentTermDays . ' days');
        if ($creditNote) {
            $doc->addDocumentPaymentTerm(sprintf('Refund of invoice %1$s / Erstattung zur Rechnung %1$s', $invoiceNumber));
        } elseif ($paid) {
            $doc->addDocumentPaymentTerm('Paid / bezahlt');
        } else {
            $doc->addDocumentPaymentTerm(sprintf('Payable by %s / zahlbar bis %s', $due->format('Y-m-d'), $due->format('d.m.Y')), $due);
        }
        return $doc;
    }

    /**
     * Shipping and payment fee: [gross or net amount as stored, tax share, rate, reason]. Orders from before the tax
     * shares were stored get them from the tax breakdown (remainder per rate after the lines).
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string}>
     */
    private function charges(array $order, array $items): array
    {
        $charges = [];
        $shipping = bcadd((string)$order['shipping_total'], '0', 2);
        $fee = bcadd((string)$order['payment_fee'], '0', 2);
        $legacy = bccomp((string)($order['shipping_tax_rate'] ?? '0'), '0', 4) === 0 && bccomp((string)($order['payment_fee_tax_rate'] ?? '0'), '0', 4) === 0;
        if ($legacy && (bccomp($shipping, '0', 2) > 0 || bccomp($fee, '0', 2) > 0)) {
            [$shippingTax, $shippingRate, $feeTax, $feeRate] = $this->legacyChargeTaxes($order, $shipping, $fee, $items);
        } else {
            $shippingTax = bcadd((string)($order['shipping_tax'] ?? '0'), '0', 2);
            $shippingRate = self::rate((string)($order['shipping_tax_rate'] ?? '0'));
            $feeTax = bcadd((string)($order['payment_fee_tax'] ?? '0'), '0', 2);
            $feeRate = self::rate((string)($order['payment_fee_tax_rate'] ?? '0'));
        }
        if (bccomp($shipping, '0', 2) > 0) {
            $charges[] = [$shipping, $shippingTax, $shippingRate, 'Versand / shipping: ' . $order['shipping_title']];
        }
        if (bccomp($fee, '0', 2) > 0) {
            $charges[] = [$fee, $feeTax, $feeRate, 'Zahlungsgebühr / payment fee: ' . $order['payment_title']];
        }
        return $charges;
    }

    /** @return array{0: string, 1: string, 2: string, 3: string} */
    private function legacyChargeTaxes(array $order, string $shipping, string $fee, array $items): array
    {
        $remainder = [];
        foreach (json_decode((string)$order['tax_breakdown'], true) ?: [] as $line) {
            $remainder[self::rate((string)$line['rate'])] = bcadd('0', (string)$line['amount'], 2);
        }
        foreach ($items as $item) {
            $rate = self::rate((string)$item['tax_rate']);
            $remainder[$rate] = bcsub($remainder[$rate] ?? '0.00', (string)$item['tax_amount'], 2);
        }
        arsort($remainder, SORT_NUMERIC);
        $rate = (string)(array_key_first($remainder) ?? '0');
        $tax = $remainder[$rate] ?? '0.00';
        $sum = bcadd($shipping, $fee, 2);
        $shippingTax = bccomp($sum, '0', 2) > 0 ? bcdiv(bcmul($tax, $shipping, 6), $sum, 2) : '0.00';
        return [$shippingTax, $rate, bcsub($tax, $shippingTax, 2), $rate];
    }

    /** "8.1000" → "8.1", "19.0000" → "19" */
    private static function rate(string $rate): string
    {
        $rate = rtrim(rtrim(bcadd($rate, '0', 4), '0'), '.');
        return $rate === '' ? '0' : $rate;
    }

    /** S = standard (any rate > 0), Z = zero rated; AE (reverse charge) is decided per order in build() */
    private static function category(string $rate): string
    {
        return bccomp($rate, '0', 4) > 0 ? 'S' : 'Z';
    }
}
