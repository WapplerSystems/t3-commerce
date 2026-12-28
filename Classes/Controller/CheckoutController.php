<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Controller;

use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Country\CountryProvider;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;
use WapplerSystems\Commerce\Cart\CartRepository;
use WapplerSystems\Commerce\Cart\CartSession;
use WapplerSystems\Commerce\Checkout\CheckoutCalculator;
use WapplerSystems\Commerce\Checkout\CheckoutData;
use WapplerSystems\Commerce\Checkout\CheckoutFormValues;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Order\OrderRepository;
use WapplerSystems\Commerce\Pricing\PriceContext;

/**
 * One checkout page (not cached): the checkout form (EXT:form – fields, validation and the order via the
 * CommercePlaceOrder finisher) and the order summary. "update" stores the entries and recalculates (methods depend on
 * country and total) with a redirect; entries survive on the cart.
 *
 * The customer must have seen what he pays: the cart version and grand total of the displayed page are kept on the
 * cart, and placing fails if either changed in the meantime (price, stock, another tab).
 */
final class CheckoutController extends ActionController
{
    public function __construct(
        private readonly CartSession $session,
        private readonly CartRepository $carts,
        private readonly CheckoutCalculator $calculator,
        private readonly OrderRepository $orderRepository,
        private readonly Context $context,
        private readonly CountryProvider $countryProvider,
        private readonly LanguageServiceFactory $languageServiceFactory,
        private readonly \WapplerSystems\Commerce\Payment\PaymentService $payments,
        private readonly \WapplerSystems\Commerce\Checkout\CheckoutSubmission $submission,
        private readonly \WapplerSystems\Commerce\Customer\AddressBook $addressBook,
        private readonly \WapplerSystems\Commerce\Checkout\LockedCheckoutValues $lockedValues,
        private readonly \WapplerSystems\Commerce\Cart\CartReminder $reminder,
        private readonly \WapplerSystems\Commerce\Cart\CartService $cartService,
        private readonly \WapplerSystems\Commerce\Analytics\MatomoTracking $matomo,
    ) {}

    public function showAction(): ResponseInterface
    {
        $settings = $this->checkoutSettings();
        $cart = $this->session->getCart();
        $state = $cart !== null ? $this->carts->getCheckout((int)$cart['uid']) : [];
        $submitted = $this->submittedValues();
        if ($submitted !== null && $cart !== null && $this->applyItemChanges($submitted, $state)) {
            // items changed in the checkout (editItems): no order with the old items – shown again with the entries kept
            return $this->backToCheckout();
        }
        if ($submitted !== null && $cart !== null) {
            // two pages: the review page submits only its own fields (terms) – the entries of the first page stay
            $submitted += $this->storedValues($state, (int)$cart['uid']);
            // a submitted form (with errors): totals and methods follow what the form shows
            $state = ['data' => CheckoutFormValues::toData($submitted)->toArray(), 'extra' => self::extra($submitted)] + $state;
            $this->carts->setCheckout((int)$cart['uid'], $state);
            $this->rememberConsent((int)$cart['uid'], $submitted);
        }
        $data = isset($state['data']) ? CheckoutData::fromArray($state['data']) : $this->prefill($settings);
        $data = $this->lockedValues->applyToData($data, $this->request);
        if (!isset($state['data']) && ($state['coupon'] ?? '') !== '') {
            // redeemed on the cart page
            $data = CheckoutData::fromArray(['coupon' => (string)$state['coupon']] + $data->toArray());
        }
        $summary = $this->calculator->calculate($data, $settings, PriceContext::fromContext($this->context), $this->language(), true, $this->feUser());
        $this->view->assignMultiple([
            'summary' => $summary,
            'settings' => $this->settings,
            'checkout' => $settings,
            'currency' => $settings->currency,
            'checkoutForm' => $summary->cart->lines !== [] && !$summary->cart->hasLinesOnRequest() ? $this->checkoutForm($data, (array)($state['extra'] ?? []), $summary, $settings) : null,
            'onRequest' => $summary->cart->hasLinesOnRequest(),
            'quotePid' => \WapplerSystems\Commerce\Quote\QuoteSettings::fromSite($this->site())->pid,
        ]);
        // rendering runs the form: validation, and on success the order (the finisher redirects)
        $html = $this->view->render();
        // what the customer sees now is what an order must match
        $this->submission->rememberShown($summary);
        return $this->htmlResponse($html);
    }

    /**
     * "Recalculate" (country, methods, coupon): stores the entered values on the cart, the checkout is shown again
     * with new methods and totals. The values come from the checkout form (EXT:form), unvalidated – they are only
     * defaults for the next display; placing the order validates everything.
     */
    public function updateAction(): ResponseInterface
    {
        $submitted = $this->submittedValues();
        if ($this->isPost() && $submitted !== null && ($cart = $this->session->getCart()) !== null) {
            $state = $this->carts->getCheckout((int)$cart['uid']);
            if ($this->applyItemChanges($submitted, $state)) {
                return $this->backToCheckout();
            }
            $this->carts->setCheckout((int)$cart['uid'], ['data' => CheckoutFormValues::toData($this->fromAddressBook($submitted))->toArray(), 'extra' => self::extra($submitted)] + $state);
            $this->rememberConsent((int)$cart['uid'], $submitted);
        }
        return $this->backToCheckout();
    }

    /**
     * The checkout form (EXT:form, Resources/Private/Forms/Checkout.form.yaml or commerce.forms.checkout) for
     * formvh:render with the CheckoutFormFactory.
     *
     * @param array<string, string> $extra entered values of the integrator's own fields
     * @return array{persistenceIdentifier: string, factory: class-string, override: array<string, mixed>}
     */
    private function checkoutForm(CheckoutData $data, array $extra, \WapplerSystems\Commerce\Checkout\CheckoutSummary $summary, CheckoutSettings $settings): array
    {
        $siteSettings = \WapplerSystems\Commerce\Store\StoreSettings::of($this->site());
        $list = static fn(string $key): array => array_values(array_filter(array_map('trim', explode(',', (string)$siteSettings->get($key, '')))));
        $values = $extra + CheckoutFormValues::fromData($data);
        $cart = $this->session->getCart();
        $values['cart_reminder'] = $cart !== null && $this->reminder->hasConsent((int)$cart['uid']) ? 1 : 0;
        // the methods the summary uses are the selected ones (the chosen one may be gone)
        $values['shipping_method'] = $summary->shippingMethod !== null ? (string)$summary->shippingMethod['uid'] : '';
        $values['payment_method'] = $summary->paymentMethod !== null ? (string)$summary->paymentMethod['uid'] : '';
        $methods = static function (array $methods, string $priceField): array {
            $result = [];
            foreach ($methods as $method) {
                $result[(int)$method['uid']] = ['title' => (string)$method['title'], 'description' => (string)($method['description'] ?? ''), 'price' => (string)($method[$priceField] ?? '0')];
            }
            return $result;
        };
        $label = static fn(string $key, array $arguments = []): string => \TYPO3\CMS\Extbase\Utility\LocalizationUtility::translate($key, 'WsCommerce', $arguments) ?? $key;
        return [
            'persistenceIdentifier' => (string)$siteSettings->get('commerce.forms.checkout', 'EXT:ws_commerce/Resources/Private/Forms/Checkout.form.yaml'),
            'factory' => \WapplerSystems\Commerce\Form\Factory\CheckoutFormFactory::class,
            'override' => [
                'renderingOptions' => ['controllerAction' => 'show'],
                \WapplerSystems\Commerce\Form\Factory\AbstractCommerceFormFactory::CONTEXT => [
                    'values' => $values,
                    'countries' => $this->countries($settings),
                    'shippingMethods' => $methods($summary->shippingMethods, 'cost'),
                    'paymentMethods' => $methods($summary->paymentMethods, 'fee'),
                    'currency' => $settings->currency,
                    'freeLabel' => $label('checkout.free'),
                    'couponMessage' => $data->coupon === '' ? '' : ($summary->discount->couponError !== ''
                        ? $label('checkout.coupon.error.' . $summary->discount->couponError, [$data->coupon])
                        : $label('checkout.coupon.applied', [$data->coupon])),
                    'needsShipping' => $summary->needsShipping,
                    'loggedIn' => $this->feUser() > 0,
                    'cartReminder' => \WapplerSystems\Commerce\Cart\CartReminder::isEnabled($this->site()),
                    'addressBook' => array_column(array_map(
                        static fn(array $row) => ['uid' => (string)$row['uid'], 'label' => \WapplerSystems\Commerce\Customer\AddressBook::label($row)],
                        $this->addressBook->findForUser($this->feUser())
                    ), 'label', 'uid'),
                    'belowMinimum' => $summary->belowMinimum,
                    'singlePage' => (bool)$siteSettings->get('commerce.checkout.singlePage', false),
                    // the items with quantity fields in the form (the order form replaces the cart page)
                    'editItems' => (bool)$siteSettings->get('commerce.checkout.editItems', false),
                    'items' => array_values(array_filter($summary->cart->lines, static fn($line) => !$line->gift && $line->bundleItem === 0)),
                    'itemsSubtotal' => $summary->cart->subtotal,
                    // fields a listener locked (CollectLockedCheckoutValuesEvent): shown read-only
                    'lockedFields' => $this->lockedValues->forRequest($this->request),
                    // review page (CommerceReview): what the order will contain
                    'review' => [
                        'values' => $values,
                        'summary' => $summary,
                        'currency' => $settings->currency,
                        'countries' => $this->countries($settings),
                        'shippingSame' => $data->shippingSame || !$summary->needsShippingAddress,
                        // nothing is shipped (downloads, licences, services): no delivery address block
                        'needsShippingAddress' => $summary->needsShippingAddress,
                        'shippingMethod' => $summary->needsShipping && $summary->shippingMethod !== null ? (string)$summary->shippingMethod['title'] : '',
                        'paymentMethod' => $summary->paymentMethod !== null ? (string)$summary->paymentMethod['title'] : '',
                        'sepa' => $summary->paymentMethod !== null && ($summary->paymentMethod['provider'] ?? '') === \WapplerSystems\Commerce\Payment\Provider\SepaDebitProvider::IDENTIFIER && $data->sepaIban !== ''
                            ? ['holder' => $data->sepaAccountHolder, 'iban' => \WapplerSystems\Commerce\Payment\Sepa\SepaMandate::maskIban($data->sepaIban)]
                            : null,
                    ],
                    'needsShippingAddress' => $summary->needsShippingAddress,
                    'sepaMandateLabel' => $summary->paymentMethod !== null && ($summary->paymentMethod['provider'] ?? '') === \WapplerSystems\Commerce\Payment\Provider\SepaDebitProvider::IDENTIFIER
                        ? $label('checkout.sepa.mandate', [
                            htmlspecialchars(($sepa = \WapplerSystems\Commerce\Payment\Sepa\SepaSettings::fromSite($this->site()))->creditorName),
                            htmlspecialchars($sepa->creditorId),
                        ])
                        : '',
                    'termsLabel' => $settings->termsPid > 0
                        ? $label('checkout.termsWithLink', [htmlspecialchars($this->uriBuilder->reset()->setTargetPageUid($settings->termsPid)->build())])
                        : '',
                    'requiredFields' => $list('commerce.checkout.requiredFields'),
                    'optionalFields' => $list('commerce.checkout.optionalFields'),
                    'hiddenFields' => $list('commerce.checkout.hiddenFields'),
                    'recalculateName' => 'tx_wscommerce_checkout[action]',
                    'redirect' => $this->uriBuilder->reset()->setCreateAbsoluteUri(true)->setTargetPageUid((int)$this->getCurrentPageUid())->build(),
                    'flashQueue' => $this->getFlashMessageQueue()->getIdentifier(),
                ],
            ],
        ];
    }

    /**
     * The entries kept on the cart as form values (checkout data, own fields, cart reminder consent).
     *
     * @param array<string, mixed> $state checkout state of the cart
     * @return array<string, mixed>
     */
    private function storedValues(array $state, int $cart): array
    {
        if (!isset($state['data'])) {
            return [];
        }
        $values = (array)($state['extra'] ?? []) + CheckoutFormValues::fromData(CheckoutData::fromArray($state['data']));
        $values['cart_reminder'] = $this->reminder->hasConsent($cart) ? 1 : 0;
        return $values;
    }

    /** The cart reminder checkbox: consent with the entered address, or withdrawn (only if reminders are on). */
    private function rememberConsent(int $cart, array $submitted): void
    {
        if (\WapplerSystems\Commerce\Cart\CartReminder::isEnabled($this->site())) {
            $this->reminder->consent($cart, (string)($submitted['email'] ?? ''), (bool)($submitted['cart_reminder'] ?? false), $this->language()->getLanguageId());
        }
    }

    /**
     * An address picked from the address book (billing_book / shipping_book) replaces the entered address fields; the
     * select itself only acts once (it is not stored).
     *
     * @param array<string, mixed> $submitted
     * @return array<string, mixed>
     */
    private function fromAddressBook(array $submitted): array
    {
        foreach (['billing', 'shipping'] as $prefix) {
            $row = $this->addressBook->find($this->feUser(), (int)($submitted[$prefix . '_book'] ?? 0));
            if ($row === null) {
                continue;
            }
            foreach (\WapplerSystems\Commerce\Customer\AddressBook::fields($row) as $field => $value) {
                $submitted[$prefix . '_' . $field] = $value;
            }
            if ($prefix === 'shipping') {
                $submitted['shipping_same'] = '';
            }
        }
        return $submitted;
    }

    /** @return array<string, mixed>|null submitted values of the checkout form by identifier (null: nothing submitted) */
    private function submittedValues(): ?array
    {
        $arguments = $this->request->getArguments()['commerceCheckout'] ?? null;
        if (!is_array($arguments) || !$this->isPost()) {
            return null;
        }
        return array_filter($arguments, static fn($value, $key) => !str_starts_with((string)$key, '__'), ARRAY_FILTER_USE_BOTH);
    }

    /** @return array<string, string> entered values of fields the shop does not know (integrator fields) */
    private static function extra(array $submitted): array
    {
        $extra = [];
        foreach ($submitted as $identifier => $value) {
            if (is_scalar($value) && !CheckoutFormValues::isKnown((string)$identifier)) {
                $extra[(string)$identifier] = mb_substr((string)$value, 0, 5000);
            }
        }
        return array_slice($extra, 0, 50, true);
    }

    private function getCurrentPageUid(): int
    {
        return (int)($this->request->getAttribute('routing')?->getPageId() ?? 0);
    }

    public function confirmationAction(string $order = ''): ResponseInterface
    {
        $row = $this->orderRepository->findByToken($order);
        $items = $row !== null ? $this->orderRepository->findItems((int)$row['uid']) : [];
        if ($row !== null) {
            $this->matomo->order($this->site(), $row, $items);
        }
        $this->view->assignMultiple([
            'order' => $row,
            'items' => $items,
            'taxLines' => $row !== null ? (json_decode((string)$row['tax_breakdown'], true) ?: []) : [],
            'checkout' => $this->checkoutSettings(),
            'countries' => $this->countries($this->checkoutSettings()),
            'invoiceUrl' => $row !== null && \WapplerSystems\Commerce\Invoice\InvoiceSettings::isEnabledFor($this->site()) ? \WapplerSystems\Commerce\Invoice\InvoiceMiddleware::url($this->site(), $order) : '',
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
        // address book: the default addresses (if their country is offered here)
        $billing = $this->addressBook->findDefault($this->feUser(), 'billing');
        if ($billing !== null && in_array((string)$billing['country'], $settings->countries, true)) {
            $shipping = $this->addressBook->findDefault($this->feUser(), 'shipping');
            $differs = $shipping !== null && (int)$shipping['uid'] !== (int)$billing['uid'] && in_array((string)$shipping['country'], $settings->countries, true);
            $user = $this->request->getAttribute('frontend.user');
            $userRow = $user instanceof FrontendUserAuthentication && is_array($user->user) ? $user->user : [];
            $last = $this->orderRepository->findLatestForCustomer($this->feUser(), $this->site()->getIdentifier());
            return CheckoutData::fromArray([
                'email' => $last['email'] ?? ($userRow['email'] ?? ''),
                'phone' => $last['phone'] ?? ($userRow['telephone'] ?? ''),
                'shipping_same' => $differs ? 0 : 1,
                'billing' => \WapplerSystems\Commerce\Customer\AddressBook::fields($billing),
                'shipping' => $differs ? \WapplerSystems\Commerce\Customer\AddressBook::fields($shipping) : ['country' => $settings->countries[0] ?? ''],
            ]);
        }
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

    /**
     * The item block of the order form (commerce.checkout.editItems): changed quantities, "remove", "discard order".
     * The entries are kept for the next display, except after "discard order".
     *
     * @param array<string, mixed> $submitted
     * @param array<string, mixed> $state checkout state of the cart
     * @return bool true = the items changed (the form is shown again, nothing is ordered)
     */
    private function applyItemChanges(array $submitted, array $state): bool
    {
        $cart = $this->session->getCart();
        if ($cart === null || !(bool)\WapplerSystems\Commerce\Store\StoreSettings::of($this->site())->get('commerce.checkout.editItems', false)) {
            return false;
        }
        $cartUid = (int)$cart['uid'];
        if ((string)($submitted['cart_discard'] ?? '') !== '') {
            foreach ($this->carts->findItems($cartUid) as $item) {
                $this->carts->removeItem($cartUid, (int)$item['uid']);
            }
            $this->carts->setCheckout($cartUid, []);
            $this->carts->touch($cartUid);
            $this->session->changed();
            return true;
        }
        $changes = [];
        $remove = (int)($submitted['cart_remove'] ?? 0);
        if ($remove > 0) {
            $changes[$remove] = 0;
        }
        foreach ((array)($submitted['cart_quantities'] ?? []) as $item => $quantity) {
            $current = $this->carts->findItem($cartUid, (int)$item);
            if ($current !== null && is_numeric($quantity) && (int)$quantity !== (int)$current['quantity'] && !isset($changes[(int)$item])) {
                $changes[(int)$item] = (int)$quantity;
            }
        }
        if ($changes === []) {
            return false;
        }
        $this->cartService->update($changes);
        // the entries of the form stay
        $this->carts->setCheckout($cartUid, ['data' => CheckoutFormValues::toData($submitted)->toArray(), 'extra' => self::extra($submitted)] + $state);
        return true;
    }

    private function backToCheckout(): ResponseInterface
    {
        return $this->redirectToUri($this->uriBuilder->reset()->setCreateAbsoluteUri(true)->build(), null, 303);
    }
}
