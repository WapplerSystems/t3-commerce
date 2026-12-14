<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Cart;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;
use WapplerSystems\Commerce\Cart\CartRepository;
use WapplerSystems\Commerce\Cart\CartService;
use WapplerSystems\Commerce\Cart\CartSession;
use WapplerSystems\Commerce\Cart\CustomOptionResolver;
use WapplerSystems\Commerce\Cart\Exception\CartException;
use WapplerSystems\Commerce\Pricing\Amount;
use WapplerSystems\Commerce\Product\CustomOptionRepository;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * The cart: guest cookie (only its hash stored), carts per store, merge on login, custom options, validation of
 * additions, cleanup of stale carts.
 */
final class CartTest extends CommerceTestCase
{
    private const CUSTOMER = 999001;

    private CartSession $session;
    private CartService $cart;
    private CartRepository $carts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->writeSecondSite();
        $this->session = $this->get(CartSession::class);
        $this->cart = $this->get(CartService::class);
        $this->carts = $this->get(CartRepository::class);
    }

    private function request(?string $cookie = null, int $customer = 0, string $site = self::SITE): ServerRequest
    {
        $request = (new ServerRequest(self::BASE . 'warenkorb', 'GET'))
            ->withAttribute('site', $this->get(SiteFinder::class)->getSiteByIdentifier($site))
            ->withAttribute('normalizedParams', NormalizedParams::createFromServerParams(['HTTPS' => 'on', 'HTTP_HOST' => 'shop.example.com', 'SCRIPT_NAME' => '/index.php']));
        if ($cookie !== null) {
            $request = $request->withCookieParams([CartSession::COOKIE => $cookie]);
        }
        if ($customer > 0) {
            $user = new FrontendUserAuthentication();
            $user->user = ['uid' => $customer];
            $request = $request->withAttribute('frontend.user', $user);
        }
        return $request;
    }

    private function cookie(): string
    {
        return implode("\n", $this->session->applyCookie(new Response())->getHeader('Set-Cookie'));
    }

    private static function token(string $header): ?string
    {
        return preg_match('/wsc_cart=([a-f0-9]{64})/', $header, $m) ? $m[1] : null;
    }

    private static function cookieExpired(string $header): bool
    {
        return str_contains($header, 'wsc_cart=deleted') || str_contains($header, '1970');
    }

    private function reason(callable $add): ?string
    {
        try {
            $add();
            return null;
        } catch (CartException $e) {
            return $e->reason;
        }
    }

    /** @return list<array{int, int}> product, quantity */
    private function lines(int $cart): array
    {
        return array_map(static fn(array $i) => [(int)$i['product'], (int)$i['quantity']], $this->carts->findItems($cart));
    }

    private function rowCount(string $table, array $where): int
    {
        return $this->getConnectionPool()->getConnectionForTable($table)->count('uid', $table, $where);
    }

    #[Test]
    public function guestCartLivesInAnHttpOnlyCookieWhoseHashIsStored(): void
    {
        $this->session->initialize($this->request());
        self::assertNull($this->session->getCart());
        self::assertSame('', $this->cookie(), 'no cart, no cookie');

        $this->cart->add($this->productUid('DEMO-SHIRT-01'), 1);
        $header = $this->cookie();
        $token = self::token($header);
        self::assertNotNull($token);
        foreach (['httponly', 'secure', 'samesite=lax', 'path=/'] as $flag) {
            self::assertStringContainsString($flag, $header);
        }
        $uid = (int)$this->session->getCart()['uid'];
        self::assertSame(hash('sha256', $token), $this->row('tx_wscommerce_cart', ['uid' => $uid])['token_hash']);

        $this->session->initialize($this->request($token));
        self::assertSame($uid, (int)$this->session->getCart()['uid']);
        $this->cart->add($this->productUid('DEMO-TASSE-01'), 2);
        self::assertSame(3, $this->cart->countItems());

        $this->session->initialize($this->request($token, 0, 'second'));
        self::assertNull($this->session->getCart(), 'carts belong to one store');
    }

    #[Test]
    public function malformedOrUnknownCookieIsExpired(): void
    {
        $this->session->initialize($this->request('not-a-token'));
        self::assertTrue(self::cookieExpired($this->cookie()));
        $this->session->initialize($this->request(str_repeat('a', 64)));
        self::assertNull($this->session->getCart());
        self::assertTrue(self::cookieExpired($this->cookie()));
    }

    #[Test]
    public function loginMergesTheGuestCartIntoTheCustomerCart(): void
    {
        $shirt = $this->productUid('DEMO-SHIRT-01');
        $cup = $this->productUid('DEMO-TASSE-01');
        $this->session->initialize($this->request());
        $this->cart->add($shirt, 1);
        $this->cart->add($cup, 2);
        $token = self::token($this->cookie());
        $guestCart = (int)$this->session->getCart()['uid'];

        $this->session->initialize($this->request(null, self::CUSTOMER));
        $this->cart->add($cup, 1);
        $customerCart = (int)$this->session->getCart()['uid'];
        $row = $this->row('tx_wscommerce_cart', ['uid' => $customerCart]);
        self::assertSame(['', self::CUSTOMER], [$row['token_hash'], (int)$row['fe_user']], 'customer carts have no token');
        self::assertSame('', $this->cookie());

        $this->session->initialize($this->request($token, self::CUSTOMER));
        self::assertTrue(self::cookieExpired($this->cookie()), 'guest cookie removed after login');
        self::assertSame($customerCart, (int)$this->session->getCart()['uid']);
        self::assertSame([[$cup, 3], [$shirt, 1]], $this->lines($customerCart));
        self::assertSame(0, $this->rowCount('tx_wscommerce_cart', ['uid' => $guestCart]));
        self::assertSame(0, $this->rowCount('tx_wscommerce_cart_item', ['cart' => $guestCart]));
    }

    #[Test]
    public function customerWithoutCartAdoptsTheGuestCart(): void
    {
        $this->session->initialize($this->request());
        $this->cart->add($this->productUid('DEMO-FILTER-04'), 5);
        $token = self::token($this->cookie());
        $guestCart = (int)$this->session->getCart()['uid'];
        $this->session->initialize($this->request($token, self::CUSTOMER + 1));
        self::assertSame($guestCart, (int)$this->session->getCart()['uid']);
        $row = $this->row('tx_wscommerce_cart', ['uid' => $guestCart]);
        self::assertSame(['', self::CUSTOMER + 1], [$row['token_hash'], (int)$row['fe_user']]);
    }

    #[Test]
    public function customOptionsAreNormalizedAndPriced(): void
    {
        $repository = $this->get(CustomOptionRepository::class);
        $resolver = $this->get(CustomOptionResolver::class);
        $filter = $this->productUid('DEMO-FILTER-04');
        $options = $repository->findForProduct($filter);
        $option = (string)$options[0]['uid'];
        [$v1, $v2] = [(int)$options[0]['values'][0]['uid'], (int)$options[0]['values'][1]['uid']];
        $price1 = $options[0]['values'][0]['price'];
        $price2 = $options[0]['values'][1]['price'];

        self::assertSame([$option => [$v1, $v2]], $resolver->normalize($filter, [$option => [(string)$v2, (string)$v1, (string)$v1]]), 'checkbox: both, sorted, unique');
        self::assertSame('option_invalid', $this->reason(fn() => $resolver->normalize($filter, [$option => [999999]])));
        self::assertSame(
            bcadd((string)$price1, (string)$price2, 4),
            (string)$resolver->surcharge($filter, [$option => [$v1, $v2]], new Amount('3.20')),
            'fixed surcharges add up'
        );

        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_customoptionvalue')
            ->update('tx_wscommerce_domain_model_customoptionvalue', ['price_type' => 'percent', 'price' => '10'], ['uid' => $v1]);
        $fresh = new CustomOptionResolver(new CustomOptionRepository($this->getConnectionPool(), $this->get(Context::class)));
        self::assertSame('0.3200', (string)$fresh->surcharge($filter, [$option => [$v1]], new Amount('3.20')), '10 % of 3.20');
    }

    #[Test]
    public function dropdownAndTextOptionsAreValidated(): void
    {
        $resolver = $this->get(CustomOptionResolver::class);
        $shirt = $this->productUid('DEMO-SHIRT-01');
        $options = $this->get(CustomOptionRepository::class)->findForProduct($shirt);
        $byType = array_column($options, null, 'input_type');
        $logo = $byType['dropdown'];
        $name = $byType['field'];
        self::assertSame('option_invalid', $this->reason(fn() => $resolver->normalize($shirt, [(string)$logo['uid'] => [(int)$logo['values'][0]['uid'], (int)$logo['values'][1]['uid']]])), 'dropdown takes one value');
        self::assertSame([(string)$name['uid'] => 'Anna'], $resolver->normalize($shirt, [(string)$name['uid'] => "  An\x07na\t "]), 'control characters stripped, trimmed');
        self::assertSame('option_too_long', $this->reason(fn() => $resolver->normalize($shirt, [(string)$name['uid'] => str_repeat('x', (int)$name['max_characters'] + 1)])));
        self::assertSame([], $resolver->normalize($shirt, ['999999' => 'x']), 'unknown option ignored');
    }

    #[Test]
    public function additionsAreValidated(): void
    {
        $this->session->initialize($this->request(null, self::CUSTOMER));
        $shirt = $this->productUid('DEMO-SHIRT-01');
        self::assertSame('quantity_invalid', $this->reason(fn() => $this->cart->add($shirt, 0)));
        self::assertSame('quantity_invalid', $this->reason(fn() => $this->cart->add($shirt, 10000)));
        self::assertSame('product_unavailable', $this->reason(fn() => $this->cart->add(999999)));
        self::assertSame('product_unavailable', $this->reason(fn() => $this->cart->add($this->productUid('DEMO-JACKE-ROT-S'))), 'a variant is not added directly');
        self::assertSame('variant_required', $this->reason(fn() => $this->cart->add($this->productUid('DEMO-JACKE'), 1, $this->productUid('DEMO-BOHNEN-250'))), 'foreign variant');
        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product')
            ->update('tx_wscommerce_domain_model_product', ['stock' => 0, 'backorders' => 0], ['uid' => $this->productUid('DEMO-JACKE-ROT-L')]);
        self::assertSame('stock_insufficient', $this->reason(fn() => $this->cart->add($this->productUid('DEMO-JACKE'), 1, $this->productUid('DEMO-JACKE-ROT-L'))));
        self::assertSame('quantity_missing', $this->reason(fn() => $this->cart->add($this->productUid('DEMO-SET-START'), 1, 0, [$shirt => 1])), 'grouped: part not in the set');
        self::assertSame('bundle_option_required', $this->reason(fn() => $this->cart->add($this->productUid('DEMO-BUNDLE-ESPRESSO'))));
        self::assertNull($this->reason(fn() => $this->cart->add($this->productUid('DEMO-REZEPTBUCH'), 500)), 'downloadable: no stock limit');
    }

    #[Test]
    public function staleGuestCartsAreRemovedCustomerCartsKept(): void
    {
        $this->session->initialize($this->request(null, self::CUSTOMER));
        $this->cart->add($this->productUid('DEMO-TASSE-01'), 1);
        $customerCart = (int)$this->session->getCart()['uid'];
        $this->session->initialize($this->request());
        $this->cart->add($this->productUid('DEMO-TASSE-01'), 1);
        $guestCart = (int)$this->session->getCart()['uid'];
        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_cart')->update('tx_wscommerce_cart', ['tstamp' => time() - 40 * 86400], ['uid' => $guestCart]);

        self::assertGreaterThanOrEqual(1, $this->carts->deleteStale(30, 180));
        self::assertSame(0, $this->rowCount('tx_wscommerce_cart', ['uid' => $guestCart]));
        self::assertSame(0, $this->rowCount('tx_wscommerce_cart_item', ['cart' => $guestCart]));
        self::assertSame(1, $this->rowCount('tx_wscommerce_cart', ['uid' => $customerCart]));
    }
}
