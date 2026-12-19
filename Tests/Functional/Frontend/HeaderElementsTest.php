<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Frontend;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Page\AssetCollector;
use TYPO3\CMS\Core\View\ViewFactoryData;
use TYPO3\CMS\Core\View\ViewFactoryInterface;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;
use WapplerSystems\Commerce\Cart\CartSummaryResponder;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;
use WapplerSystems\Commerce\Wishlist\WishlistRepository;

/**
 * Header elements for any site template: the components <wsc:headerActions>, <wsc:miniCart>, <wsc:account>,
 * <wsc:wishlist> (global prefix, no xmlns needed) take their links from the site settings, accept framework classes
 * and slots, and leave out what is switched off. The summary endpoint adds the login state for them.
 */
final class HeaderElementsTest extends CommerceTestCase
{
    private function render(string $source): string
    {
        $request = $this->frontendRequest();
        $view = $this->get(ViewFactoryInterface::class)->create(new ViewFactoryData(request: $request));
        $view->getRenderingContext()->getTemplatePaths()->setTemplateSource($source);
        return (string)$view->render();
    }

    #[Test]
    public function headerActionsLinkCartAccountAndWishlistOfTheSite(): void
    {
        $html = $this->render('<wsc:headerActions class="navbar-nav" itemClass="nav-link" />');
        self::assertStringContainsString('class="wsc-header-actions navbar-nav"', $html);
        self::assertSame(3, substr_count($html, 'wsc-header-item nav-link'), 'account, wishlist, cart with the framework class');
        self::assertMatchesRegularExpression('#class="wsc-minicart[^"]*" href="[^"]+"#', $html);
        self::assertStringContainsString('data-wsc-summary-url="/_commerce/cart/summary?language=0"', $html);
        self::assertMatchesRegularExpression('#tx_wscommerce_account%5Baction%5D=wishlist[^"]*cHash=#', $html, 'wishlist action of the account plugin');
        self::assertLessThan(strpos($html, 'wsc-minicart'), strpos($html, 'wsc-account-link'), 'the cart is the rightmost element');
        self::assertArrayHasKey('ws-commerce-header', $this->get(AssetCollector::class)->getStyleSheets());
        self::assertArrayHasKey('ws-commerce-cart-sync', $this->get(AssetCollector::class)->getJavaScripts());
    }

    #[Test]
    public function slotsReplaceIconAndLabel(): void
    {
        $html = $this->render('<wsc:miniCart showLabel="{false}"><f:fragment name="icon"><i class="my-bag"></i></f:fragment></wsc:miniCart>');
        self::assertStringContainsString('<i class="my-bag"></i>', $html);
        self::assertStringNotContainsString('wsc-header-item__icon', $html, 'the default symbol is replaced');
        self::assertStringContainsString('wsc-header-item__label wsc-visually-hidden', $html, 'text kept for screen readers');
    }

    #[Test]
    public function switchedOffElementsAndStylesAreLeftOut(): void
    {
        $this->changeSiteSettings(['wishlist' => false, 'header' => ['css' => false]]);
        $html = $this->render('<wsc:headerActions />');
        self::assertStringNotContainsString('wsc-wishlist-link', $html);
        self::assertStringContainsString('wsc-account-link', $html);
        self::assertArrayNotHasKey('ws-commerce-header', $this->get(AssetCollector::class)->getStyleSheets(), 'the theme styles the classes itself');
    }

    #[Test]
    public function searchBoxSendsToTheSearchPage(): void
    {
        self::assertStringNotContainsString('wsc-searchbox', $this->render('<wsc:searchBox />'), 'no search page: no box');

        $this->changeSiteSettings(['searchPid' => self::$demo['account'], 'search' => ['enabled' => true]]);
        $html = $this->render('<wsc:searchBox id="top" placeholder="Kaffee suchen" class="mx-auto" />');
        self::assertMatchesRegularExpression('#<form method="get" action="[^"]+" class="wsc-searchbox mx-auto" role="search" data-wsc-search=""#', $html);
        self::assertStringContainsString('name="tx_wscommerce_productsearch[q]"', $html);
        self::assertStringContainsString('id="top-q"', $html, 'own ids per box');
        self::assertStringContainsString('placeholder="Kaffee suchen"', $html);
        self::assertStringContainsString('data-wsc-suggest="/_commerce/search/suggest?language=0"', $html, 'suggestions with Meilisearch');
        self::assertArrayHasKey('ws-commerce-search', $this->get(AssetCollector::class)->getJavaScripts());

        $this->changeSiteSettings(['searchPid' => self::$demo['account'], 'search' => ['enabled' => false]]);
        self::assertStringNotContainsString('data-wsc-suggest=', $this->render('<wsc:searchBox />'), 'without Meilisearch a plain search field');
    }

    #[Test]
    public function currencySwitcherOffersTheDisplayCurrencies(): void
    {
        self::assertStringNotContainsString('wsc-currency-switch', $this->render('<wsc:currencySwitcher />'), 'no display currencies: no switcher');
        $this->changeSiteSettings(['displayCurrencies' => 'EUR,USD,chf']);
        $html = $this->render('<wsc:currencySwitcher id="top-currency" />');
        self::assertStringContainsString('data-wsc-currency="https://shop.example.com/_commerce/currency" data-wsc-base="CHF" hidden="hidden"', $html);
        self::assertSame(['CHF', 'EUR', 'USD'], preg_match_all('#<option value="([A-Z]{3})">#', $html, $m) ? $m[1] : [], 'the store currency first, itself not twice');
        self::assertStringContainsString('id="top-currency"', $html);
        self::assertArrayHasKey('ws-commerce-currency', $this->get(AssetCollector::class)->getJavaScripts());
    }

    #[Test]
    public function summaryTellsLoginStateAndWishlistCount(): void
    {
        $guest = json_decode((string)$this->get(CartSummaryResponder::class)->respond($this->frontendRequest('_commerce/cart/summary'))->getBody(), true);
        self::assertSame([false, 0], [$guest['loggedIn'], $guest['wishlistCount']]);

        $this->getConnectionPool()->getConnectionForTable('fe_users')->insert('fe_users', ['pid' => 1, 'username' => 'header-test', 'password' => 'x']);
        $feUser = (int)$this->getConnectionPool()->getConnectionForTable('fe_users')->lastInsertId();
        foreach (['DEMO-TASSE-01', 'DEMO-MUEHLE-01'] as $sku) {
            $this->get(WishlistRepository::class)->add($feUser, self::SITE, $this->productUid($sku), time());
        }
        $user = new FrontendUserAuthentication();
        $user->user = ['uid' => $feUser];
        $request = $this->frontendRequest('_commerce/cart/summary')->withAttribute('frontend.user', $user);
        $GLOBALS['TYPO3_REQUEST'] = $request;
        $customer = json_decode((string)$this->get(CartSummaryResponder::class)->respond($request)->getBody(), true);
        self::assertSame([true, 2], [$customer['loggedIn'], $customer['wishlistCount']]);
    }
}
