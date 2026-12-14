<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Order;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use WapplerSystems\Commerce\Order\Exception\OrderTransitionException;
use WapplerSystems\Commerce\Order\OrderRepository;
use WapplerSystems\Commerce\Order\OrderStatus;
use WapplerSystems\Commerce\Order\OrderWorkflow;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Status and payment status changes: allowed transitions, optimistic check against the value the editor saw,
 * permissions, history, stock back on cancellation, system changes (payment providers, scheduler).
 */
final class OrderWorkflowTest extends CommerceTestCase
{
    private OrderWorkflow $workflow;

    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser();
        $this->workflow = $this->get(OrderWorkflow::class);
    }

    private function reason(callable $change): ?string
    {
        try {
            $change();
            return null;
        } catch (OrderTransitionException $e) {
            return $e->reason;
        }
    }

    private function stock(string $sku): int
    {
        return (int)$this->row('tx_wscommerce_domain_model_product', ['uid' => $this->productUid($sku)])['stock'];
    }

    #[Test]
    public function transitionRules(): void
    {
        self::assertTrue(OrderStatus::isAllowed('status', 'new', 'shipped'));
        self::assertFalse(OrderStatus::isAllowed('status', 'shipped', 'canceled'));
        self::assertSame([], OrderStatus::next('payment_status', 'refunded'), 'refunded is final');
        self::assertSame([], OrderStatus::next('status', 'canceled'), 'canceled is final');
    }

    #[Test]
    public function fullLifecycleWithMailsAndHistory(): void
    {
        $uid = (int)$this->placeOrder(['DEMO-TASSE-01' => 1], 'DE', 'Paket international')['uid'];
        $user = $GLOBALS['BE_USER'];
        $order = $this->get(OrderRepository::class)->findByUid($uid);
        self::assertSame(['new', 'pending'], [$order['status'], $order['payment_status']]);
        self::assertSame('not_allowed', $this->reason(fn() => $this->workflow->change($uid, 'status', 'completed', $user)));
        self::assertSame('not_allowed', $this->reason(fn() => $this->workflow->change($uid, 'email', 'x', $user)), 'only status fields');
        self::assertSame('changed_meanwhile', $this->reason(fn() => $this->workflow->change($uid, 'payment_status', 'paid', $user, '', false, '', 'paid')), 'the editor saw another value');

        $result = $this->workflow->change($uid, 'payment_status', 'paid', $user, 'Zahlung per Bank', true, '', 'pending');
        self::assertSame(['paid', true, null], [$result['order']['payment_status'], $result['order']['paid_at'] > 0, $result['mailError']]);
        $this->workflow->change($uid, 'status', 'processing', $user, '', false, '', 'new');
        $result = $this->workflow->change($uid, 'status', 'shipped', $user, 'Danke für Ihre Geduld & bis bald', true, 'PN-123 456', 'processing');
        self::assertSame(['shipped', 'PN-123 456', true], [$result['order']['status'], $result['order']['tracking_number'], $result['order']['shipped_at'] > 0]);
        self::assertSame('not_allowed', $this->reason(fn() => $this->workflow->change($uid, 'status', 'canceled', $user)), 'shipped cannot be canceled');
        $this->workflow->change($uid, 'status', 'completed', $user);

        self::assertSame(
            ['status:shipped>completed:0', 'status:processing>shipped:1', 'status:new>processing:0', 'payment_status:pending>paid:1'],
            array_map(static fn(array $h) => $h['field'] . ':' . $h['old_value'] . '>' . $h['new_value'] . ':' . $h['notified'], $this->workflow->findHistory($uid)),
            'history newest first, with "customer notified"'
        );
    }

    #[Test]
    public function cancellationGivesTheStockBack(): void
    {
        $before = $this->stock('DEMO-TASSE-01');
        $uid = (int)$this->placeOrder(['DEMO-TASSE-01' => 3])['uid'];
        self::assertSame($before - 3, $this->stock('DEMO-TASSE-01'));
        $result = $this->workflow->change($uid, 'status', 'canceled', $GLOBALS['BE_USER'], '', true, '', 'new');
        self::assertSame(['canceled', true], [$result['order']['status'], $result['order']['canceled_at'] > 0]);
        self::assertSame($before, $this->stock('DEMO-TASSE-01'));
    }

    #[Test]
    public function editorWithoutModifyPermissionMayNotChange(): void
    {
        $order = $this->placeOrder(['DEMO-TASSE-01' => 1]);
        $connection = $this->getConnectionPool()->getConnectionForTable('be_users');
        $connection->insert('be_users', ['username' => 'editor', 'password' => 'x', 'admin' => 0, 'pid' => 0]);
        $editor = new BackendUserAuthentication();
        $editor->setBeUserByUid((int)$connection->lastInsertId());
        $editor->fetchGroupData();
        $editor->workspace = 0;
        self::assertSame('no_access', $this->reason(fn() => $this->workflow->change((int)$order['uid'], 'status', 'processing', $editor)));
        self::assertFalse($this->workflow->canChange($order, $editor));
        self::assertTrue($this->workflow->canChange($order, $GLOBALS['BE_USER']));
    }

    #[Test]
    public function systemChangesFollowTheSameRules(): void
    {
        $uid = (int)$this->placeOrder(['DEMO-TASSE-01' => 1])['uid'];
        $result = $this->workflow->changeBySystem($uid, 'payment_status', 'paid', 'Online payment paid (test)');
        self::assertSame(['paid', true], [$result['order']['payment_status'], $result['order']['paid_at'] > 0]);
        self::assertSame([[0, 'Online payment paid (test)']], array_map(static fn(array $h) => [(int)$h['be_user'], $h['comment']], $this->workflow->findHistory($uid)), 'history without user, source as comment');
        self::assertSame('not_allowed', $this->reason(fn() => $this->workflow->changeBySystem($uid, 'payment_status', 'pending', 'x')));
        self::assertSame('changed_meanwhile', $this->reason(fn() => $this->workflow->changeBySystem($uid, 'status', 'canceled', 'x', false, 'processing')));
    }
}
