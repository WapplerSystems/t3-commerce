<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Download;

use PHPUnit\Framework\Attributes\Test;
use WapplerSystems\Commerce\Cart\CartService;
use WapplerSystems\Commerce\Cart\CartSession;
use WapplerSystems\Commerce\Cart\Exception\CartException;
use WapplerSystems\Commerce\Checkout\CheckoutCalculator;
use WapplerSystems\Commerce\Checkout\CheckoutData;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Download\DownloadService;
use WapplerSystems\Commerce\Order\OrderService;
use WapplerSystems\Commerce\Order\OrderWorkflow;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Download release, renew, consume and revocation from paid orders.
 * Covers cart link selection (free + optional), foreign link rejection,
 * purchase creation after payment, download limits and expiry.
 */
final class DownloadTest extends CommerceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser();
    }

    private function cartErrorReason(callable $fn): ?string
    {
        try {
            $fn();
            return null;
        } catch (CartException $e) {
            return $e->reason;
        }
    }

    private function linkUid(string $title): int
    {
        return (int)$this->getConnectionPool()
            ->getConnectionForTable('tx_wscommerce_domain_model_downloadablelink')
            ->select(['uid'], 'tx_wscommerce_domain_model_downloadablelink', ['title' => $title, 'deleted' => 0])
            ->fetchOne();
    }

    /**
     * Places an order with exactly the cart contents the original script used:
     * two book lines (free link only, free + optional link) and one video.
     */
    private function placeDownloadOrder(): array
    {
        $session = $this->get(CartSession::class);
        $session->initialize($this->frontendRequest('kasse'));
        $cart = $this->get(CartService::class);

        $book = $this->productUid('DEMO-REZEPTBUCH');
        $video = $this->productUid('DEMO-VIDEO-MILCH');
        $freeLink = $this->linkUid('Rezeptbuch (PDF)');
        $paidLink = $this->linkUid('Latte-Art-Vorlagen');

        $cart->add($book, 1);
        $cart->add($book, 1, 0, [], [], [$paidLink]);
        $cart->add($video, 1);

        $site = $this->site();
        $language = $site->getDefaultLanguage();
        $settings = CheckoutSettings::fromSite($site);

        $checkout = CheckoutData::fromArray([
            'email' => 'dl-test@example.org',
            'terms' => 1,
            'shipping_same' => 1,
            'billing' => ['first_name' => 'T', 'last_name' => 'Download', 'street' => 'W 1', 'zip' => '3000', 'city' => 'Bern', 'country' => 'CH'],
        ]);

        $summary = $this->get(CheckoutCalculator::class)->calculate($checkout, $settings, new PriceContext(), $language, false);
        $prepayment = array_values(array_filter($summary->paymentMethods, static fn($m) => $m['provider'] === 'prepayment'))[0];

        $checkout = CheckoutData::fromArray([
            'email' => 'dl-test@example.org',
            'terms' => 1,
            'shipping_same' => 1,
            'payment_method' => $prepayment['uid'],
            'billing' => ['first_name' => 'T', 'last_name' => 'Download', 'street' => 'W 1', 'zip' => '3000', 'city' => 'Bern', 'country' => 'CH'],
        ]);
        $summary = $this->get(CheckoutCalculator::class)->calculate($checkout, $settings, new PriceContext(), $language, false);

        return $this->get(OrderService::class)->place($checkout, $summary, $settings, $site, $language, 0)['order'];
    }

    #[Test]
    public function cartRejectsForeignLinkAndBuildsLines(): void
    {
        $session = $this->get(CartSession::class);
        $session->initialize($this->frontendRequest('kasse'));
        $cart = $this->get(CartService::class);

        $book = $this->productUid('DEMO-REZEPTBUCH');
        $video = $this->productUid('DEMO-VIDEO-MILCH');
        $freeLink = $this->linkUid('Rezeptbuch (PDF)');
        $paidLink = $this->linkUid('Latte-Art-Vorlagen');
        $videoLink = $this->linkUid('Videokurs (MP4, 1080p)');

        self::assertSame(
            'links_invalid',
            $this->cartErrorReason(static fn() => $cart->add($book, 1, 0, [], [], [$videoLink])),
            'foreign link rejected'
        );

        $cart->add($book, 1);
        $cart->add($book, 1, 0, [], [], [$paidLink]);
        $cart->add($video, 1);

        $view = $cart->build(new PriceContext(), $this->site()->getDefaultLanguage());
        self::assertSame(
            [
                ['Rezeptbuch Espresso (PDF)', [$freeLink], '39.00'],
                ['Rezeptbuch Espresso (PDF)', [$freeLink, $paidLink], '48.00'],
                ['Videokurs Milchschaum', [$videoLink], '59.00'],
            ],
            array_map(static fn($line) => [$line->title, $line->linkUids, $line->unitPrice], $view->lines),
            'two lines for the book (other links), one video'
        );
    }

    #[Test]
    public function releaseAfterPaymentCreatesPurchasesWithLimitsAndExpiry(): void
    {
        $order = $this->placeDownloadOrder();
        $downloads = $this->get(DownloadService::class);

        self::assertSame([], $downloads->findForOrder((int)$order['uid']), 'nothing released while unpaid');

        $this->get(OrderWorkflow::class)->change((int)$order['uid'], 'payment_status', 'paid', $GLOBALS['BE_USER']);
        $purchases = $downloads->findForOrder((int)$order['uid']);

        self::assertCount(4, $purchases, 'released: free + optional + video = 4');
        self::assertSame(
            [5, 5, 0, 3],
            array_map(static fn($purchase) => (int)$purchase['max_downloads'], $purchases),
            'limits copied (5 / unlimited / 3)'
        );
        self::assertSame(
            [true, true, false, true],
            array_map(static fn($purchase) => (int)$purchase['expires_at'] > 0, $purchases),
            'expiry set for links with days'
        );
        self::assertSame(0, $downloads->release($order), 'release is idempotent');
    }

    #[Test]
    public function renewRotatesToken(): void
    {
        $order = $this->placeDownloadOrder();
        $downloads = $this->get(DownloadService::class);

        $this->get(OrderWorkflow::class)->change((int)$order['uid'], 'payment_status', 'paid', $GLOBALS['BE_USER']);
        $purchase = $downloads->findForOrder((int)$order['uid'])[0];
        $oldHash = $purchase['token'];

        $downloads->renew($order);

        self::assertTrue(
            $downloads->findForOrder((int)$order['uid'])[0]['token'] !== $oldHash,
            'renew changes the stored token'
        );
    }

    #[Test]
    public function consumeEnforcesDownloadLimitAndExpiry(): void
    {
        $order = $this->placeDownloadOrder();
        $downloads = $this->get(DownloadService::class);

        $this->get(OrderWorkflow::class)->change((int)$order['uid'], 'payment_status', 'paid', $GLOBALS['BE_USER']);
        $purchases = $downloads->findForOrder((int)$order['uid']);

        $videoPurchase = $purchases[3];
        self::assertSame(
            ['ok', 'ok', 'ok', 'exhausted'],
            [
                $downloads->consume($videoPurchase),
                $downloads->consume($videoPurchase),
                $downloads->consume($videoPurchase),
                $downloads->consume($videoPurchase),
            ],
            '3 downloads ok, 4th exhausted'
        );

        // Unlimited purchase manually expired, as in the original script.
        $this->getConnectionPool()
            ->getConnectionForTable(DownloadService::TABLE)
            ->update(DownloadService::TABLE, ['expires_at' => time() - 10], ['uid' => (int)$purchases[2]['uid']]);

        self::assertSame(
            'expired',
            $downloads->consume($downloads->findForOrder((int)$order['uid'])[2]),
            'expired'
        );
    }

    #[Test]
    public function cancellationRevokesDownloadsAndBlocksConsumeAndRenew(): void
    {
        $order = $this->placeDownloadOrder();
        $downloads = $this->get(DownloadService::class);

        $this->get(OrderWorkflow::class)->change((int)$order['uid'], 'payment_status', 'paid', $GLOBALS['BE_USER']);
        $this->get(OrderWorkflow::class)->change((int)$order['uid'], 'status', 'canceled', $GLOBALS['BE_USER']);

        self::assertSame(
            ['revoked'],
            array_unique(array_column($downloads->findForOrder((int)$order['uid']), 'status')),
            'canceled: all revoked'
        );
        self::assertSame(
            'revoked',
            $downloads->consume($downloads->findForOrder((int)$order['uid'])[0]),
            'revoked cannot be consumed'
        );
        self::assertSame(0, $downloads->renew($order), 'renew does nothing for revoked');
    }
}