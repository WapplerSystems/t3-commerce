<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Event;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\EventDispatcher\ListenerProvider;
use WapplerSystems\Commerce\Cart\CartService;
use WapplerSystems\Commerce\Cart\CartSession;
use WapplerSystems\Commerce\Cart\Exception\CartException;
use WapplerSystems\Commerce\Catalog\CatalogQuery;
use WapplerSystems\Commerce\Catalog\CatalogRepository;
use WapplerSystems\Commerce\Checkout\CheckoutCalculator;
use WapplerSystems\Commerce\Checkout\CheckoutData;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Download\DownloadService;
use WapplerSystems\Commerce\Invoice\InvoiceRenderer;
use WapplerSystems\Commerce\Pricing\Amount;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Promotion\CartDiscountResult;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Event listeners of the extension: checkout modifications (shipping, payment, discount),
 * order placement (refusal, field injection, mail control, stock booking),
 * invoice variable override, catalog query narrowing and download release notification.
 */
final class CommerceEventsTest extends CommerceTestCase
{
    private ?ListenerProvider $listenerProvider = null;
    private object $spy;
    /** @var list<array{0:string,1:string,2:string,3:string}> */

    protected function siteSettings(): array
    {
        return [
            'prices_include_tax' => 1,
            'invoice' => [
                'qrBill' => true,
                'creditor' => [
                    'name' => 'Test Shop',
                    'iban' => 'CH1234567890123456789',
                    'bic' => 'CHASCHZZXXX',
                ],
            ],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser();
        $this->listenerProvider = $this->get(ListenerProvider::class);
        $this->spy = new class {
            public array $seen = [];
            public array $handlers = [];
            public function __invoke(object $event): void
            {
                $this->seen[] = (new \ReflectionClass($event))->getShortName();
                foreach ($this->handlers[$event::class] ?? [] as $handler) {
                    $handler($event);
                }
            }
        };
        $this->getContainer()->set('test.event.spy', $this->spy);

        // Register the spy for all events used by these tests (the container is booted fresh for every test, so the
        // listeners need no removal); handlers per test are added later.
        $events = [
            'Checkout\\Event\\ModifyShippingMethodsEvent',
            'Checkout\\Event\\ModifyPaymentMethodsEvent',
            'Checkout\\Event\\AfterCheckoutCalculatedEvent',
            'Promotion\\Event\\ModifyCartDiscountEvent',
            'Order\\Event\\BeforeOrderPlacedEvent',
            'Order\\Event\\AfterStockBookedEvent',
            'Order\\Event\\BeforeOrderMailSentEvent',
            'Invoice\\Event\\ModifyInvoiceVariablesEvent',
            'Catalog\\Event\\ModifyCatalogQueryEvent',
            'Download\\Event\\DownloadsReleasedEvent',
        ];
        foreach ($events as $eventClass) {
            $fullEvent = 'WapplerSystems\\Commerce\\' . $eventClass;
            $identifier = 'test-event-' . uniqid() . '-' . str_replace('\\', '_', $eventClass);
            $this->listenerProvider->addListener($fullEvent, 'test.event.spy', '__invoke', $identifier);
        }
    }

    /** Adds a handler for a specific event (no registration needed, already registered in setUp). */
    private function addEventHandler(string $eventClass, callable $handler): void
    {
        $fullEvent = 'WapplerSystems\\Commerce\\' . $eventClass;
        $this->spy->handlers[$fullEvent][] = $handler;
    }

    /** Adds the checkout modification handlers (shipping, payment, discount) used by several tests. */
    private function addCheckoutModificationHandlers(): void
    {
        $this->addEventHandler('Checkout\\Event\\ModifyShippingMethodsEvent', function ($e) {
            $methods = array_filter($e->getMethods(), fn($x) => $x['title'] !== 'Paket Express');
            foreach ($methods as &$x) {
                if ($x['title'] === 'Paket Economy') {
                    $x['cost'] = '1.00';
                }
            }
            $e->setMethods($methods);
        });
        $this->addEventHandler('Checkout\\Event\\ModifyPaymentMethodsEvent', fn($e) =>
            $e->setMethods(array_filter($e->getMethods(), fn($x) => $x['provider'] !== 'invoice')));
        $this->addEventHandler('Promotion\\Event\\ModifyCartDiscountEvent', function ($e) {
            $line = $e->lines[0];
            $e->setResult(new CartDiscountResult(
                [['rule' => 0, 'title' => 'ERP-Rabatt', 'code' => '', 'amount' => '5.00']],
                [$line->uid => new Amount('5.00')],
                new Amount('5.00')
            ));
        });
    }

    /** Builds CheckoutData for direct calculation tests. */
    private function checkoutData(string $country, string $shippingTitle, string $paymentTitle): CheckoutData
    {
        $settings = CheckoutSettings::fromSite($this->site());
        $shippingUid = $this->methodUid('tx_wscommerce_domain_model_shippingmethod', $shippingTitle);
        $paymentUid = $this->methodUid('tx_wscommerce_domain_model_paymentmethod', $paymentTitle);
        return CheckoutData::fromArray([
            'email' => 'test@example.org',
            'terms' => 1,
            'shipping_same' => 1,
            'shipping_method' => $shippingUid,
            'payment_method' => $paymentUid,
            'billing' => [
                'first_name' => 'Max',
                'last_name' => 'Test',
                'street' => 'Weg 1',
                'zip' => '8000',
                'city' => 'Zürich',
                'country' => $country,
            ],
        ]);
    }

    #[Test]
    public function checkoutModificationEvents(): void
    {
        $this->addCheckoutModificationHandlers();

        $session = $this->get(CartSession::class);
        $session->initialize($this->frontendRequest('kasse'));
        $cart = $this->get(CartService::class);
        $cart->add($this->productUid('DEMO-SHIRT-01'), 1);

        $settings = CheckoutSettings::fromSite($this->site());
        $language = $this->site()->getDefaultLanguage();
        $data = $this->checkoutData('CH', 'Paket Economy', 'Rechnung');
        $sum = $this->get(CheckoutCalculator::class)->calculate($data, $settings, new PriceContext(), $language, false);

        self::assertFalse(in_array('Paket Express', array_column($sum->shippingMethods, 'title'), true), 'shipping methods filtered and repriced: Express removed');
        self::assertSame('1.00', (string)$sum->shippingCost, 'shipping methods filtered and repriced: economy cost 1.00');

        self::assertFalse(in_array('invoice', array_column($sum->paymentMethods, 'provider'), true), 'invoice removed');
        $fallbackUid = (int)(array_values($sum->paymentMethods)[0]['uid'] ?? 0);
        self::assertSame($fallbackUid, (int)$sum->paymentMethod['uid'], 'fallback chosen: first offered method');

        self::assertSame('5.00', (string)$sum->discountTotal(), 'own discount: discount amount');
        self::assertSame('45.00', (string)$sum->grandTotal, 'own discount: grand total 45');

        self::assertTrue(in_array('AfterCheckoutCalculatedEvent', $this->spy->seen, true), 'after-calculation event seen');
    }

    #[Test]
    public function beforeOrderEvents(): void
    {
        $this->addCheckoutModificationHandlers();

        // Refusal before the order
        $this->addEventHandler('Order\\Event\\BeforeOrderPlacedEvent', fn($e) => $e->refuse('Bonitätsprüfung negativ'));
        $n = (int)$this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order')->count('uid', 'tx_wscommerce_order', []);
        $reason = null;
        try {
            $this->placeOrder(['DEMO-SHIRT-01' => 1], 'CH', 'Paket Economy', 'Rechnung', ['email' => 'test@example.org']);
        } catch (CartException $e) {
            $reason = $e->reason;
        }
        self::assertSame('Bonitätsprüfung negativ', $reason, 'refused: reason');
        self::assertSame($n, (int)$this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order')->count('uid', 'tx_wscommerce_order', []), 'refused: nothing written');

        // Remove refusal handler, add field/mail/stock handlers
        unset($this->spy->handlers['WapplerSystems\\Commerce\\Order\\Event\\BeforeOrderPlacedEvent']);
        $this->addEventHandler('Order\\Event\\BeforeOrderPlacedEvent', fn($e) => $e->addFields(['email' => 'evil@example.org', 'tracking_number' => 'ERP-4711']));

        $mailLog = [];
        $this->addEventHandler('Order\\Event\\BeforeOrderMailSentEvent', function ($e) use (&$mailLog) {
            $mailLog[] = $e->template . ($e->forShop ? ':shop' : ':customer');
            if ($e->forShop) {
                $e->skip();
            } else {
                $e->email->bcc('archiv@example.org');
            }
        });

        $stockLog = null;
        $this->addEventHandler('Order\\Event\\AfterStockBookedEvent', function ($e) use (&$stockLog) {
            $stockLog = $e->remaining;
        });

        $order = $this->placeOrder(['DEMO-SHIRT-01' => 1], 'CH', 'Paket Economy', 'Rechnung', ['email' => 'test@example.org']);

        self::assertSame('ERP-4711', $order['tracking_number'], 'own field written (tracking_number)');
        self::assertSame('test@example.org', $order['email'], 'extension field kept (email)');

        self::assertSame('5.00', $order['discount_total'], 'stored discount amount');
        $discounts = json_decode($order['discounts'], true);
        self::assertSame('ERP-Rabatt', $discounts[0]['title'], 'stored discount title');

        self::assertTrue(is_array($stockLog) && isset($stockLog[$this->productUid('DEMO-SHIRT-01')]), 'stock event with remaining stock');

        self::assertSame(['OrderConfirmation:customer', 'OrderConfirmation:shop'], $mailLog, 'mail events: customer + shop seen');

        $mails = $this->sentMails();
        self::assertCount(1, $mails, 'only customer mail sent (shop skipped)');
        // Bcc is not a header of the sent message any more, but an envelope recipient
        self::assertSame(['archiv@example.org'], array_values(array_diff($mails[0]['recipients'], $mails[0]['to'])), 'BCC added');
    }

    #[Test]
    public function invoiceVariableEvent(): void
    {
        $order = $this->placeOrder(['DEMO-SHIRT-01' => 1], 'CH', 'Paket Economy', 'Vorkasse');

        $this->addEventHandler('Invoice\\Event\\ModifyInvoiceVariablesEvent', function ($e) {
            $variables = $e->getVariables();
            $variables['shopName'] = 'Eventshop';
            $variables['qr'] = null;
            $variables['qrSvg'] = '';
            $e->setVariables($variables);
        });

        $html = $this->get(InvoiceRenderer::class)->render($order, $this->site());

        self::assertTrue(str_contains($html, 'Eventshop'), 'invoice variables changed: shop name');
        self::assertFalse(str_contains($html, '<svg'), 'invoice variables changed: no QR SVG');
    }

    #[Test]
    public function catalogQueryEvent(): void
    {
        $settings = CheckoutSettings::fromSite($this->site());
        $catalog = $this->get(CatalogRepository::class);
        $query = new CatalogQuery($settings->storagePids);

        $all = $catalog->count($query);

        $this->addEventHandler('Catalog\\Event\\ModifyCatalogQueryEvent', fn($e) =>
            $e->queryBuilder->andWhere($e->queryBuilder->expr()->eq('p.sku', $e->queryBuilder->createNamedParameter('DEMO-SHIRT-01')))
        );

        self::assertSame(1, $catalog->count($query), 'catalog query narrowed: count');
        self::assertSame(1, count($catalog->find($query, 10)), 'catalog query narrowed: find');
        self::assertTrue($all > 1, 'catalog query narrowed: original catalog had more than one product');
    }

    #[Test]
    public function downloadsReleasedEvent(): void
    {
        $releasedCount = null;
        $this->addEventHandler('Download\\Event\\DownloadsReleasedEvent', function ($e) use (&$releasedCount) {
            $releasedCount = count($e->purchases);
        });

        // Virtual product: no shipping required, override shipping_method with 0.
        $order = $this->placeOrder(
            ['DEMO-VIDEO-MILCH' => 1],
            'CH',
            'Paket Economy',
            'Vorkasse',
            ['shipping_method' => 0]
        );

        $downloadService = $this->get(DownloadService::class);
        $downloadService->release($order);
        self::assertSame(1, $releasedCount, 'downloads released event with the new purchases');

        $downloadService->release($order);
        self::assertSame(1, $releasedCount, 'no event when nothing new');
    }
}