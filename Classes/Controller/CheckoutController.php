<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Controller;

use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Country\CountryProvider;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Utility\ArrayUtility;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;
use WapplerSystems\Commerce\Cart\CartRepository;
use WapplerSystems\Commerce\Cart\CartSession;
use WapplerSystems\Commerce\Cart\Exception\CartException;
use WapplerSystems\Commerce\Checkout\CheckoutCalculator;
use WapplerSystems\Commerce\Checkout\CheckoutData;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Order\OrderRepository;
use WapplerSystems\Commerce\Order\OrderService;
use WapplerSystems\Commerce\Pricing\PriceContext;

/**
 * One checkout page (not cached): contact, addresses, shipping and payment method, comment, terms, totals.
 * "update" stores the entries and recalculates (methods depend on country and total), "place" checks everything
 * again and creates the order. Both answer with a redirect (post/redirect/get); entries and errors survive on the cart.
 *
 * The customer must have seen what he pays: the form carries the cart version and the grand total it was rendered
 * with, and placing fails if either changed in the meantime (price, stock, another tab).
 */
final class CheckoutController extends ActionController
{
    public function __construct(
        private readonly CartSession $session,
        private readonly CartRepository $carts,
        private readonly CheckoutCalculator $calculator,
        private readonly OrderService $orders,
        private readonly OrderRepository $orderRepository,
        private readonly Context $context,
        private readonly CountryProvider $countryProvider,
        private readonly LanguageServiceFactory $languageServiceFactory,
        private readonly \WapplerSystems\Commerce\Payment\PaymentService $payments,
    ) {}

    public function showAction(): ResponseInterface
    {
        $settings = $this->checkoutSettings();
        $cart = $this->session->getCart();
        $state = $cart !== null ? $this->carts->getCheckout((int)$cart['uid']) : [];
        $data = isset($state['data']) ? CheckoutData::fromArray($state['data']) : $this->prefill($settings);
        if (!empty($state['errors']) && $cart !== null) {
            // errors are shown once
            $this->carts->setCheckout((int)$cart['uid'], ['data' => $state['data'] ?? []]);
        }
        $summary = $this->calculator->calculate($data, $settings, PriceContext::fromContext($this->context), $this->language(), true, $this->feUser());
        // "billing.zip" → errors.billing.zip for Fluid
        $errors = [];
        foreach ($state['errors'] ?? [] as $path => $code) {
            $errors = ArrayUtility::setValueByPath($errors, (string)$path, $code, '.');
        }
        $this->view->assignMultiple([
            'data' => $data,
            'errors' => $errors,
            'errorArguments' => $state['arguments'] ?? [],
            'summary' => $summary,
            'settings' => $this->settings,
            'checkout' => $settings,
            'countries' => $this->countries($settings),
            'currency' => $settings->currency,
        ]);
        return $this->htmlResponse();
    }

    /** @param array<string, mixed> $data */
    public function updateAction(array $data = []): ResponseInterface
    {
        if ($this->isPost() && ($cart = $this->session->getCart()) !== null) {
            $this->carts->setCheckout((int)$cart['uid'], ['data' => CheckoutData::fromArray($data)->toArray()]);
        }
        return $this->backToCheckout();
    }

    /** @param array<string, mixed> $data */
    public function placeAction(array $data = [], string $expectedVersion = '', string $expectedTotal = ''): ResponseInterface
    {
        $cart = $this->session->getCart();
        if (!$this->isPost() || $cart === null) {
            return $this->backToCheckout();
        }
        $settings = $this->checkoutSettings();
        $checkout = CheckoutData::fromArray($data);
        $state = ['data' => $checkout->toArray()];
        // notices of repairs stay on the cart for the next display
        $summary = $this->calculator->calculate($checkout, $settings, PriceContext::fromContext($this->context), $this->language(), false, $this->feUser());

        $errors = $checkout->validate($settings->countries, $summary->needsShippingAddress);
        if ($summary->cart->lines === []) {
            $errors['cart'] = 'empty';
        } elseif ($summary->cart->version !== $expectedVersion || $summary->grandTotal !== $expectedTotal) {
            $errors['cart'] = 'changed';
        } elseif ($summary->belowMinimum) {
            $errors['cart'] = 'minimum';
        }
        if ($summary->needsShipping && $summary->shippingMethod === null) {
            $errors['shipping_method'] = 'unavailable';
        } elseif ($summary->needsShipping && (int)$summary->shippingMethod['uid'] !== $checkout->shippingMethod) {
            $errors['shipping_method'] = 'changed';
        }
        if ($checkout->coupon !== '' && $summary->discount->couponError !== '') {
            $errors['coupon'] = $summary->discount->couponError;
        }
        if ($summary->paymentMethod === null) {
            $errors['payment_method'] = 'unavailable';
        } elseif ((int)$summary->paymentMethod['uid'] !== $checkout->paymentMethod) {
            $errors['payment_method'] = 'changed';
        }
        if ($errors !== []) {
            $this->carts->setCheckout((int)$cart['uid'], $state + ['errors' => $errors]);
            return $this->backToCheckout();
        }

        $this->carts->setCheckout((int)$cart['uid'], $state);
        try {
            $result = $this->orders->place($checkout, $summary, $settings, $this->site(), $this->language(), $this->feUser());
        } catch (CartException $e) {
            $this->carts->setCheckout((int)$cart['uid'], $state + ['errors' => ['cart' => $e->reason], 'arguments' => $e->arguments]);
            return $this->backToCheckout();
        }
        $confirmation = $result['payment']->redirectUrl ?? $this->uriBuilder->reset()->setCreateAbsoluteUri(true)
            ->uriFor('confirmation', ['order' => $result['token']]);
        return $this->redirectToUri($confirmation, null, 303);
    }

    public function confirmationAction(string $order = ''): ResponseInterface
    {
        $row = $this->orderRepository->findByToken($order);
        $this->view->assignMultiple([
            'order' => $row,
            'items' => $row !== null ? $this->orderRepository->findItems((int)$row['uid']) : [],
            'taxLines' => $row !== null ? (json_decode((string)$row['tax_breakdown'], true) ?: []) : [],
            'checkout' => $this->checkoutSettings(),
            'countries' => $this->countries($this->checkoutSettings()),
            'invoiceUrl' => $row !== null ? \WapplerSystems\Commerce\Invoice\InvoiceMiddleware::url($this->site(), $order) : '',
            'eInvoice' => \WapplerSystems\Commerce\Invoice\EInvoiceBuilder::isEnabledFor($this->site()),
            'onlinePayment' => $row !== null && $this->payments->isOnline((string)$row['payment_provider']),
            'canRetry' => $row !== null && \WapplerSystems\Commerce\Payment\PaymentService::canRetry($row),
            'retryUrl' => \WapplerSystems\Commerce\Payment\PaymentService::url($this->site(), 'retry', $order),
        ]);
        // the token is in the URL: never send it to other sites as referrer, never cache the page
        return $this->htmlResponse()
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Cache-Control', 'no-store, private');
    }

    /**
     * First visit: a logged-in customer gets the addresses of the last order on this site (address book light),
     * otherwise what fe_users knows; a guest the first allowed country.
     */
    private function prefill(CheckoutSettings $settings): CheckoutData
    {
        $last = $this->orderRepository->findLatestForCustomer($this->feUser(), $this->site()->getIdentifier());
        if ($last !== null) {
            $allowed = static fn(string $country): string => in_array($country, $settings->countries, true) ? $country : ($settings->countries[0] ?? '');
            $address = static fn(string $prefix): array => [
                'company' => $last[$prefix . '_company'],
                'first_name' => $last[$prefix . '_first_name'],
                'last_name' => $last[$prefix . '_last_name'],
                'street' => $last[$prefix . '_street'],
                'zip' => $last[$prefix . '_zip'],
                'city' => $last[$prefix . '_city'],
                'country' => $allowed((string)$last[$prefix . '_country']),
            ];
            // an order without delivery address (pickup, downloads) says nothing about shipping_same
            $hasShipping = (string)$last['shipping_last_name'] !== '';
            return CheckoutData::fromArray([
                'email' => $last['email'],
                'phone' => $last['phone'],
                'shipping_same' => $hasShipping ? (int)$last['shipping_same'] : 1,
                'billing' => $address('billing'),
                'shipping' => $hasShipping && !(int)$last['shipping_same'] ? $address('shipping') : ['country' => $settings->countries[0] ?? ''],
            ]);
        }
        $user = $this->request->getAttribute('frontend.user');
        $row = $user instanceof FrontendUserAuthentication && is_array($user->user) ? $user->user : [];
        $country = strtoupper((string)($row['country'] ?? ''));
        return CheckoutData::fromArray([
            'email' => $row['email'] ?? '',
            'phone' => $row['telephone'] ?? '',
            'shipping_same' => 1,
            'billing' => [
                'company' => $row['company'] ?? '',
                'first_name' => $row['first_name'] ?? '',
                'last_name' => $row['last_name'] ?? '',
                'street' => $row['address'] ?? '',
                'zip' => $row['zip'] ?? '',
                'city' => $row['city'] ?? '',
                // fe_users.country is free text: only a valid allowed ISO code is taken over
                'country' => in_array($country, $settings->countries, true) ? $country : ($settings->countries[0] ?? ''),
            ],
            'shipping' => ['country' => $settings->countries[0] ?? ''],
        ]);
    }

    /** @return array<string, string> ISO code => name in the site language, in the configured order */
    private function countries(CheckoutSettings $settings): array
    {
        $languageService = $this->languageServiceFactory->createFromSiteLanguage($this->language());
        $result = [];
        foreach ($settings->countries as $code) {
            $country = $this->countryProvider->getByAlpha2IsoCode($code);
            $result[$code] = $country !== null ? ($languageService->sL($country->getLocalizedNameLabel()) ?: $country->getName()) : $code;
        }
        return $result;
    }

    private function feUser(): int
    {
        $user = $this->request->getAttribute('frontend.user');
        return $user instanceof FrontendUserAuthentication && is_array($user->user) ? (int)($user->user['uid'] ?? 0) : 0;
    }

    private function checkoutSettings(): CheckoutSettings
    {
        return CheckoutSettings::fromSite($this->site());
    }

    private function site(): Site
    {
        return $this->request->getAttribute('site');
    }

    private function language(): SiteLanguage
    {
        return $this->request->getAttribute('language');
    }

    private function isPost(): bool
    {
        return $this->request->getMethod() === 'POST';
    }

    private function backToCheckout(): ResponseInterface
    {
        return $this->redirectToUri($this->uriBuilder->reset()->setCreateAbsoluteUri(true)->build(), null, 303);
    }
}
