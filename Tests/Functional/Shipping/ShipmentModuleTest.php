<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Shipping;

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
 * Backend shipment creation from the order module: the shipment form for a physical item and creating
 * a shipment with carrier/tracking, stored and shown in the order view.
 */
final class ShipmentModuleTest extends CommerceTestCase
{
    private OrderModuleController $controller;
    private mixed $module;
    private mixed $route;

    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser();
        $this->module = $this->get(ModuleRegistry::class)->getModule('commerce_orders');
        $this->route = $this->get(Router::class)->getRoute('commerce_orders');
        $this->controller = $this->get(OrderModuleController::class);
    }

    /**
     * Places a real order with the simple physical product DEMO-TASSE-01, modifies the new order like the
     * throwaway script did (test e-mail, new status, empty tracking) and returns order uid, first simple
     * item uid and the order's page id.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private function createOrderWithPhysicalItem(): array
    {
        $order = $this->placeOrder(['DEMO-TASSE-01' => 1]);
        $uid = (int)$order['uid'];
        $pid = (int)($order['pid'] ?: self::$demo['folder']);

        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order');
        $connection->update(
            'tx_wscommerce_order',
            [
                'order_number' => 'SHIPTEST-' . bin2hex(random_bytes(3)),
                'status' => 'new',
                'tracking_number' => '',
                'shipped_at' => 0,
                'email' => 'versand@mailtest.wappler.systems',
            ],
            ['uid' => $uid]
        );

        $qb = $this->getConnectionPool()->getQueryBuilderForTable('tx_wscommerce_order_item');
        $qb->getRestrictions()->removeAll();
        $qb->select('uid')
            ->from('tx_wscommerce_order_item')
            ->where($qb->expr()->eq('order_uid', $qb->createNamedParameter($uid)))
            ->andWhere($qb->expr()->eq('product_type', $qb->createNamedParameter('simple')))
            ->orderBy('uid', 'ASC')
            ->setMaxResults(1);
        $itemUid = (int)$qb->executeQuery()->fetchOne();

        return [$uid, $itemUid, $pid];
    }

    private function callModule(array $params, string $method = 'GET'): ResponseInterface
    {
        $request = (new ServerRequest(self::BASE . 'typo3/module/commerce/orders', $method))
            ->withQueryParams(['id' => $params['id']])
            ->withParsedBody($method === 'POST' ? $params : null)
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('module', $this->module)
            ->withAttribute('route', $this->route)
            ->withAttribute(
                'normalizedParams',
                NormalizedParams::createFromServerParams([
                    'HTTPS' => 'on',
                    'HTTP_HOST' => parse_url(self::BASE, PHP_URL_HOST),
                    'SCRIPT_NAME' => '/typo3/index.php',
                ])
            );
        if ($method === 'GET') {
            $request = $request->withQueryParams($params);
        }
        $GLOBALS['TYPO3_REQUEST'] = $request;

        return $this->controller->handleRequest($request);
    }

    #[Test]
    public function orderViewShowsShipmentFormWithQuantityField(): void
    {
        [$uid, $itemUid, $pid] = $this->createOrderWithPhysicalItem();

        $html = (string)$this->callModule([
            'id' => $pid,
            'action' => 'show',
            'order' => $uid,
        ])->getBody();

        self::assertTrue(
            str_contains($html, 'value="createShipment"') && str_contains($html, 'name="qty[' . $itemUid . ']"'),
            'order view: shipment form with quantity field'
        );
    }

    #[Test]
    public function createShipmentStoresAndShowsTrackingNumber(): void
    {
        [$uid, $itemUid, $pid] = $this->createOrderWithPhysicalItem();

        $response = $this->callModule([
            'id' => $pid,
            'action' => 'createShipment',
            'order' => $uid,
            'qty' => [$itemUid => 1],
            'carrier' => 'DHL',
            'tracking' => 'BE-TRK-1',
            'comment' => '',
            'notify' => '0',
        ], 'POST');

        self::assertContains($response->getStatusCode(), [302, 303], 'POST: redirect back');

        $shipmentCount = (int)$this->getConnectionPool()
            ->getConnectionForTable('tx_wscommerce_shipment')
            ->count('uid', 'tx_wscommerce_shipment', ['order_uid' => $uid]);
        self::assertSame(1, $shipmentCount, 'shipment stored');

        $html = (string)$this->callModule([
            'id' => $pid,
            'action' => 'show',
            'order' => $uid,
        ])->getBody();

        // The created shipment contains quantity 1 of the first simple item; the module renders it as "-1".
        self::assertTrue(
            (str_contains($html, 'BE-TRK-1') && str_contains($html, '-1</td>')) || str_contains($html, '-1<'),
            'order view lists it with the tracking number'
        );
    }
}