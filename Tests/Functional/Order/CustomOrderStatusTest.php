<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Order;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Backend\Module\ModuleRegistry;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use WapplerSystems\Commerce\Controller\Backend\OrderModuleController;
use WapplerSystems\Commerce\Order\OrderStatus;
use WapplerSystems\Commerce\Order\OrderStatusRepository;
use WapplerSystems\Commerce\Order\OrderWorkflow;
use WapplerSystems\Commerce\Shipping\Exception\ShipmentException;
use WapplerSystems\Commerce\Shipping\ShipmentService;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;
use WapplerSystems\Commerce\ViewHelpers\OrderStatusLabelViewHelper;

/**
 * Own order statuses (records) next to the built-in ones and "on hold": which transitions they offer, that an order
 * on hold cannot be shipped, labels in the backend module and for customers, hidden statuses.
 */
final class CustomOrderStatusTest extends CommerceTestCase
{
    /** @var list<int> */
    private array $statusUids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser();
        $dataHandler = $this->get(DataHandler::class);
        $dataHandler->start(['tx_wscommerce_domain_model_orderstatus' => [
            'NEW1' => ['pid' => 0, 'status_key' => 'warten_lieferant', 'label' => 'Warten auf Lieferant', 'frontend_label' => ''],
            'NEW2' => ['pid' => 0, 'status_key' => 'in_fertigung', 'label' => 'In Fertigung', 'frontend_label' => 'Wird gefertigt'],
        ]], []);
        $dataHandler->process_datamap();
        self::assertSame([], $dataHandler->errorLog);
        $this->statusUids = array_values(array_map('intval', $dataHandler->substNEWwithIDs));
        OrderStatus::reset();
    }

    private function module(array $parameters): string
    {
        $request = (new ServerRequest('https://shop.example.com/typo3/module/commerce/orders', 'GET'))
            ->withQueryParams($parameters)
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('module', $this->get(ModuleRegistry::class)->getModule('commerce_orders'))
            ->withAttribute('route', $this->get(Router::class)->getRoute('commerce_orders'))
            ->withAttribute('normalizedParams', NormalizedParams::createFromServerParams(['HTTPS' => 'on', 'HTTP_HOST' => 'shop.example.com', 'SCRIPT_NAME' => '/typo3/index.php']));
        $GLOBALS['TYPO3_REQUEST'] = $request;
        $response = $this->get(OrderModuleController::class)->handleRequest($request);
        self::assertInstanceOf(ResponseInterface::class, $response);
        return (string)$response->getBody();
    }

    private function label(string $value, string $mode): string
    {
        $viewHelper = new OrderStatusLabelViewHelper();
        $viewHelper->setArguments(['value' => $value, 'field' => 'status', 'mode' => $mode]);
        return (string)$viewHelper->render();
    }

    #[Test]
    public function ownStatusesJoinTheTransitions(): void
    {
        self::assertSame([], array_diff(['processing', 'on_hold', 'shipped', 'canceled', 'warten_lieferant', 'in_fertigung'], OrderStatus::next('status', 'new')));
        self::assertNotContains('shipped', OrderStatus::next('status', 'on_hold'), 'on hold must be released first');
        self::assertContains('warten_lieferant', OrderStatus::next('status', 'on_hold'));
        $next = OrderStatus::next('status', 'warten_lieferant');
        self::assertSame([], array_diff(['in_fertigung', 'processing', 'on_hold', 'shipped', 'canceled'], $next), 'own status → another own, processing, shipped');
        self::assertNotContains('warten_lieferant', $next);
    }

    #[Test]
    public function orderOnHoldIsNotShippedOwnStatusIs(): void
    {
        $order = $this->placeOrder(['DEMO-TASSE-01' => 2]);
        $uid = (int)$order['uid'];
        $item = $this->row('tx_wscommerce_order_item', ['order_uid' => $uid]);
        $workflow = $this->get(OrderWorkflow::class);
        $shipments = $this->get(ShipmentService::class);

        $workflow->changeBySystem($uid, 'status', 'on_hold', 'Adresse unklar');
        try {
            $shipments->create($uid, [(int)$item['uid'] => 1], '', '', '', false, null);
            self::fail('shipment of an order on hold');
        } catch (ShipmentException $e) {
            self::assertSame('status', $e->reason);
        }

        $workflow->changeBySystem($uid, 'status', 'warten_lieferant', 'test');
        $shipments->create($uid, [(int)$item['uid'] => (int)$item['quantity']], '', '', '', false, null);
        self::assertSame('shipped', $this->row('tx_wscommerce_order', ['uid' => $uid])['status'], 'shipping everything from an own status');
    }

    #[Test]
    public function backendModuleShowsOwnStatuses(): void
    {
        $order = $this->placeOrder(['DEMO-TASSE-01' => 1]);
        $this->get(OrderWorkflow::class)->changeBySystem((int)$order['uid'], 'status', 'warten_lieferant', 'test');
        $html = $this->module(['id' => (int)$order['pid'], 'action' => 'show', 'order' => (int)$order['uid']]);
        self::assertStringContainsString('Warten auf Lieferant', $html, 'badge with the own label');
        self::assertStringContainsString('>In Fertigung<', $html, 'next steps with labels');
        self::assertStringContainsString('badge-notice', $html);
        $html = $this->module(['id' => (int)$order['pid']]);
        self::assertStringContainsString('value="warten_lieferant"', $html, 'list filter offers own statuses');
        self::assertStringContainsString('value="on_hold"', $html);
    }

    #[Test]
    public function customerLabels(): void
    {
        $internal = $this->label('warten_lieferant', 'customer');
        self::assertNotSame('', $internal);
        self::assertNotSame('Warten auf Lieferant', $internal, 'an internal step shows the "processing" label to customers');
        self::assertSame('Wird gefertigt', $this->label('in_fertigung', 'customer'), 'own customer label');
        self::assertNotSame('on_hold', $this->label('on_hold', 'backend'));
    }

    #[Test]
    public function hiddenStatusIsNotOfferedButStillKnown(): void
    {
        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_orderstatus')
            ->update('tx_wscommerce_domain_model_orderstatus', ['hidden' => 1], ['uid' => $this->statusUids[1]]);
        $repository = new OrderStatusRepository($this->getConnectionPool());
        self::assertNotContains('in_fertigung', $repository->keys());
        self::assertSame('In Fertigung', $repository->find('in_fertigung')['label']);
    }
}
