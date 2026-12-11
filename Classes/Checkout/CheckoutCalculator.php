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
    ) {}

    public function calculate(CheckoutData $data, CheckoutSettings $settings, PriceContext $priceContext, SiteLanguage $language, bool $takeNotices = true, int $feUser = 0): CheckoutSummary
    {
        $cart = $this->cart->build($priceContext, $language, $takeNotices);
        $needsShipping = array_filter($cart->lines, static fn($line) => $line->shippable) !== [];
        $fallbackCountry = $settings->countries[0] ?? '';
        $billingCountry = ($data->billing['country'] ?? '') ?: $fallbackCountry;
        $deliveryCountry = (($data->deliveryAddress()['country'] ?? '') ?: $billingCountry);

        $goods = new Amount($cart->subtotal);
        // parcel weight in kg: shippable lines only
        $weight = '0';
        foreach ($cart->lines as $line) {
            if ($line->shippable) {
                $weight = bcadd($weight, bcmul(is_numeric($line->weight) ? $line->weight : '0', (string)$line->quantity, 4), 4);
            }
        }
        $discount = $this->cartRules->apply($cart->lines, $goods, $data->coupon, $settings->storagePids, $priceContext->customerGroups, $feUser, $data->email, $priceContext->site);
        $afterDiscount = $goods->subtract($discount->total);

        $shippingMethods = [];
        $shippingMethod = null;
        if ($needsShipping) {
            foreach ($this->shippingMethods->findAvailableForWeight($settings->storagePids, $deliveryCountry, $weight) as $method) {
                $method['cost'] = $discount->freeShipping ? '0.00' : ShippingMethodRepository::cost($method, $goods, $weight)->toDecimalString(2);
                $shippingMethods[] = $method;
            }
            $shippingMethods = $this->eventDispatcher->dispatch(
                new Event\ModifyShippingMethodsEvent($shippingMethods, $cart, $data, $settings, $deliveryCountry, $weight)
            )->getMethods();
            $shippingMethod = $this->choose($shippingMethods, $data->shippingMethod);
        }
        $pickup = $shippingMethod !== null && (bool)$shippingMethod['pickup'];
        $needsShippingAddress = $needsShipping && !$pickup;
        $taxCountry = $needsShippingAddress ? $deliveryCountry : $billingCountry;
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

        $perRate = [];
        $taxTotal = Amount::zero();
        $this->tax->reset();
        $lineTaxes = [];
        $add = function (Amount $amount, string $taxClass) use (&$perRate, &$taxTotal, $taxCountry, $settings): array {
            $rate = $this->normalizeRate($this->taxRates->rate($taxClass, $taxCountry, $settings->storagePids));
            $split = $this->tax->share($amount, $rate, $settings->pricesIncludeTax);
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
        [$net, $grand] = $settings->pricesIncludeTax ? [$sum->subtract($taxTotal), $sum] : [$sum, $sum->add($taxTotal)];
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
            $settings->pricesIncludeTax,
            $settings->currency,
            $settings->minimumOrderTotal,
            $settings->minimumOrderTotal !== '' && $goods->isLessThan(new Amount($settings->minimumOrderTotal)),
            $discount,
            $weight,
        );
        $this->eventDispatcher->dispatch(new Event\AfterCheckoutCalculatedEvent($summary, $data, $settings, $feUser));
        return $summary;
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
