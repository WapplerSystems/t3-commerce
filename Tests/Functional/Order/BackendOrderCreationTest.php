<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Order;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Backend\Module\ModuleRegistry;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use WapplerSystems\Commerce\Controller\Backend\OrderModuleController;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Backend order creation: order form, calculation, validation, online payment refusal,
 * placing an order as backend user, and the show/reorder views.
 */
final class BackendOrderCreationTest extends CommerceTestCase
{
    private ModuleRegistry $moduleRegistry;
    private Router $router;
    private OrderModuleController $controller;
    private \TYPO3\CMS\Backend\Module\ModuleInterface $module;
    private \Symfony\Component\Routing\Route $route;

    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser('de'); // the form texts are checked in German
        // The simulated payment provider must be enabled to make the test method available for refusal checks.
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['ws_commerce']['testPaymentProvider'] = true;

        $this->moduleRegistry = $this->get(ModuleRegistry::class);
        $this->router = $this->get(Router::class);
        $this->module = $this->moduleRegistry->getModule('commerce_orders');
        $this->route = $this->router->getRoute('commerce_orders');
        $this->controller = $this->get(OrderModuleController::class);
    }

    /**
     * Builds a backend request for the order module and calls the controller.
     */
    private function callBackend(array $params, string $method = 'GET'): ResponseInterface
    {
        $request = (new ServerRequest('https://shop.example.com/typo3/module/commerce/orders', $method))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('module', $this->module)
            ->withAttribute('route', $this->route)
            ->withAttribute('normalizedParams', NormalizedParams::createFromServerParams([
                'HTTPS' => 'on',
                'HTTP_HOST' => 'shop.example.com',
                'SCRIPT_NAME' => '/typo3/index.php',
            ]));

        if ($method === 'GET') {
            $request = $request->withQueryParams($params);
        } else {
            $request = $request->withQueryParams(['id' => $params['id'] ?? null]);
            $request = $request->withParsedBody($params);
        }

        $GLOBALS['TYPO3_REQUEST'] = $request;
        return $this->controller->handleRequest($request);
    }

    private function stockOf(string $sku): int
    {
        return (int)$this->row('tx_wscommerce_domain_model_product', ['uid' => $this->productUid($sku)])['stock'];
    }

    private function cartCount(): int
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_cart');
        return (int)$connection->count('*', 'tx_wscommerce_cart', []);
    }

    private function findOrderByEmail(string $email): ?array
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order');
        return $connection->fetchAssociative(
            'SELECT * FROM tx_wscommerce_order WHERE email = ? ORDER BY uid DESC LIMIT 1',
            [$email]
        ) ?: null;
    }

    #[Test]
    public function backendOrderCreationFlow(): void
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order');
        $folder = self::$demo['folder'];
        $productUid = $this->productUid('DEMO-TASSE-01');
        $stockBefore = $this->stockOf('DEMO-TASSE-01');
        $cartsBefore = $this->cartCount();

        $paymentRows = $connection->executeQuery(
            'SELECT uid, provider FROM tx_wscommerce_domain_model_paymentmethod WHERE deleted = 0 AND hidden = 0 AND pid = ?',
            [$folder],
            ['integer']
        )->fetchAllAssociative();
        $payments = array_column($paymentRows, 'uid', 'provider');

        $base = [
            'id' => $folder,
            'action' => 'create',
            'email' => 'telefon@mailtest.wappler.systems',
            'phone' => '+41 44 000 00 00',
            'billing' => [
                'company' => '',
                'first_name' => 'Tele',
                'last_name' => 'Fon',
                'street' => 'Weg 1',
                'zip' => '8000',
                'city' => 'Zürich',
                'country' => 'CH',
            ],
            'shipping_same' => '1',
            'payment_method' => $payments['prepayment'],
            'notify' => '0',
            'lines' => [
                ['sku' => 'DEMO-TASSE-01', 'quantity' => '2'],
                ['sku' => '', 'quantity' => '1'],
            ],
        ];

        // 1. GET the create form
        $html = (string)$this->callBackend(['id' => $folder, 'action' => 'create'])->getBody();
        self::assertStringContainsString('name="lines[0][sku]"', $html, 'form: product rows');
        self::assertStringContainsString('name="billing[street]"', $html, 'form: address');
        self::assertStringContainsString('value="calculate"', $html, 'form: calculate button');
        self::assertStringContainsString('value="place"', $html, 'form: place button');
        self::assertStringNotContainsString('>PayPal<', $html, 'online payment (PayPal) not offered');

        // 2. Calculate the order (no persistence)
        $html = (string)$this->callBackend(array_merge($base, ['submit' => 'calculate']), 'POST')->getBody();
        self::assertStringContainsString('2 × Espressotasse', $html, 'calculate: summary with the line');
        self::assertStringContainsString('Gesamt', $html, 'calculate: total (German label of create.total)');
        self::assertSame($stockBefore, $this->stockOf('DEMO-TASSE-01'), 'calculate: no stock change');
        self::assertSame($cartsBefore, $this->cartCount(), 'calculate: no cart left behind');

        // 3. Validation errors: unknown SKU, missing first name
        $invalidParams = array_merge($base, [
            'lines' => [['sku' => 'GIBTSNICHT', 'quantity' => '1']],
            'billing' => array_merge($base['billing'], ['first_name' => '']),
            'submit' => 'place',
        ]);
        $html = (string)$this->callBackend($invalidParams, 'POST')->getBody();
        self::assertStringContainsString('GIBTSNICHT', $html, 'errors: unknown SKU');
        self::assertStringContainsString('Bitte ausfüllen: Vorname', $html, 'errors: missing first name');
        self::assertSame($stockBefore, $this->stockOf('DEMO-TASSE-01'), 'errors: no stock change');

        // 4. Online payment refused (simulated test provider)
        if (isset($payments['test'])) {
            $html = (string)$this->callBackend(array_merge($base, [
                'payment_method' => $payments['test'],
                'submit' => 'place',
            ]), 'POST')->getBody();
            self::assertStringContainsString('Online-Zahlart', $html, 'online payment refused');
        }

        // 5. Place the order successfully
        $response = $this->callBackend(array_merge($base, ['submit' => 'place']), 'POST');
        $order = $this->findOrderByEmail('telefon@mailtest.wappler.systems');
        $created = (int)($order['uid'] ?? 0);

        self::assertContains($response->getStatusCode(), [302, 303], 'place: redirect status');
        self::assertStringContainsString('order=' . $created, $response->getHeaderLine('Location'), 'place: redirect to new order');
        self::assertTrue($created > 0, 'place: order created');
        self::assertSame((int)$GLOBALS['BE_USER']->user['uid'], (int)$order['created_by'], 'order: created_by');
        self::assertSame('prepayment', $order['payment_provider'], 'order: prepayment');
        self::assertSame($stockBefore - 2, $this->stockOf('DEMO-TASSE-01'), 'order: stock booked (2 pieces)');
        self::assertSame($cartsBefore, $this->cartCount(), 'place: no cart left behind');

        // 6. Show the created order
        $html = (string)$this->callBackend(['id' => (int)$order['pid'], 'action' => 'show', 'order' => $created])->getBody();
        self::assertStringContainsString('action=reorder', $html, 'order view: "Order again"');
        self::assertStringContainsString('Im Backend erfasst von', $html, 'order view: entered by');

        // 7. Reorder from the created order
        $html = (string)$this->callBackend(['id' => (int)$order['pid'], 'action' => 'reorder', 'order' => $created])->getBody();
        self::assertStringContainsString('value="DEMO-TASSE-01"', $html, 'reorder: prefilled SKU');
        self::assertStringContainsString('value="2"', $html, 'reorder: prefilled quantity');
        self::assertStringContainsString('value="Weg 1"', $html, 'reorder: prefilled address');
    }
}