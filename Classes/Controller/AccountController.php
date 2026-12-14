<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Controller;

use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Country\CountryProvider;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;
use WapplerSystems\Commerce\Cart\CartService;
use WapplerSystems\Commerce\Cart\Exception\CartException;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Download\DownloadMiddleware;
use WapplerSystems\Commerce\Download\DownloadService;
use WapplerSystems\Commerce\Order\OrderRepository;

/**
 * Customer account (plugin "Account", not cached): the orders of the logged-in customer on this site, one order
 * with items, addresses, status and its downloads, and "order again". Login itself is felogin's job; without a
 * login the plugin shows a hint only.
 *
 * Downloads are offered as POST buttons to <site base>_commerce/download/account/<purchase uid> – the mail tokens
 * are stored as hashes only and cannot be shown again; the download middleware checks the owner instead.
 */
final class AccountController extends ActionController
{
    private const PER_PAGE = 20;

    public function __construct(
        private readonly OrderRepository $orders,
        private readonly DownloadService $downloads,
        private readonly CartService $cart,
        private readonly Context $context,
        private readonly CountryProvider $countryProvider,
        private readonly LanguageServiceFactory $languageServiceFactory,
        private readonly \WapplerSystems\Commerce\Refund\CreditMemoRepository $memos,
        private readonly \WapplerSystems\Commerce\Returns\ReturnService $returnService,
        private readonly \WapplerSystems\Commerce\Returns\ReturnRepository $returns,
        private readonly \WapplerSystems\Commerce\Customer\AddressBook $addressBook,
        private readonly \WapplerSystems\Commerce\Withdrawal\WithdrawalService $withdrawals,
        private readonly \WapplerSystems\Commerce\Shipping\ShipmentRepository $shipments,
        private readonly \WapplerSystems\Commerce\Wishlist\WishlistRepository $wishlist,
        private readonly \WapplerSystems\Commerce\Catalog\CatalogRepository $catalog,
        private readonly \WapplerSystems\Commerce\Catalog\ProductViewFactory $productViews,
        private readonly \WapplerSystems\Commerce\Customer\CustomerDataService $customerData,
        private readonly \TYPO3\CMS\Core\Crypto\PasswordHashing\PasswordHashFactory $passwordHashFactory,
        private readonly \TYPO3\CMS\Core\Database\ConnectionPool $connectionPool,
    ) {}

    /** "My data" (GDPR): download everything the shop keeps, delete the account. */
    public function privacyAction(): ResponseInterface
    {
        $this->view->assignMultiple([
            'loggedIn' => $this->feUser() > 0,
            'selfDelete' => $this->selfDeleteAllowed(),
        ]);
        return $this->privateResponse();
    }

    /** Art. 15/20 GDPR: all data of the account as a JSON file (POST, so no link can trigger it). */
    public function exportAction(): ResponseInterface
    {
        $feUser = $this->feUser();
        if ($feUser <= 0 || $this->request->getMethod() !== 'POST') {
            return $this->redirect('privacy');
        }
        $json = (string)json_encode($this->customerData->export($feUser), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        // a plugin's body would end up inside the page: the download leaves the page rendering
        throw new \TYPO3\CMS\Core\Http\PropagateResponseException($this->responseFactory->createResponse()
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="customer-data-' . date('Y-m-d') . '.json"')
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withBody($this->streamFactory->createStream($json)), 1765730001);
    }

    /**
     * Art. 17 GDPR: deletes the account after the password is confirmed (CustomerDataService::erase – orders stay for
     * the retention period, without the link to the account). The customer is logged out and sees a confirmation.
     */
    public function deleteAccountAction(string $password = '', bool $confirm = false): ResponseInterface
    {
        $feUser = $this->feUser();
        if ($feUser <= 0 || $this->request->getMethod() !== 'POST' || !$this->selfDeleteAllowed()) {
            return $this->redirect('privacy');
        }
        $hash = (string)$this->connectionPool->getConnectionForTable('fe_users')->select(['password'], 'fe_users', ['uid' => $feUser])->fetchOne();
        $valid = false;
        try {
            $valid = $password !== '' && $hash !== '' && $this->passwordHashFactory->get($hash, 'FE')->checkPassword($password, $hash);
        } catch (\TYPO3\CMS\Core\Crypto\PasswordHashing\InvalidPasswordHashException) {
        }
        if (!$valid || !$confirm) {
            $this->addFlashMessage(\TYPO3\CMS\Extbase\Utility\LocalizationUtility::translate($valid ? 'privacy.delete.confirmMissing' : 'privacy.delete.wrongPassword', 'WsCommerce') ?? '', '', \TYPO3\CMS\Core\Type\ContextualFeedbackSeverity::ERROR);
            return $this->redirect('privacy');
        }
        $this->customerData->erase($feUser);
        $user = $this->request->getAttribute('frontend.user');
        if ($user instanceof FrontendUserAuthentication) {
            $user->logoff();
        }
        $this->view->assignMultiple(['loggedIn' => false, 'deleted' => true, 'selfDelete' => false]);
        return $this->privateResponse();
    }

    private function selfDeleteAllowed(): bool
    {
        return (bool)\WapplerSystems\Commerce\Store\StoreSettings::of($this->site())->get('commerce.account.selfDelete', true);
    }

    public function listAction(int $page = 1): ResponseInterface
    {
        $feUser = $this->feUser();
        $total = $this->orders->countByCustomer($feUser, $this->site()->getIdentifier());
        $pages = max(1, (int)ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        $this->view->assignMultiple([
            'loggedIn' => $feUser > 0,
            'orders' => $this->orders->findByCustomer($feUser, $this->site()->getIdentifier(), self::PER_PAGE, ($page - 1) * self::PER_PAGE),
            'pagination' => ['page' => $page, 'pages' => $pages, 'previous' => $page > 1 ? $page - 1 : 0, 'next' => $page < $pages ? $page + 1 : 0],
            'settings' => $this->settings,
        ]);
        return $this->privateResponse();
    }

    public function showAction(int $order = 0): ResponseInterface
    {
        $feUser = $this->feUser();
        $row = $this->orders->findForCustomer($order, $feUser, $this->site()->getIdentifier());
        $checkout = CheckoutSettings::fromSite($this->site());
        $now = (int)$this->context->getPropertyFromAspect('date', 'timestamp');
        $downloads = [];
        if ($row !== null) {
            foreach ($this->downloads->findForOrder((int)$row['uid']) as $purchase) {
                $downloads[] = $purchase + [
                    'available' => $this->available($purchase, $now),
                    'action' => rtrim((string)$this->site()->getBase(), '/') . '/' . DownloadService::PATH . DownloadMiddleware::ACCOUNT . (int)$purchase['uid'],
                ];
            }
        }
        $items = $row !== null ? $this->orders->findItems((int)$row['uid']) : [];
        $this->view->assignMultiple([
            'loggedIn' => $feUser > 0,
            'order' => $row,
            'items' => $items,
            'taxLines' => $row !== null ? (json_decode((string)$row['tax_breakdown'], true) ?: []) : [],
            'downloads' => $downloads,
            'hasDownloadItems' => array_filter($items, static fn(array $item): bool => (string)$item['downloadable_links'] !== '') !== [],
            'invoiceUrl' => $row !== null && \WapplerSystems\Commerce\Invoice\InvoiceSettings::isEnabledFor($this->site()) ? \WapplerSystems\Commerce\Invoice\InvoiceMiddleware::url($this->site(), \WapplerSystems\Commerce\Invoice\InvoiceMiddleware::ACCOUNT . (int)$row['uid']) : '',
            'eInvoice' => \WapplerSystems\Commerce\Invoice\EInvoiceBuilder::isEnabledFor($this->site()),
            'creditMemos' => $row !== null ? $this->memos->findForOrder((int)$row['uid']) : [],
            'shipments' => $row !== null ? array_map(fn(array $s) => $s + ['trackingUrl' => \WapplerSystems\Commerce\Shipping\ShipmentService::trackingUrl($this->site(), (string)$s['carrier'], (string)$s['tracking_number'])], $this->shipments->findForOrder((int)$row['uid'])) : [],
            'returns' => $row !== null ? $this->returns->findForOrder((int)$row['uid']) : [],
            'withdrawals' => $row !== null ? $this->withdrawals->forOrder((int)$row['uid']) : [],
            'withdrawable' => $row !== null ? $this->withdrawals->withdrawable($row, $this->site()) : null,
            'withdrawalPid' => \WapplerSystems\Commerce\Withdrawal\WithdrawalSettings::fromSite($this->site())->pid,
            'returnable' => $returnable = $row !== null ? $this->returnService->returnable($row, $this->site()) : null,
            'returnForm' => $row !== null && ($returnable['allowed'] ?? false) ? $this->returnForm($row, $returnable) : null,
            // a submitted form (with errors) stays open
            'returnFormOpen' => $this->request->getMethod() === 'POST',
            'canReorder' => $this->reorderable($items) !== [] && (int)($this->settings['cartPid'] ?? 0) > 0,
            'checkout' => $checkout,
            'countries' => $this->countries($checkout),
            'settings' => $this->settings,
        ]);
        return $this->privateResponse();
    }

    /**
     * Puts the items of an old order into the cart again, at today's prices. Items with custom options are left out
     * (the order keeps their text only, not the choice); what is no longer available is reported by the cart.
     */
    public function reorderAction(int $order = 0): ResponseInterface
    {
        $row = $this->request->getMethod() === 'POST'
            ? $this->orders->findForCustomer($order, $this->feUser(), $this->site()->getIdentifier())
            : null;
        $cartPid = (int)($this->settings['cartPid'] ?? 0);
        if ($row === null || $cartPid <= 0) {
            return $this->redirect('list');
        }
        $items = $this->orders->findItems((int)$row['uid']);
        // bundles: their head and parts become one bundle again, with the choice of then (checked like a new choice)
        $bundles = [];
        foreach ($items as $index => $item) {
            $bundle = json_decode((string)($item['bundle'] ?? ''), true);
            if (is_array($bundle) && (int)($bundle['product'] ?? 0) > 0) {
                $bundles[(string)$bundle['key']] ??= $bundle + ['title' => (string)$item['title']];
                unset($items[$index]);
            }
        }
        $items = array_values($items);
        foreach ($bundles as $bundle) {
            $chosen = [];
            $quantities = [];
            foreach ((array)($bundle['choice'] ?? []) as $option => $picks) {
                foreach ((array)$picks as $pick) {
                    $chosen[$option][] = (int)($pick['s'] ?? 0);
                    $quantities[(int)($pick['s'] ?? 0)] = (int)($pick['q'] ?? 1);
                }
            }
            try {
                $this->cart->add((int)$bundle['product'], max(1, (int)$bundle['qty']), 0, [], [], [], $chosen, $quantities);
            } catch (CartException $e) {
                $this->cart->addNotice('error', $e->reason, $e->arguments !== [] ? $e->arguments : [$bundle['title']]);
            }
        }
        $reorderable = $this->reorderable($items);
        foreach ($items as $item) {
            if (!in_array($item, $reorderable, true)) {
                $this->cart->addNotice('warning', 'reorder_options', [(string)$item['title']]);
            }
        }
        foreach ($reorderable as $item) {
            $links = array_values(array_filter(array_map('intval', explode(',', (string)$item['downloadable_links']))));
            try {
                if ((int)$item['parent_product'] > 0) {
                    $this->cart->add((int)$item['parent_product'], (int)$item['quantity'], (int)$item['product']);
                } else {
                    $this->cart->add((int)$item['product'], (int)$item['quantity'], 0, [], [], $links);
                }
            } catch (CartException $e) {
                // shown on the cart page from the cart notices
                $this->cart->addNotice('error', $e->reason, $e->arguments !== [] ? $e->arguments : [(string)$item['title']]);
            }
        }
        return $this->redirectToUri($this->uriBuilder->reset()->setTargetPageUid($cartPid)->setCreateAbsoluteUri(true)->build(), null, 303);
    }

    /**
     * Wishlist (Magento): the remembered products with today's price and availability; products that disappeared or
     * are no longer sold in this store are left out (and removed).
     */
    public function wishlistAction(): ResponseInterface
    {
        $feUser = $this->feUser();
        $site = $this->site()->getIdentifier();
        $cards = [];
        if ($feUser > 0) {
            $uids = $this->wishlist->productsOf($feUser, $site);
            $rows = $uids !== [] ? $this->catalog->findByUids($uids) : [];
            $byUid = array_column($rows, null, 'uid');
            foreach ($uids as $uid) {
                if (!isset($byUid[$uid])) {
                    $this->wishlist->remove($feUser, $site, $uid);
                }
            }
            $ordered = array_values(array_filter(array_map(static fn(int $uid) => $byUid[$uid] ?? null, $uids)));
            $cards = $ordered !== [] ? $this->productViews->cards($ordered, \WapplerSystems\Commerce\Pricing\PriceContext::fromContext($this->context)) : [];
        }
        $this->view->assignMultiple([
            'loggedIn' => $feUser > 0,
            'cards' => $cards,
            'currency' => (string)\WapplerSystems\Commerce\Store\StoreSettings::of($this->site())->get('commerce.currency', 'EUR'),
            'settings' => $this->settings,
        ]);
        return $this->privateResponse();
    }

    /** "Remember" on a product page (POST to the account page). Guests are asked to log in first. */
    public function wishlistAddAction(int $product = 0): ResponseInterface
    {
        $feUser = $this->feUser();
        if ($feUser <= 0) {
            $this->addFlashMessage(\TYPO3\CMS\Extbase\Utility\LocalizationUtility::translate('wishlist.loginRequired', 'WsCommerce') ?? '', '', \TYPO3\CMS\Core\Type\ContextualFeedbackSeverity::INFO);
            return $this->redirect('wishlist');
        }
        if ($this->request->getMethod() === 'POST' && $product > 0 && $this->catalog->findByUid($product) !== null) {
            $result = $this->wishlist->add($feUser, $this->site()->getIdentifier(), $product, (int)$this->context->getPropertyFromAspect('date', 'timestamp'));
            $this->addFlashMessage(\TYPO3\CMS\Extbase\Utility\LocalizationUtility::translate('wishlist.' . $result, 'WsCommerce') ?? '', '', $result === 'full' ? \TYPO3\CMS\Core\Type\ContextualFeedbackSeverity::WARNING : \TYPO3\CMS\Core\Type\ContextualFeedbackSeverity::OK);
        }
        return $this->redirect('wishlist');
    }

    public function wishlistRemoveAction(int $product = 0): ResponseInterface
    {
        if ($this->request->getMethod() === 'POST' && $this->wishlist->remove($this->feUser(), $this->site()->getIdentifier(), $product)) {
            $this->addFlashMessage(\TYPO3\CMS\Extbase\Utility\LocalizationUtility::translate('wishlist.removed', 'WsCommerce') ?? '', '', \TYPO3\CMS\Core\Type\ContextualFeedbackSeverity::OK);
        }
        return $this->redirect('wishlist');
    }

    /** Address book: the addresses of the account with their defaults. */
    public function addressesAction(): ResponseInterface
    {
        $feUser = $this->feUser();
        $this->view->assignMultiple([
            'loggedIn' => $feUser > 0,
            'addresses' => $this->addressBook->findForUser($feUser),
            'countries' => $this->countries(CheckoutSettings::fromSite($this->site())),
            'settings' => $this->settings,
        ]);
        return $this->privateResponse();
    }

    /** New address ($address 0) or change one – an EXT:form form (Address.form.yaml or commerce.forms.address). */
    public function editAddressAction(int $address = 0): ResponseInterface
    {
        $feUser = $this->feUser();
        $row = $address > 0 ? $this->addressBook->find($feUser, $address) : null;
        if ($feUser <= 0 || ($address > 0 && $row === null)) {
            return $this->redirect('addresses');
        }
        $countries = $this->countries(CheckoutSettings::fromSite($this->site()));
        $values = $row !== null
            ? \WapplerSystems\Commerce\Customer\AddressBook::fields($row) + ['default_billing' => (int)$row['default_billing'], 'default_shipping' => (int)$row['default_shipping']]
            : ['country' => (string)array_key_first($countries)];
        $this->view->assignMultiple([
            'loggedIn' => true,
            'address' => $row,
            'addressForm' => [
                'persistenceIdentifier' => (string)\WapplerSystems\Commerce\Store\StoreSettings::of($this->site())->get('commerce.forms.address', 'EXT:ws_commerce/Resources/Private/Forms/Address.form.yaml'),
                'factory' => \WapplerSystems\Commerce\Form\Factory\AddressFormFactory::class,
                'override' => [
                    'renderingOptions' => [
                        'controllerAction' => 'editAddress',
                        'additionalParams' => ['tx_wscommerce_account' => ['address' => $address]],
                    ],
                    \WapplerSystems\Commerce\Form\Factory\AbstractCommerceFormFactory::CONTEXT => [
                        'address' => $address,
                        'values' => $values,
                        'countries' => $countries,
                        'redirect' => $this->uriBuilder->reset()->setCreateAbsoluteUri(true)->uriFor('addresses'),
                        'flashQueue' => $this->getFlashMessageQueue()->getIdentifier(),
                    ],
                ],
            ],
        ]);
        return $this->privateResponse();
    }

    public function deleteAddressAction(int $address = 0): ResponseInterface
    {
        if ($this->request->getMethod() === 'POST' && $this->addressBook->delete($this->feUser(), $address)) {
            $this->addFlashMessage(\TYPO3\CMS\Extbase\Utility\LocalizationUtility::translate('address.deleted', 'WsCommerce') ?? '', '', \TYPO3\CMS\Core\Type\ContextualFeedbackSeverity::OK);
        }
        return $this->redirect('addresses');
    }

    public function defaultAddressAction(int $address = 0, string $type = ''): ResponseInterface
    {
        if ($this->request->getMethod() === 'POST' && $this->addressBook->setDefault($this->feUser(), $address, $type)) {
            $this->addFlashMessage(\TYPO3\CMS\Extbase\Utility\LocalizationUtility::translate('address.defaultSet.' . $type, 'WsCommerce') ?? '', '', \TYPO3\CMS\Core\Type\ContextualFeedbackSeverity::OK);
        }
        return $this->redirect('addresses');
    }

    /**
     * The return request form (EXT:form, Resources/Private/Forms/Return.form.yaml or commerce.forms.return):
     * persistence identifier and override configuration for formvh:render with the ReturnFormFactory.
     *
     * @return array{persistenceIdentifier: string, factory: class-string, override: array<string, mixed>}
     */
    private function returnForm(array $order, array $returnable): array
    {
        $label = fn(string $key, array $arguments = []): string => \TYPO3\CMS\Extbase\Utility\LocalizationUtility::translate($key, 'WsCommerce', $arguments) ?? $key;
        $items = [];
        foreach ($returnable['items'] as $itemUid => $entry) {
            $items[$itemUid] = [
                'title' => (string)$entry['item']['title'],
                'max' => $entry['quantity'],
                'description' => $label('return.possibleCount', [$entry['quantity']]),
            ];
        }
        $reasons = [];
        foreach (\WapplerSystems\Commerce\Returns\ReturnSettings::fromSite($this->site())->reasons as $reason) {
            $reasons[$reason] = $label('return.reason.' . $reason) ?: $reason;
        }
        return [
            'persistenceIdentifier' => (string)\WapplerSystems\Commerce\Store\StoreSettings::of($this->site())->get('commerce.forms.return', 'EXT:ws_commerce/Resources/Private/Forms/Return.form.yaml'),
            'factory' => \WapplerSystems\Commerce\Form\Factory\ReturnFormFactory::class,
            'override' => [
                'renderingOptions' => [
                    'controllerAction' => 'show',
                    'additionalParams' => ['tx_wscommerce_account' => ['order' => (int)$order['uid']]],
                ],
                \WapplerSystems\Commerce\Form\Factory\AbstractCommerceFormFactory::CONTEXT => [
                    'order' => (int)$order['uid'],
                    'items' => $items,
                    'reasons' => $reasons,
                    'redirect' => $this->uriBuilder->reset()->setCreateAbsoluteUri(true)->uriFor('show', ['order' => (int)$order['uid']]),
                    'flashQueue' => $this->getFlashMessageQueue()->getIdentifier(),
                ],
            ],
        ];
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function reorderable(array $items): array
    {
        return array_values(array_filter(
            $items,
            static fn(array $item): bool => (json_decode((string)$item['options'], true) ?: []) === [] && (int)$item['product'] > 0,
        ));
    }

    /** @param array<string, mixed> $purchase */
    private function available(array $purchase, int $now): bool
    {
        return $purchase['status'] === 'active'
            && ((int)$purchase['expires_at'] === 0 || (int)$purchase['expires_at'] >= $now)
            && ((int)$purchase['max_downloads'] === 0 || (int)$purchase['downloads_used'] < (int)$purchase['max_downloads']);
    }

    /** @return array<string, string> */
    private function countries(CheckoutSettings $settings): array
    {
        $languageService = $this->languageServiceFactory->createFromSiteLanguage($this->request->getAttribute('language'));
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

    private function site(): Site
    {
        return $this->request->getAttribute('site');
    }

    /** Personal data: never in a shared cache, never as referrer to other sites. */
    private function privateResponse(): ResponseInterface
    {
        return $this->htmlResponse()
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('Referrer-Policy', 'same-origin');
    }
}
