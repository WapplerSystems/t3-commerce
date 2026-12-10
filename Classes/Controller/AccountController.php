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
    ) {}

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
            'invoiceUrl' => $row !== null ? \WapplerSystems\Commerce\Invoice\InvoiceMiddleware::url($this->site(), \WapplerSystems\Commerce\Invoice\InvoiceMiddleware::ACCOUNT . (int)$row['uid']) : '',
            'eInvoice' => \WapplerSystems\Commerce\Invoice\EInvoiceBuilder::isEnabledFor($this->site()),
            'creditMemos' => $row !== null ? $this->memos->findForOrder((int)$row['uid']) : [],
            'returns' => $row !== null ? $this->returns->findForOrder((int)$row['uid']) : [],
            'returnable' => $row !== null ? $this->returnService->returnable($row, $this->site()) : null,
            'returnReasons' => \WapplerSystems\Commerce\Returns\ReturnSettings::fromSite($this->site())->reasons,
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
     * Return request for pieces of a shipped order (POST from the order page). Errors and the success message are
     * shown on the order page again.
     *
     * @param array<int|string, int|string> $qty order item uid => pieces
     */
    public function requestReturnAction(int $order = 0, array $qty = [], string $reason = '', string $comment = ''): ResponseInterface
    {
        if ($this->request->getMethod() !== 'POST') {
            return $this->redirect('show', null, null, ['order' => $order]);
        }
        $quantities = [];
        foreach ($qty as $item => $quantity) {
            $quantities[(int)$item] = (int)$quantity;
        }
        $label = static fn(string $key, array $arguments) => \TYPO3\CMS\Extbase\Utility\LocalizationUtility::translate($key, 'WsCommerce', $arguments) ?? $key;
        try {
            $return = $this->returnService->request($order, $this->feUser(), $this->site(), $quantities, $reason, $comment);
            $this->addFlashMessage($label('return.requested', [$return['number']]), '', \TYPO3\CMS\Core\Type\ContextualFeedbackSeverity::OK);
        } catch (\WapplerSystems\Commerce\Returns\Exception\ReturnException $e) {
            $this->addFlashMessage($label('return.error.' . $e->reason, $e->arguments), '', \TYPO3\CMS\Core\Type\ContextualFeedbackSeverity::ERROR);
        }
        // post/redirect/get: a reload does not send the request again
        return $this->redirect('show', null, null, ['order' => $order]);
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
