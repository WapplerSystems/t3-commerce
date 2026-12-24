<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Checkout;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Form\Domain\Model\FormDefinition;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;
use WapplerSystems\Commerce\Pricing\PriceContext;

/**
 * The checks of a checkout submission that a single form field cannot do: the cart (empty, changed since the page was
 * shown, below the minimum), the chosen shipping and payment method (still available, still the one the summary
 * uses), the coupon and the countries. Used by the form validator (errors at the fields) and again by the finisher
 * right before the order is placed.
 */
final readonly class CheckoutSubmission
{
    public function __construct(
        private CheckoutCalculator $calculator,
        private Context $context,
        private \WapplerSystems\Commerce\Cart\CartSession $session,
        private \WapplerSystems\Commerce\Cart\CartRepository $carts,
        private LockedCheckoutValues $locked,
    ) {}

    /**
     * Cart version and total the customer saw on the checkout page (stored when the page is shown): an order is only
     * placed for exactly that cart. Kept on the server – a hidden form field would come back with the old value after
     * an error and block the order for good.
     */
    public function rememberShown(CheckoutSummary $summary): void
    {
        $cart = $this->session->getCart();
        if ($cart === null) {
            return;
        }
        $state = $this->carts->getCheckout((int)$cart['uid']);
        $shown = ['version' => $summary->cart->version, 'total' => $summary->grandTotal];
        if (($state['shown'] ?? null) !== $shown) {
            $this->carts->setCheckout((int)$cart['uid'], ['shown' => $shown] + $state);
        }
    }

    /**
     * @param array<string, mixed> $values submitted form values by identifier
     * @return array{data: CheckoutData, summary: CheckoutSummary, settings: CheckoutSettings, errors: array<string, array{key: string, arguments: list<string|int>}>}
     *         errors: identifier ("" = the form) => label key
     */
    public function evaluate(array $values, ServerRequestInterface $request, ?FormDefinition $form = null): array
    {
        /** @var Site $site */
        $site = $request->getAttribute('site');
        $settings = CheckoutSettings::fromSite($site);
        // values a listener locked (B2B account address): what was submitted for them does not count
        $values = $this->locked->apply($values, $request);
        $data = CheckoutFormValues::toData($values, $form);
        $summary = $this->calculator->calculate($data, $settings, PriceContext::fromContext($this->context), $request->getAttribute('language'), false, self::feUser($request));

        $errors = [];
        if ($summary->cart->lines === []) {
            $errors[''] = ['key' => 'checkout.error.cart.empty', 'arguments' => []];
        } elseif (($shown = $this->shown()) === null || $summary->cart->version !== $shown['version'] || $summary->grandTotal !== $shown['total']) {
            $errors[''] = ['key' => 'checkout.error.cart.changed', 'arguments' => []];
        } elseif ($summary->belowMinimum) {
            $errors[''] = ['key' => 'checkout.error.cart.minimum', 'arguments' => []];
        }
        if ($summary->needsShipping && $summary->shippingMethod === null) {
            $errors['shipping_method'] = ['key' => 'checkout.error.method.unavailable', 'arguments' => []];
        } elseif ($summary->needsShipping && (int)$summary->shippingMethod['uid'] !== $data->shippingMethod) {
            $errors['shipping_method'] = ['key' => 'checkout.error.method.changed', 'arguments' => []];
        }
        if ($summary->paymentMethod === null) {
            $errors['payment_method'] = ['key' => 'checkout.error.method.unavailable', 'arguments' => []];
        } elseif ((int)$summary->paymentMethod['uid'] !== $data->paymentMethod) {
            $errors['payment_method'] = ['key' => 'checkout.error.method.changed', 'arguments' => []];
        }
        if ($data->coupon !== '' && $summary->discount->couponError !== '') {
            $errors['coupon'] = ['key' => 'checkout.coupon.error.' . $summary->discount->couponError, 'arguments' => [$data->coupon]];
        }
        // SEPA direct debit of the shop: the mandate needs holder, a valid IBAN of the SEPA area and the consent
        if ($summary->paymentMethod !== null && ($summary->paymentMethod['provider'] ?? '') === \WapplerSystems\Commerce\Payment\Provider\SepaDebitProvider::IDENTIFIER) {
            if ($data->sepaAccountHolder === '') {
                $errors['sepa_account_holder'] = ['key' => 'checkout.sepa.error.holder', 'arguments' => []];
            }
            if (!\WapplerSystems\Commerce\Payment\Sepa\SepaMandate::isValidIban($data->sepaIban)) {
                $errors['sepa_iban'] = ['key' => 'checkout.sepa.error.iban', 'arguments' => []];
            }
            if (!$data->sepaMandate) {
                $errors['sepa_mandate'] = ['key' => 'checkout.sepa.error.mandate', 'arguments' => []];
            }
        }
        foreach (['billing' => $data->billing, 'shipping' => $summary->needsShippingAddress && !$data->shippingSame ? $data->shipping : []] as $prefix => $address) {
            $country = (string)($address['country'] ?? '');
            if ($country !== '' && !in_array($country, $settings->countries, true)) {
                $errors[$prefix . '_country'] = ['key' => 'checkout.error.country', 'arguments' => []];
            }
        }
        return ['data' => $data, 'summary' => $summary, 'settings' => $settings, 'errors' => $errors];
    }

    /** @return array{version: string, total: string}|null */
    private function shown(): ?array
    {
        $cart = $this->session->getCart();
        $shown = $cart !== null ? ($this->carts->getCheckout((int)$cart['uid'])['shown'] ?? null) : null;
        return is_array($shown) ? ['version' => (string)($shown['version'] ?? ''), 'total' => (string)($shown['total'] ?? '')] : null;
    }

    public static function feUser(ServerRequestInterface $request): int
    {
        $user = $request->getAttribute('frontend.user');
        return $user instanceof FrontendUserAuthentication && is_array($user->user) ? (int)($user->user['uid'] ?? 0) : 0;
    }
}
