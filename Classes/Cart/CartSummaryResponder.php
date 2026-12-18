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
 */
final readonly class CartSummaryResponder
{
    public const PATH = '_commerce/cart/summary';

    public function __construct(
        private CartService $cart,
        private Context $context,
        private \WapplerSystems\Commerce\Wishlist\WishlistRepository $wishlist,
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

        $view = $this->cart->build(PriceContext::fromContext($this->context), $language, false);
        $currency = (string)\WapplerSystems\Commerce\Store\StoreSettings::of($site)->get('commerce.currency', 'EUR') ?: 'EUR';
        $formatter = new \NumberFormatter((string)$language->getLocale(), \NumberFormatter::CURRENCY);
        $formatted = $formatter->formatCurrency((float)$view->subtotal, $currency);

        $user = $request->getAttribute('frontend.user');
        $feUser = $user instanceof \TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication && is_array($user->user) ? (int)($user->user['uid'] ?? 0) : 0;

        return (new JsonResponse([
            'version' => $view->version,
            'count' => $view->itemCount,
            'subtotal' => $view->subtotal,
            'subtotalFormatted' => $formatted === false ? $view->subtotal . ' ' . $currency : $formatted,
            // header: "Sign in" or "My account", and the badge of the wishlist link
            'loggedIn' => $feUser > 0,
            'wishlistCount' => $feUser > 0 ? $this->wishlist->count($feUser, $site->getIdentifier()) : 0,
        ]))
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('Vary', 'Cookie')
            ->withHeader('X-Robots-Tag', 'noindex');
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
