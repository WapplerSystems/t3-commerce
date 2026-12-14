<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Backend;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Backend\Module\ModuleRegistry;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use WapplerSystems\Commerce\Controller\Backend\OrderModuleController;
use WapplerSystems\Commerce\Order\OrderRepository;
use WapplerSystems\Commerce\Order\OrderWorkflow;
use WapplerSystems\Commerce\Returns\ReturnService;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Customer requests in the order module: quote requests (list, mark answered), withdrawals (assign to an order,
 * processed), returns (approve, reject with answer, complete with credit memo – once).
 */
final class OrderModuleRequestsTest extends CommerceTestCase
{
    protected function siteSettings(): array
    {
        return ['returns' => ['enabled' => true, 'days' => 30], 'withdrawal' => ['enabled' => true, 'days' => 14], 'quotes' => ['enabled' => true]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser('de');
    }

    private function call(array $params, string $method = 'GET'): string
    {
        $request = (new ServerRequest('https://shop.example.com/typo3/module/commerce/orders', $method))
            ->withQueryParams($method === 'GET' ? $params : ['id' => $params['id']])
            ->withParsedBody($method === 'POST' ? $params : null)
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('module', $this->get(ModuleRegistry::class)->getModule('commerce_orders'))
            ->withAttribute('route', $this->get(Router::class)->getRoute('commerce_orders'))
            ->withAttribute('normalizedParams', NormalizedParams::createFromServerParams(['HTTPS' => 'on', 'HTTP_HOST' => 'shop.example.com', 'SCRIPT_NAME' => '/typo3/index.php']));
        $GLOBALS['TYPO3_REQUEST'] = $request;
        $response = $this->get(OrderModuleController::class)->handleRequest($request);
        self::assertInstanceOf(ResponseInterface::class, $response);
        return (string)$response->getBody();
    }

    private function field(string $table, int $uid, string $field): string
    {
        return (string)$this->row($table, ['uid' => $uid])[$field];
    }

    #[Test]
    public function quoteRequestsAreListedAndMarkedAnswered(): void
    {
        $pid = (int)$this->placeOrder(['DEMO-TASSE-01' => 1])['pid'];
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_quote');
        $connection->insert('tx_wscommerce_quote', ['crdate' => time(), 'number' => 'QT-1', 'site' => self::SITE, 'status' => 'new', 'name' => 'Erika', 'email' => 'quote@example.org',
            'items' => json_encode([['sku' => 'X-1', 'title' => 'Teil', 'quantity' => 3]]), 'comment' => 'Bitte bis Freitag']);
        $quote = (int)$connection->lastInsertId();

        $html = $this->call(['id' => $pid]);
        self::assertStringContainsString('action=quotes', $html, 'list: quotes button');
        self::assertStringContainsString('badge-warning', $html, 'with badge for new requests');
        $html = $this->call(['id' => $pid, 'action' => 'quotes']);
        foreach (['QT-1', 'X-1', 'Bitte bis Freitag', 'value="quoteAnswered"'] as $text) {
            self::assertStringContainsString($text, $html);
        }
        $this->call(['id' => $pid, 'action' => 'quoteAnswered', 'quote' => $quote], 'POST');
        self::assertSame('answered', $this->field('tx_wscommerce_quote', $quote, 'status'));
        $html = $this->call(['id' => $pid, 'action' => 'quotes', 'status' => 'answered']);
        self::assertStringContainsString('QT-1', $html, 'answered tab lists it');
        self::assertStringNotContainsString('value="quoteAnswered"', $html);
    }

    #[Test]
    public function withdrawalIsAssignedToItsOrder(): void
    {
        $order = $this->placeOrder(['DEMO-TASSE-01' => 1]);
        $pid = (int)$order['pid'];
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_withdrawal');
        $connection->insert('tx_wscommerce_withdrawal', ['received_at' => time(), 'site' => self::SITE, 'order_number' => 'FALSCH-1', 'name' => 'Max Test', 'email' => 'w@example.org', 'statement' => '', 'status' => 'received']);
        $withdrawal = (int)$connection->lastInsertId();

        $html = $this->call(['id' => $pid]);
        self::assertStringContainsString('FALSCH-1', $html, 'unmatched withdrawal shown');
        self::assertStringContainsString('callout-warning', $html);
        $this->call(['id' => $pid, 'action' => 'withdrawalProcessed', 'withdrawal' => $withdrawal, 'assign' => 'GIBTSNICHT'], 'POST');
        self::assertSame('received', $this->field('tx_wscommerce_withdrawal', $withdrawal, 'status'), 'unknown order number refused');
        $this->call(['id' => $pid, 'action' => 'withdrawalProcessed', 'withdrawal' => $withdrawal, 'assign' => $order['order_number']], 'POST');
        self::assertSame(['processed', (int)$order['uid']], [$this->field('tx_wscommerce_withdrawal', $withdrawal, 'status'), (int)$this->field('tx_wscommerce_withdrawal', $withdrawal, 'order_uid')]);
        $html = $this->call(['id' => $pid, 'action' => 'show', 'order' => (int)$order['uid']]);
        self::assertStringContainsString('wsc-withdrawals', $html);
        self::assertStringContainsString('badge-success', $html, 'processed');

        $connection->update('tx_wscommerce_withdrawal', ['status' => 'received'], ['uid' => $withdrawal]);
        self::assertStringContainsString('badge-danger', $this->call(['id' => $pid]), 'list badge for an open withdrawal');
        self::assertStringContainsString('value="withdrawalProcessed"', $this->call(['id' => $pid, 'action' => 'show', 'order' => (int)$order['uid']]), 'open: button');
    }

    #[Test]
    public function returnsAreApprovedRejectedAndCompletedOnce(): void
    {
        $order = $this->placeOrder(['DEMO-TASSE-01' => 2, 'DEMO-FILTER-04' => 1]);
        $uid = (int)$order['uid'];
        $pid = (int)$order['pid'];
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order');
        $connection->update('tx_wscommerce_order', ['fe_user' => 4711], ['uid' => $uid]);
        $workflow = $this->get(OrderWorkflow::class);
        $workflow->changeBySystem($uid, 'payment_status', 'paid', 'test');
        $workflow->changeBySystem($uid, 'status', 'shipped', 'test');
        $service = $this->get(ReturnService::class);
        $returnable = $service->returnable($this->get(OrderRepository::class)->findByUid($uid), $this->site());
        self::assertTrue($returnable['allowed']);
        $item = array_key_first($returnable['items']);
        $damaged = $service->request($uid, 4711, $this->site(), [$item => 1], 'damaged', 'Naht offen');
        $double = $service->request($uid, 4711, $this->site(), [$item => 1], 'other', '');

        $html = $this->call(['id' => $pid, 'action' => 'show', 'order' => $uid]);
        foreach ([$damaged['number'], 'Naht offen', 'value="approve"', 'value="reject"'] as $text) {
            self::assertStringContainsString($text, $html);
        }
        $list = $this->call(['id' => $pid, 'returns' => '1']);
        self::assertStringContainsString($order['order_number'], $list, 'filter: orders with open returns');
        self::assertStringContainsString('2 offene Retoure', $list);

        $this->call(['id' => $pid, 'action' => 'returnStep', 'step' => 'reject', 'order' => $uid, 'return' => $double['uid'], 'answer' => ''], 'POST');
        self::assertSame('requested', $this->field('tx_wscommerce_return', (int)$double['uid'], 'status'), 'reject without answer refused');
        $this->call(['id' => $pid, 'action' => 'returnStep', 'step' => 'reject', 'order' => $uid, 'return' => $double['uid'], 'answer' => 'Doppelt angemeldet', 'notify' => '1'], 'POST');
        self::assertSame('rejected', $this->field('tx_wscommerce_return', (int)$double['uid'], 'status'));
        $this->call(['id' => $pid, 'action' => 'returnStep', 'step' => 'approve', 'order' => $uid, 'return' => $damaged['uid'], 'answer' => 'Bitte ans Lager', 'notify' => '1'], 'POST');
        self::assertSame('approved', $this->field('tx_wscommerce_return', (int)$damaged['uid'], 'status'));
        $this->call(['id' => $pid, 'action' => 'returnStep', 'step' => 'complete', 'order' => $uid, 'return' => $damaged['uid'], 'restock' => '1', 'shipping' => '0', 'notify' => '1'], 'POST');
        $done = $this->row('tx_wscommerce_return', ['uid' => (int)$damaged['uid']]);
        self::assertSame('completed', $done['status']);
        self::assertGreaterThan(0, (int)$done['creditmemo_uid'], 'with credit memo');
        $this->call(['id' => $pid, 'action' => 'returnStep', 'step' => 'complete', 'order' => $uid, 'return' => $damaged['uid'], 'restock' => '1'], 'POST');
        self::assertSame(1, $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_creditmemo')->count('*', 'tx_wscommerce_creditmemo', ['order_uid' => $uid]), 'a second complete creates no second credit memo');
    }
}
