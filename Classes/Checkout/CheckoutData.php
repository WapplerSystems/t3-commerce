<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Checkout;

/**
 * What the customer entered in the checkout, normalized (trimmed, length-limited, no control characters).
 * Stored on the cart between requests; validate() is called when the order is placed.
 */
final readonly class CheckoutData
{
    public const ADDRESS_FIELDS = ['company', 'first_name', 'last_name', 'street', 'zip', 'city', 'country'];
    private const MAX = ['zip' => 16, 'country' => 2, 'phone' => 64, 'comment' => 2000];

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
        ];
    }

    /** Address the goods go to (billing address unless a different one was given). */
    public function deliveryAddress(): array
    {
        return $this->shippingSame ? $this->billing : $this->shipping;
    }

    /**
     * @param list<string> $countries allowed countries
     * @return array<string, string> field path ("billing.zip") => error key
     */
    public function validate(array $countries, bool $needsShippingAddress): array
    {
        $errors = [];
        if ($this->email === '') {
            $errors['email'] = 'required';
        } elseif (filter_var($this->email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'email';
        }
        $errors += $this->validateAddress('billing', $this->billing, $countries);
        if ($needsShippingAddress && !$this->shippingSame) {
            $errors += $this->validateAddress('shipping', $this->shipping, $countries);
        }
        if (!$this->termsAccepted) {
            $errors['terms'] = 'terms';
        }
        // two letters (country, "CHE" for Switzerland) followed by 2–15 letters/digits; checked digits are the tax office's job
        if ($this->buyerVatId !== '' && !preg_match('/^[A-Z]{2,3}[A-Z0-9]{2,15}$/', $this->buyerVatId)) {
            $errors['buyer_vat_id'] = 'vat_id';
        }
        return $errors;
    }

    /** @return array<string, string> */
    private function validateAddress(string $prefix, array $address, array $countries): array
    {
        $errors = [];
        foreach (['first_name', 'last_name', 'street', 'zip', 'city', 'country'] as $field) {
            if (($address[$field] ?? '') === '') {
                $errors[$prefix . '.' . $field] = 'required';
            }
        }
        if (($address['country'] ?? '') !== '' && !in_array($address['country'], $countries, true)) {
            $errors[$prefix . '.country'] = 'country';
        }
        return $errors;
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
