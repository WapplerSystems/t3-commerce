<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Controller;

use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use WapplerSystems\Commerce\Cart\CartRepository;
use WapplerSystems\Commerce\Cart\CartService;
use WapplerSystems\Commerce\Cart\CartSession;
use WapplerSystems\Commerce\Cart\CartSummaryResponder;
use WapplerSystems\Commerce\Cart\Exception\CartException;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Pricing\Amount;
use WapplerSystems\Commerce\Pricing\PriceContext;

/**
 * The cart page (not cached). add/update/remove accept POST only and answer with a redirect to the cart page
 * (post/redirect/get): a reload never adds twice, and the outcome is shown from the cart's notices.
 * The forms send action and controller in the POST body, so no cHash is involved.
 */
final class CartController extends ActionController
{
    public function __construct(
        private readonly CartService $cart,
        private readonly CartSession $session,
        private readonly CartRepository $repository,
        private readonly Context $context,
        private readonly \WapplerSystems\Commerce\Quote\QuoteService $quotes,
    ) {}

    public function showAction(): ResponseInterface
    {
        $cart = $this->cart->build(PriceContext::fromContext($this->context), $this->request->getAttribute('language'));
        $minimum = CheckoutSettings::fromSite($this->request->getAttribute('site'))->minimumOrderTotal;
        $this->view->assignMultiple([
            'cart' => $cart,
            'currency' => (string)($this->settings['currency'] ?? '') ?: 'EUR',
            'summaryUrl' => $this->summaryUrl(),
            'minimumOrderTotal' => $minimum,
            'belowMinimum' => $minimum !== '' && $cart->lines !== [] && (new Amount($cart->subtotal))->isLessThan(new Amount($minimum)),
            'onRequest' => $cart->hasLinesOnRequest(),
            'quotePid' => $this->quotes->allowed($cart, $this->request->getAttribute('site')) ? \WapplerSystems\Commerce\Quote\QuoteSettings::fromSite($this->request->getAttribute('site'))->pid : 0,
        ]);
        return $this->htmlResponse();
    }

    /**
     * Mini cart for the page header (plugin "MiniCart", cached): only a link with empty placeholders, cart-sync.js
     * fills in count and subtotal from the summary endpoint – the page stays in the cache for everybody.
     */
    public function miniAction(): ResponseInterface
    {
        $this->view->assign('summaryUrl', $this->summaryUrl());
        return $this->htmlResponse();
    }

    /**
     * @param array<int|string, mixed> $parts
     * @param array<int|string, mixed> $options
     * @param array<int|string, mixed> $links
     */
    public function addAction(int $product = 0, int $quantity = 1, int $variant = 0, array $parts = [], array $options = [], array $links = []): ResponseInterface
    {
        if ($this->isPost()) {
            try {
                $this->cart->add($product, $quantity, $variant, $parts, $options, $links);
            } catch (CartException $e) {
                $this->rememberError($e);
            }
        }
        return $this->backToCart();
    }

    /** @param array<int|string, mixed> $quantities */
    public function updateAction(array $quantities = []): ResponseInterface
    {
        if ($this->isPost()) {
            $this->cart->update($quantities);
        }
        return $this->backToCart();
    }

    public function removeAction(int $item = 0): ResponseInterface
    {
        if ($this->isPost()) {
            $this->cart->remove($item);
        }
        return $this->backToCart();
    }

    private function summaryUrl(): string
    {
        return CartSummaryResponder::path($this->request->getAttribute('site'))
            . '?language=' . $this->request->getAttribute('language')->getLanguageId();
    }

    private function rememberError(CartException $e): void
    {
        // also for a visitor without cart: the message must reach the cart page
        $cart = $this->session->getOrCreateCart();
        $this->repository->addNotice((int)$cart['uid'], 'error', $e->reason, $e->arguments);
        $this->session->changed();
    }

    private function isPost(): bool
    {
        return $this->request->getMethod() === 'POST';
    }

    private function backToCart(): ResponseInterface
    {
        // the cart page itself, without plugin arguments (and so without cHash)
        return $this->redirectToUri($this->uriBuilder->reset()->setCreateAbsoluteUri(true)->build(), null, 303);
    }
}
