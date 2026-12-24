<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Checkout;

/**
 * What the customer entered in the checkout, normalized (trimmed, length-limited, no control characters).
 * Stored on the cart between requests. Validation is done by the checkout form (EXT:form, CheckoutValidator).
 */
final readonly class CheckoutData
{
    public const ADDRESS_FIELDS = ['company', 'first_name', 'last_name', 'street', 'zip', 'city', 'region', 'country'];
    private const MAX = ['zip' => 16, 'region' => 100, 'country' => 2, 'phone' => 64, 'comment' => 2000];

    /**
     * @param array<string, string> $billing
     * @param array<string, string> $shipping
     */
    public function __construct(
        public string $email = '',
        public string $phone = '',
        public array $billing = [],
        public bool $shippingSame = true,
        public array $shipping = [],
        public int $shippingMethod = 0,
        public int $paymentMethod = 0,
        public string $comment = '',
        public bool $termsAccepted = false,
        /** entered coupon code (upper case), checked by the cart rules */
        public string $coupon = '',
        /** the buyer's order reference or public-sector routing id (Leitweg-ID), BT-10 of the e-invoice */
        public string $buyerReference = '',
        /** the buyer's VAT number (BT-48), upper case without spaces */
        public string $buyerVatId = '',
        /**
         * Fields of the checkout form the shop does not know (added by the integrator): stored with the order.
         *
         * @var list<array{identifier: string, label: string, value: string}>
         */
        public array $additionalFields = [],
        /** SEPA direct debit of the shop: account holder and IBAN (upper case, no spaces) */
        public string $sepaAccountHolder = '',
        public string $sepaIban = '',
        /** the customer gave the mandate – like the terms, confirmed anew for every order */
        public bool $sepaMandate = false,
    ) {}

    public static function fromArray(array $input): self
    {
        $address = static function (mixed $raw): array {
            $raw = is_array($raw) ? $raw : [];
            $result = [];
            foreach (self::ADDRESS_FIELDS as $field) {
                $result[$field] = self::clean($raw[$field] ?? '', self::MAX[$field] ?? 255);
            }
            $result['country'] = strtoupper($result['country']);
            // states and provinces as code ("Michigan" → "MI") where the country has a list
            $result['region'] = \WapplerSystems\Commerce\Address\Regions::normalize($result['country'], $result['region']);
            return $result;
        };
        return new self(
            self::clean($input['email'] ?? '', 255),
            self::clean($input['phone'] ?? '', self::MAX['phone']),
            $address($input['billing'] ?? []),
            // a checkbox: missing in the POST = unchecked; the stored array always carries it
            (bool)($input['shipping_same'] ?? false),
            $address($input['shipping'] ?? []),
            (int)($input['shipping_method'] ?? 0),
            (int)($input['payment_method'] ?? 0),
            self::clean($input['comment'] ?? '', self::MAX['comment'], true),
            (bool)($input['terms'] ?? false),
            \WapplerSystems\Commerce\Promotion\CartRuleEngine::normalizeCode(self::clean($input['coupon'] ?? '', 64)),
            self::clean($input['buyer_reference'] ?? '', 100),
            strtoupper((string)preg_replace('/[\s.\-]+/', '', self::clean($input['buyer_vat_id'] ?? '', 30))),
            self::additional($input['additional_fields'] ?? []),
            self::clean($input['sepa_account_holder'] ?? '', 70),
            \WapplerSystems\Commerce\Payment\Sepa\SepaMandate::normalizeIban(self::clean($input['sepa_iban'] ?? '', 50)),
            (bool)($input['sepa_mandate'] ?? false),
        );
    }

    /** For storing on the cart; the terms are confirmed anew for every order. */
    public function toArray(): array
    {
        return [
            'email' => $this->email,
            'phone' => $this->phone,
            'billing' => $this->billing,
            'shipping_same' => $this->shippingSame ? 1 : 0,
            'shipping' => $this->shipping,
            'shipping_method' => $this->shippingMethod,
            'payment_method' => $this->paymentMethod,
            'comment' => $this->comment,
            'coupon' => $this->coupon,
            'buyer_reference' => $this->buyerReference,
            'buyer_vat_id' => $this->buyerVatId,
            'additional_fields' => $this->additionalFields,
            'sepa_account_holder' => $this->sepaAccountHolder,
            'sepa_iban' => $this->sepaIban,
        ];
    }

    /** Address the goods go to (billing address unless a different one was given). */
    public function deliveryAddress(): array
    {
        return $this->shippingSame ? $this->billing : $this->shipping;
    }

    /** @return list<array{identifier: string, label: string, value: string}> */
    private static function additional(mixed $raw): array
    {
        $result = [];
        foreach (is_array($raw) ? array_slice($raw, 0, 50) : [] as $field) {
            if (!is_array($field) || !is_string($field['identifier'] ?? null) || $field['identifier'] === '') {
                continue;
            }
            $result[] = [
                'identifier' => self::clean($field['identifier'], 100),
                'label' => self::clean($field['label'] ?? '', 255),
                'value' => self::clean($field['value'] ?? '', 5000, true),
            ] + (is_scalar($field['raw'] ?? null) ? ['raw' => self::clean($field['raw'], 5000)] : [])
              + (($field['type'] ?? '') === 'checkbox' ? ['type' => 'checkbox'] : []);
        }
        return $result;
    }

    private static function clean(mixed $value, int $max, bool $multiLine = false): string
    {
        if (!is_scalar($value)) {
            return '';
        }
        $value = str_replace("\r\n", "\n", (string)$value);
        $value = (string)preg_replace($multiLine ? '/[^\P{C}\n]/u' : '/\p{C}/u', '', $value);
        return mb_substr(trim($value), 0, $max);
    }
}
