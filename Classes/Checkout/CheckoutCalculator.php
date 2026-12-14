<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Checkout;

use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use WapplerSystems\Commerce\Cart\CartService;
use WapplerSystems\Commerce\Payment\PaymentMethodRepository;
use WapplerSystems\Commerce\Payment\PaymentProviderRegistry;
use WapplerSystems\Commerce\Pricing\Amount;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Promotion\CartRuleEngine;
use WapplerSystems\Commerce\Shipping\ShippingMethodRepository;
use WapplerSystems\Commerce\Tax\TaxCalculator;
use WapplerSystems\Commerce\Tax\TaxClass;
use WapplerSystems\Commerce\Tax\TaxRateRepository;

/**
 * Totals of the checkout from the cart and the customer's choices.
 *
 * - Shipping only if a line is shippable (virtual/downloadable are not); a pickup method needs no shipping address.
 * - Tax country: delivery address, for pickup and goods without shipping the billing address.
 * - Cart rules / coupon (CartRuleEngine) reduce the goods; each line's tax base shrinks by its share of the discount.
 *   "Free shipping" of a rule sets every shipping cost to 0.
 * - Free shipping by method ("free from") is decided on the goods total as displayed (before cart discounts);
 *   payment availability and the percent fee on goods − discount + shipping.
 * - EU reverse charge (commerce.tax.reverseCharge): a business customer with a valid VAT number of another member
 *   state pays no VAT. Gross prices are first reduced to net with the shop country's rate (Magento without "cross
 *   border trade"), then everything is calculated as net prices at 0 %.
 * - Tax per rate on the total, the shares of lines, shipping and fee by delta rounding (TaxCalculator::share()):
 *   the tax lines are exact for the invoice, and the line taxes add up to them.
 * - An invalid or missing choice falls back to the first available method; the page shows what was chosen.
 */
final class CheckoutCalculator
{
    public function __construct(
        private readonly CartService $cart,
        private readonly ShippingMethodRepository $shippingMethods,
        private readonly PaymentMethodRepository $paymentMethods,
        private readonly PaymentProviderRegistry $providers,
        private readonly TaxRateRepository $taxRates,
        private readonly TaxCalculator $tax,
        private readonly CartRuleEngine $cartRules,
        private readonly \Psr\EventDispatcher\EventDispatcherInterface $eventDispatcher,
        private readonly \WapplerSystems\Commerce\Tax\VatIdValidator $vatIds,
    ) {}

    public function calculate(CheckoutData $data, CheckoutSettings $settings, PriceContext $priceContext, SiteLanguage $language, bool $takeNotices = true, int $feUser = 0): CheckoutSummary
    {
        $cart = $this->cart->build($priceContext, $language, $takeNotices);
        $needsShipping = array_filter($cart->lines, static fn($line) => $line->shippable) !== [];
        $fallbackCountry = $settings->countries[0] ?? '';
        $billingCountry = ($data->billing['country'] ?? '') ?: $fallbackCountry;
        $deliveryCountry = (($data->deliveryAddress()['country'] ?? '') ?: $billingCountry);

        $goods = new Amount($cart->subtotal);
        // what has to be shipped: weight, dimensions, volume of the shippable lines
        $shipment = \WapplerSystems\Commerce\Shipping\Shipment::fromLines($cart->lines);
        $weight = $shipment->weight();
        $discount = $this->cartRules->apply($cart->lines, $goods, $data->coupon, $settings->storagePids, $priceContext->customerGroups, $feUser, $data->email, $priceContext->site,
            new \WapplerSystems\Commerce\Promotion\Condition\CartRuleContext($deliveryCountry, (string)($data->deliveryAddress()['zip'] ?? ''), $data->shippingMethod, $data->paymentMethod));
        // free items of the applied rules: extra lines at price 0 – they ship (weight, shipping needed), cost nothing
        $giftLines = $this->cart->giftLines($discount->gifts, $cart, $priceContext, $language);
        if ($giftLines !== []) {
            $cart = new \WapplerSystems\Commerce\Cart\View\CartView([...$cart->lines, ...$giftLines], $cart->subtotal, $cart->itemCount, $cart->notices, $cart->version);
            $needsShipping = array_filter($cart->lines, static fn($line) => $line->shippable) !== [];
            $shipment = \WapplerSystems\Commerce\Shipping\Shipment::fromLines($cart->lines);
            $weight = $shipment->weight();
        }
        // free shipping for matching items only: the shipping cost is computed for the other items
        $chargedShipment = $discount->freeShippingLines === [] ? $shipment
            : \WapplerSystems\Commerce\Shipping\Shipment::fromLines(array_values(array_filter($cart->lines, static fn($line) => !in_array($line->uid, $discount->freeShippingLines, true))));
        $afterDiscount = $goods->subtract($discount->total);

        $shippingMethods = [];
        $shippingMethod = null;
        if ($needsShipping) {
            foreach ($this->shippingMethods->findAvailableForShipment($settings->storagePids, $deliveryCountry, $shipment, (string)($data->deliveryAddress()['region'] ?? '')) as $method) {
                $method['cost'] = $discount->freeShipping || $chargedShipment->isEmpty() ? '0.00'
                    : $discount->reduceShipping(ShippingMethodRepository::cost($method, $goods, $chargedShipment))->toDecimalString(2);
                $shippingMethods[] = $method;
            }
            $shippingMethods = $this->eventDispatcher->dispatch(
                new Event\ModifyShippingMethodsEvent($shippingMethods, $cart, $data, $settings, $deliveryCountry, $weight, $shipment)
            )->getMethods();
            $shippingMethod = $this->choose($shippingMethods, $data->shippingMethod);
        }
        $pickup = $shippingMethod !== null && (bool)$shippingMethod['pickup'];
        $needsShippingAddress = $needsShipping && !$pickup;
        $taxCountry = $needsShippingAddress ? $deliveryCountry : $billingCountry;
        $taxRegion = (string)(($needsShippingAddress ? $data->deliveryAddress() : $data->billing)['region'] ?? '');
        $shippingCost = new Amount($shippingMethod['cost'] ?? '0');

        $paymentMethods = [];
        foreach ($this->paymentMethods->findAvailable($settings->storagePids, $billingCountry, $settings->currency, $priceContext->customerGroups, $afterDiscount->add($shippingCost), (int)($shippingMethod['uid'] ?? 0)) as $method) {
            $provider = (string)$method['provider'];
            if (!$this->providers->has($provider) || !$this->providers->get($provider)->isAvailable($settings->currency)) {
                continue;
            }
            $method['fee'] = PaymentMethodRepository::fee($method, $afterDiscount->add($shippingCost))->toDecimalString(2);
            $paymentMethods[] = $method;
        }
        $paymentMethods = $this->eventDispatcher->dispatch(
            new Event\ModifyPaymentMethodsEvent($paymentMethods, $cart, $data, $settings, $shippingMethod, $afterDiscount->add($shippingCost)->toDecimalString(2), $feUser)
        )->getMethods();
        $paymentMethod = $this->choose($paymentMethods, $data->paymentMethod);
        $paymentFee = new Amount($paymentMethod['fee'] ?? '0');

        [$reverseCharge, $vatIdStatus] = $this->reverseCharge($data, $settings, $taxCountry);
        $pricesIncludeTax = $settings->pricesIncludeTax;
        if ($reverseCharge && $pricesIncludeTax) {
            // gross prices → net with the shop country's rate; from here on everything is net
            $toNet = fn(Amount $gross, string $taxClass): Amount => $gross->subtract(
                (new TaxCalculator())->share($gross, $this->normalizeRate($this->taxRates->rate($taxClass, $settings->originCountry, $settings->storagePids)), true)['tax']
            );
            $lines = [];
            $lineDiscounts = [];
            foreach ($cart->lines as $line) {
                $unit = $toNet(new Amount($line->unitPrice), $line->taxClass);
                $lines[] = new \WapplerSystems\Commerce\Cart\View\CartLineView(...[
                    'unitPrice' => $unit->toDecimalString(2),
                    'regularUnitPrice' => $toNet(new Amount($line->regularUnitPrice), $line->taxClass)->toDecimalString(2),
                    'rowTotal' => (new Amount(bcmul($unit->toDecimalString(2), (string)$line->quantity, 2)))->toDecimalString(2),
                ] + get_object_vars($line));
                if (isset($discount->lineDiscounts[$line->uid])) {
                    $lineDiscounts[$line->uid] = $toNet($discount->lineDiscounts[$line->uid], $line->taxClass);
                }
            }
            $subtotal = array_reduce($lines, static fn(Amount $sum, $l) => $sum->add(new Amount($l->rowTotal)), Amount::zero());
            $cart = new \WapplerSystems\Commerce\Cart\View\CartView($lines, $subtotal->toDecimalString(2), $cart->itemCount, $cart->notices, $cart->version);
            $discountTotal = array_reduce($lineDiscounts, static fn(Amount $sum, Amount $d) => $sum->add($d), Amount::zero());
            $discount = new \WapplerSystems\Commerce\Promotion\CartDiscountResult(
                $this->scaleDiscounts($discount->discounts, $discount->total, $discountTotal),
                $lineDiscounts,
                $discountTotal,
                $discount->freeShipping,
                $discount->couponCode,
                $discount->couponError,
                $discount->couponRule,
                $discount->couponId,
                $discount->freeShippingLines,
                $discount->shippingPercents,
                $discount->shippingFixed,
                $discount->gifts,
            );
            $goods = $subtotal;
            $afterDiscount = $goods->subtract($discountTotal);
            $shippingClass = (string)($shippingMethod['tax_class'] ?? TaxClass::STANDARD);
            $shippingCost = $toNet($shippingCost, $shippingClass);
            $paymentFee = $toNet($paymentFee, TaxClass::STANDARD);
            foreach ($shippingMethods as &$method) {
                $method['cost'] = $toNet(new Amount($method['cost']), (string)($method['tax_class'] ?? TaxClass::STANDARD))->toDecimalString(2);
            }
            unset($method);
            foreach ($paymentMethods as &$method) {
                $method['fee'] = $toNet(new Amount($method['fee']), TaxClass::STANDARD)->toDecimalString(2);
            }
            unset($method);
            $shippingMethod = $shippingMethod !== null ? $this->choose($shippingMethods, (int)$shippingMethod['uid']) : null;
            $paymentMethod = $paymentMethod !== null ? $this->choose($paymentMethods, (int)$paymentMethod['uid']) : null;
            $pricesIncludeTax = false;
        }

        $perRate = [];
        $taxTotal = Amount::zero();
        $this->tax->reset();
        $lineTaxes = [];
        $add = function (Amount $amount, string $taxClass) use (&$perRate, &$taxTotal, $taxCountry, $taxRegion, $settings, $reverseCharge, $pricesIncludeTax): array {
            $rate = $reverseCharge ? '0' : $this->normalizeRate($this->taxRates->rate($taxClass, $taxCountry, $settings->storagePids, $taxRegion));
            $split = $this->tax->share($amount, $rate, $pricesIncludeTax);
            if (!$split['tax']->isZero()) {
                $perRate[$rate] = ($perRate[$rate] ?? Amount::zero())->add($split['tax']);
            }
            $taxTotal = $taxTotal->add($split['tax']);
            return ['rate' => $rate, 'tax' => $split['tax']->toDecimalString(2)];
        };
        foreach ($cart->lines as $line) {
            $lineTaxes[$line->uid] = $add((new Amount($line->rowTotal))->subtract($discount->lineDiscounts[$line->uid] ?? Amount::zero()), $line->taxClass);
        }
        $shippingTax = $add($shippingCost, (string)($shippingMethod['tax_class'] ?? TaxClass::STANDARD));
        $paymentTax = $add($paymentFee, TaxClass::STANDARD);

        $sum = $afterDiscount->add($shippingCost)->add($paymentFee);
        [$net, $grand] = $pricesIncludeTax ? [$sum->subtract($taxTotal), $sum] : [$sum, $sum->add($taxTotal)];
        uksort($perRate, static fn($a, $b) => bccomp((string)$a, (string)$b, 4));

        $summary = new CheckoutSummary(
            $cart,
            $needsShipping,
            $needsShippingAddress,
            $taxCountry,
            $shippingMethods,
            $shippingMethod,
            $paymentMethods,
            $paymentMethod,
            $goods->toDecimalString(2),
            $shippingCost->toDecimalString(2),
            $shippingTax['rate'],
            $shippingTax['tax'],
            $paymentFee->toDecimalString(2),
            $paymentTax['rate'],
            $paymentTax['tax'],
            $lineTaxes,
            array_map(static fn($rate, Amount $tax) => ['rate' => (string)$rate, 'amount' => $tax->toDecimalString(2)], array_keys($perRate), $perRate),
            $taxTotal->toDecimalString(2),
            $net->toDecimalString(2),
            $grand->toDecimalString(2),
            $pricesIncludeTax,
            $settings->currency,
            $settings->minimumOrderTotal,
            $settings->minimumOrderTotal !== '' && $goods->isLessThan(new Amount($settings->minimumOrderTotal)),
            $discount,
            $weight,
            $shipment,
            $reverseCharge,
            $vatIdStatus,
        );
        $this->eventDispatcher->dispatch(new Event\AfterCheckoutCalculatedEvent($summary, $data, $settings, $feUser));
        return $summary;
    }

    /**
     * Whether the order is an intra-community B2B supply: reverse charge on, shop in the EU, VAT number of another
     * member state, delivery (or, without delivery, the billing address) in the EU outside the shop country.
     *
     * @return array{0: bool, 1: string} applies, status of the VAT number ('' = not checked)
     */
    private function reverseCharge(CheckoutData $data, CheckoutSettings $settings, string $taxCountry): array
    {
        $vatId = \WapplerSystems\Commerce\Tax\VatIdValidator::normalize($data->buyerVatId);
        $origin = $settings->originCountry;
        if (!$settings->reverseCharge || $vatId === '' || !\WapplerSystems\Commerce\Tax\VatIdValidator::isEu($origin)
            || !\WapplerSystems\Commerce\Tax\VatIdValidator::isEu($taxCountry) || strtoupper($taxCountry) === $origin) {
            return [false, ''];
        }
        $prefix = substr($vatId, 0, 2);
        $vatCountry = $prefix === 'EL' ? 'GR' : $prefix;
        if ($vatCountry === $origin) {
            return [false, ''];
        }
        $status = $this->vatIds->validate($vatId, $vatCountry, $settings->viesCheck);
        return [$status === \WapplerSystems\Commerce\Tax\VatIdValidator::VALID, $status];
    }

    /**
     * The applied rules with their amounts scaled from the gross to the net discount total (rounded per rule, the last
     * takes the remainder so they add up).
     *
     * @param list<array{rule: int, title: string, code: string, amount: string}> $discounts
     * @return list<array{rule: int, title: string, code: string, amount: string}>
     */
    private function scaleDiscounts(array $discounts, Amount $gross, Amount $net): array
    {
        if ($discounts === [] || $gross->isZero()) {
            return $discounts;
        }
        $left = $net;
        foreach ($discounts as $i => &$entry) {
            $amount = $i === array_key_last($discounts)
                ? $left
                : new Amount(bcdiv(bcmul((string)$entry['amount'], $net->toDecimalString(2), 8), $gross->toDecimalString(2), 2));
            $left = $left->subtract($amount);
            $entry['amount'] = $amount->toDecimalString(2);
        }
        unset($entry);
        return $discounts;
    }

    /** @param list<array<string, mixed>> $methods */
    private function choose(array $methods, int $wanted): ?array
    {
        foreach ($methods as $method) {
            if ((int)$method['uid'] === $wanted) {
                return $method;
            }
        }
        return $methods[0] ?? null;
    }

    /** "8.1000" → "8.1", "0.0000" → "0" (array key and display) */
    private function normalizeRate(string $rate): string
    {
        $rate = rtrim(rtrim(bcadd($rate, '0', 4), '0'), '.');
        return $rate === '' || $rate === '-0' ? '0' : $rate;
    }
}
