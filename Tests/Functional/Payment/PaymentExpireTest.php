<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Payment;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Tester\CommandTester;
use WapplerSystems\Commerce\Command\PaymentExpireCommand;
use WapplerSystems\Commerce\Payment\Provider\TestProvider;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * wscommerce:payment:expire asks the provider before it cancels: an order paid meanwhile (lost webhook) becomes paid,
 * one whose payment is on its way (SEPA debit) is kept, an abandoned one is canceled.
 */
final class PaymentExpireTest extends CommerceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['ws_commerce']['testPaymentProvider'] = true;
    }

    /** An online order of the test provider, placed two days ago, whose payment has the given state at the provider. */
    private function oldOrder(string $state): int
    {
        $uid = (int)$this->placeOrder(['DEMO-TASSE-01' => 1], 'CH', 'Paket Economy', 'Online-Zahlung (Test)')['uid'];
        $pool = $this->getConnectionPool();
        $pool->getConnectionForTable('tx_wscommerce_order')->update('tx_wscommerce_order', ['payment_provider' => 'test', 'crdate' => time() - 2 * 86400], ['uid' => $uid]);
        $sale = $this->row('tx_wscommerce_payment_transaction', ['order_uid' => $uid, 'transaction_type' => 'sale']);
        self::assertSame('pending', $sale['status'], 'precondition: the sale of an unpaid online order is pending');
        $this->get(TestProvider::class)->setState($sale, $state);
        return $uid;
    }

    #[Test]
    public function asksTheProviderBeforeCanceling(): void
    {
        $paid = $this->oldOrder('paid');
        $processing = $this->oldOrder('processing');
        $abandoned = $this->oldOrder('open');

        $tester = new CommandTester($this->get(PaymentExpireCommand::class));
        $tester->execute([]);
        self::assertSame(0, $tester->getStatusCode());

        $order = fn(int $uid): array => $this->row('tx_wscommerce_order', ['uid' => $uid]);
        self::assertSame(['paid', 'new'], [$order($paid)['payment_status'], $order($paid)['status']], 'paid at the provider, webhook lost → paid, not canceled');
        self::assertSame(['pending', 'new'], [$order($processing)['payment_status'], $order($processing)['status']], 'payment on its way → kept as it is');
        self::assertSame('canceled', $order($abandoned)['status'], 'nothing at the provider → canceled');
        self::assertStringContainsString('1 order(s) canceled', $tester->getDisplay());
    }
}
