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
use WapplerSystems\Commerce\Promotion\CartRuleEngine;

/**
 * The cart page (not cached). add/update/remove accept POST only and answer with a redirect to the cart page
 * (post/redirect/get): a reload never adds twice, and the outcome is shown from the cart's notices.
 * The forms send action and controller in the POST body, so no cHash is involved.
 *
 * The coupon field: an accepted code is stored with the checkout values of the cart (the checkout takes it over), the
 * page shows the discounts of the cart rules – those without code as well. A code that is unknown or used up is not
 * stored, only reported.
 */
final class CartController extends ActionController
{
    public function __construct(
        private readonly CartService $cart,
        private readonly CartSession $session,
        private readonly CartRepository $repository,
        private readonly Context $context,
        private readonly \WapplerSystems\Commerce\Quote\QuoteService $quotes,
        private readonly CartRuleEngine $cartRules,
    ) {}

    public function showAction(): ResponseInterface
    {
        $cart = $this->cart->build(PriceContext::fromContext($this->context), $this->request->getAttribute('language'));
        $checkout = CheckoutSettings::fromSite($this->request->getAttribute('site'));
        $minimum = $checkout->minimumOrderTotal;
        $coupon = '';
        $discount = null;
        $giftLines = [];
        if ($cart->lines !== [] && !$cart->hasLinesOnRequest()) {
            $state = $this->checkoutState();
            $coupon = self::storedCoupon($state);
            $discount = $this->discount($cart, $coupon, $checkout, (string)($state['data']['email'] ?? ''));
            $giftLines = $this->cart->giftLines($discount->gifts, $cart, PriceContext::fromContext($this->context), $this->request->getAttribute('language'));
        }
        $label = static fn(string $key, array $arguments = []): string => \TYPO3\CMS\Extbase\Utility\LocalizationUtility::translate($key, 'WsCommerce', $arguments) ?? $key;
        $this->view->assignMultiple([
            'discount' => $discount,
            'giftLines' => $giftLines,
            'afterDiscount' => $discount !== null && !$discount->total->isZero() ? (new Amount($cart->subtotal))->subtract($discount->total)->toDecimalString(2) : '',
            'coupon' => $coupon,
            'couponApplied' => $coupon !== '' && $discount !== null && $discount->couponError === '',
            'couponMessage' => $coupon === '' || $discount === null ? '' : ($discount->couponError !== ''
                ? $label('checkout.coupon.error.' . $discount->couponError, [$coupon])
                : $label('checkout.coupon.applied', [$coupon])),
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
     * @param array<int|string, mixed> $bundle bundle: option uid => selection uid(s)
     * @param array<int|string, mixed> $bundleQty bundle: selection uid => quantity (where the customer may change it)
     */
    public function addAction(int $product = 0, int $quantity = 1, int $variant = 0, array $parts = [], array $options = [], array $links = [], array $bundle = [], array $bundleQty = []): ResponseInterface
    {
        if ($this->isPost()) {
            try {
                $this->cart->add($product, $quantity, $variant, $parts, $options, $links, $bundle, $bundleQty);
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

    /**
     * Redeem (code) or remove (remove=1) a coupon. Only codes the cart rules know and that have uses left are stored;
     * a code whose conditions are not met yet (e.g. minimum order value) is kept with a hint.
     */
    public function couponAction(string $code = '', bool $remove = false): ResponseInterface
    {
        $cartRow = $this->isPost() ? $this->session->getCart() : null;
        if ($cartRow === null) {
            return $this->backToCart();
        }
        $code = $remove ? '' : CartRuleEngine::normalizeCode(preg_replace('/\s+/', '', $code) ?? '');
        $state = $this->repository->getCheckout((int)$cartRow['uid']);
        if ($code !== '') {
            $cart = $this->cart->build(PriceContext::fromContext($this->context), $this->request->getAttribute('language'), false);
            $result = $this->discount($cart, $code, CheckoutSettings::fromSite($this->request->getAttribute('site')), (string)($state['data']['email'] ?? ''));
            if (in_array($result->couponError, ['invalid', 'used_up'], true)) {
                $this->repository->addNotice((int)$cartRow['uid'], 'error', 'coupon_' . $result->couponError, [$code]);
                $this->session->changed();
                return $this->backToCart();
            }
        }
        $state['coupon'] = $code;
        if (isset($state['data']) && is_array($state['data'])) {
            $state['data']['coupon'] = $code;
        }
        $this->repository->setCheckout((int)$cartRow['uid'], $state);
        if ($remove) {
            $this->repository->addNotice((int)$cartRow['uid'], 'ok', 'coupon_removed');
        }
        $this->session->changed();
        return $this->backToCart();
    }

    /**
     * The coupon of the cart: what the checkout form last had, else what the cart page stored.
     *
     * @param array<string, mixed> $state
     */
    public static function storedCoupon(array $state): string
    {
        return CartRuleEngine::normalizeCode((string)($state['data']['coupon'] ?? $state['coupon'] ?? ''));
    }

    /** @return array<string, mixed> */
    private function checkoutState(): array
    {
        $cart = $this->session->getCart();
        return $cart !== null ? $this->repository->getCheckout((int)$cart['uid']) : [];
    }

    private function discount(\WapplerSystems\Commerce\Cart\View\CartView $cart, string $coupon, CheckoutSettings $settings, string $email): \WapplerSystems\Commerce\Promotion\CartDiscountResult
    {
        $priceContext = PriceContext::fromContext($this->context);
        $user = $this->request->getAttribute('frontend.user');
        $feUser = $user instanceof \TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication && is_array($user->user) ? (int)($user->user['uid'] ?? 0) : 0;
        return $this->cartRules->apply($cart->lines, new Amount($cart->subtotal), $coupon, $settings->storagePids, $priceContext->customerGroups, $feUser, $email, $priceContext->site);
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
        // the order form replaces the cart page (commerce.checkout.editItems): back to the checkout
        $settings = \WapplerSystems\Commerce\Store\StoreSettings::of($this->request->getAttribute('site'));
        $checkoutPid = (int)$settings->get('commerce.checkoutPid', 0);
        if ($checkoutPid > 0 && (bool)$settings->get('commerce.checkout.editItems', false)) {
            return $this->redirectToUri($this->uriBuilder->reset()->setTargetPageUid($checkoutPid)->setCreateAbsoluteUri(true)->build(), null, 303);
        }
        // the cart page itself, without plugin arguments (and so without cHash)
        return $this->redirectToUri($this->uriBuilder->reset()->setCreateAbsoluteUri(true)->build(), null, 303);
    }
}
