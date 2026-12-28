<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Cart;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\LanguageAspectFactory;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use WapplerSystems\Commerce\Pricing\PriceContext;

/**
 * GET <site base>_commerce/cart/summary?language=<id> → the visitor's cart in a few numbers, for the header elements
 * (mini cart, account, wishlist) and for open windows that compare their state (cart-sync.js). Never cached, only the
 * own cart and login state, no personal data.
 *
 * &lines=1 adds the cart lines for the mini cart drawer (image, title, variant, quantity, total, product page; a bundle
 * as one line), &notices=1 also hands over – and so consumes – the notices of the last change ("added", "only 3 in
 * stock"), which the drawer shows instead of the cart page. &analytics=1 adds the cart for Matomo's
 * trackEcommerceCartUpdate (only with commerce.analytics.matomo).
 */
final readonly class CartSummaryResponder
{
    public const PATH = '_commerce/cart/summary';

    public function __construct(
        private CartService $cart,
        private Context $context,
        private \WapplerSystems\Commerce\Wishlist\WishlistRepository $wishlist,
        private \WapplerSystems\Commerce\Analytics\MatomoTracking $matomo,
    ) {}

    public static function path(Site $site): string
    {
        return rtrim($site->getBase()->getPath(), '/') . '/' . self::PATH;
    }

    public function matches(ServerRequestInterface $request): bool
    {
        $site = $request->getAttribute('site');
        return $site instanceof Site && $request->getUri()->getPath() === self::path($site);
    }

    public function respond(ServerRequestInterface $request): ResponseInterface
    {
        if ($request->getMethod() !== 'GET') {
            return (new JsonResponse(['error' => 'method not allowed'], 405))->withHeader('Allow', 'GET');
        }
        /** @var Site $site */
        $site = $request->getAttribute('site');
        $language = $this->language($site, (int)($request->getQueryParams()['language'] ?? 0));
        // the page resolver has not run: set the language for overlays and number formats ourselves
        $this->context->setAspect('language', LanguageAspectFactory::createFromSiteLanguage($language));

        $params = $request->getQueryParams();
        $withLines = !empty($params['lines']);
        $view = $this->cart->build(PriceContext::fromContext($this->context), $language, $withLines && !empty($params['notices']));
        $currency = (string)\WapplerSystems\Commerce\Store\StoreSettings::of($site)->get('commerce.currency', 'EUR') ?: 'EUR';
        $formatter = new \NumberFormatter((string)$language->getLocale(), \NumberFormatter::CURRENCY);
        $formatted = $formatter->formatCurrency((float)$view->subtotal, $currency);

        $user = $request->getAttribute('frontend.user');
        $feUser = $user instanceof \TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication && is_array($user->user) ? (int)($user->user['uid'] ?? 0) : 0;

        $extra = $withLines ? ['lines' => $this->lines($view, $site, $language, $formatter, $currency), 'notices' => $this->notices($view, $language)] : [];
        // Matomo e-commerce (matomo.js): the cart with SKU, default-language name, categories, price, quantity
        if (!empty($params['analytics']) && \WapplerSystems\Commerce\Analytics\MatomoTracking::enabled($site)) {
            $extra['analytics'] = $this->matomo->cart($view);
        }

        return (new JsonResponse($extra + [
            'version' => $view->version,
            'count' => $view->itemCount,
            'subtotal' => $view->subtotal,
            'subtotalFormatted' => $formatted === false ? $view->subtotal . ' ' . $currency : $formatted,
            // compare list (cookie of the visitor): badge of the compare link, "in the comparison" on the buttons
            'compare' => $this->compareList($request),
            // header: "Sign in" or "My account", and the badge of the wishlist link
            'loggedIn' => $feUser > 0,
            'wishlistCount' => $feUser > 0 ? $this->wishlist->count($feUser, $site->getIdentifier()) : 0,
        ]))
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('Vary', 'Cookie')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /** @return list<int> product uids of the compare list (same format check as the compare page) */
    private function compareList(ServerRequestInterface $request): array
    {
        $raw = (string)($request->getCookieParams()[\WapplerSystems\Commerce\Controller\CompareController::COOKIE] ?? '');
        return preg_match('/^\d+(-\d+){0,9}$/', $raw) ? array_values(array_unique(array_map('intval', explode('-', $raw)))) : [];
    }

    /** @return list<array{title: string, variant: string, quantity: int, total: string, image: string, url: string}> */
    private function lines(\WapplerSystems\Commerce\Cart\View\CartView $view, Site $site, SiteLanguage $language, \NumberFormatter $formatter, string $currency): array
    {
        $detailPid = (int)\WapplerSystems\Commerce\Store\StoreSettings::of($site, $language->getLanguageId())->get('commerce.detailPid', 0);
        $images = \TYPO3\CMS\Core\Utility\GeneralUtility::makeInstance(\TYPO3\CMS\Extbase\Service\ImageService::class);
        $money = fn(string $amount): string => ($f = $formatter->formatCurrency((float)$amount, $currency)) === false ? $amount . ' ' . $currency : $f;
        $lines = [];
        foreach ($view->lines as $line) {
            // a bundle is one line in the drawer: its first part carries title, quantity and total of the bundle
            if ($line->bundleItem > 0 && !$line->bundleFirst) {
                continue;
            }
            $bundle = $line->bundleItem > 0;
            $image = '';
            if ($line->image !== null) {
                try {
                    $processed = $images->applyProcessingInstructions($line->image, ['maxWidth' => 160, 'maxHeight' => 160]);
                    // absolute: the drawer shows on every page, a relative "fileadmin/…" resolved against /produkt/x
                    $image = $images->getImageUri($processed, true);
                } catch (\Throwable) {
                    // missing file: the drawer shows a placeholder
                }
            }
            $product = $bundle ? $line->bundleProduct : $line->linkProduct;
            $url = '';
            if ($detailPid > 0 && $product > 0) {
                try {
                    $url = (string)$site->getRouter()->generateUri($detailPid, ['_language' => $language,
                        'tx_wscommerce_productdetail' => ['action' => 'show', 'controller' => 'Product', 'product' => $product]]);
                } catch (\Throwable) {
                }
            }
            $lines[] = [
                'title' => $bundle ? $line->bundleTitle : $line->title,
                'variant' => $bundle ? '' : implode(', ', array_map(static fn($v) => $v->text, $line->variant)),
                'quantity' => $bundle ? $line->bundleQty : $line->quantity,
                'total' => $line->onRequest ? '' : $money($bundle ? $line->bundleTotal : $line->rowTotal),
                'image' => $image,
                'url' => $url,
            ];
        }
        return $lines;
    }

    /** @return list<array{type: string, text: string}> */
    private function notices(\WapplerSystems\Commerce\Cart\View\CartView $view, SiteLanguage $language): array
    {
        $languageService = \TYPO3\CMS\Core\Utility\GeneralUtility::makeInstance(\TYPO3\CMS\Core\Localization\LanguageServiceFactory::class)->createFromSiteLanguage($language);
        $notices = [];
        foreach ($view->notices as $notice) {
            $text = $languageService->sL('LLL:EXT:ws_commerce/Resources/Private/Language/locallang.xlf:cart.notice.' . $notice['key']);
            if ($text !== '') {
                try {
                    $text = $notice['arguments'] !== [] ? vsprintf($text, $notice['arguments']) : $text;
                } catch (\ValueError) {
                    // a label with fewer placeholders than arguments: the plain label is better than nothing
                }
                $notices[] = ['type' => $notice['type'], 'text' => $text];
            }
        }
        return $notices;
    }

    private function language(Site $site, int $id): SiteLanguage
    {
        try {
            $language = $site->getLanguageById($id);
            return $language->isEnabled() ? $language : $site->getDefaultLanguage();
        } catch (\InvalidArgumentException) {
            return $site->getDefaultLanguage();
        }
    }
}
