<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use WapplerSystems\Commerce\Order\Exception\OrderTransitionException;
use WapplerSystems\Commerce\Order\OrderWorkflow;
use WapplerSystems\Commerce\Refund\CreditMemoRepository;

/**
 * What a provider reports about money going back on a sale (RefundNotice from a webhook):
 *
 * - a refund of the shop that was pending (credit memo with online refund): the refund row and the credit memo get
 *   the final result; a failed one is noted in the order history – the money did not go back.
 * - a refund made in the provider's account, or a reversal (chargeback): the shop knew nothing of it. It gets a
 *   refund row (so the online refunds of a later credit memo cannot exceed what is left) and a note in the order
 *   history; no credit memo is created – that stays the merchant's decision. Fully refunded → payment status
 *   "refunded".
 *
 * A refund of the shop can be reported before the credit memo that writes its row is committed (the refund is
 * requested inside that database transaction). Within RETRY_WINDOW the event is then handed back to the provider
 * for a later delivery instead of being taken as a refund from outside.
 */
final readonly class RefundNoticeHandler
{
    public const RETRY_WINDOW = 900;

    public function __construct(
        private PaymentTransactionRepository $transactions,
        private CreditMemoRepository $memos,
        private OrderWorkflow $workflow,
        private PaymentProviderRegistry $providers,
        private LanguageServiceFactory $languages,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param array<string, mixed> $sale the sale transaction the notice belongs to
     * @return bool false: deliver again later (the shop's own refund row is not there yet)
     */
    public function apply(array $sale, RefundNotice $notice, int $now): bool
    {
        $orderUid = (int)$sale['order_uid'];
        $provider = $this->label((string)$sale['provider']);
        $refund = $this->transactions->findRefundByReference((string)$sale['provider'], $notice->reference);

        if ($refund !== null) {
            if ($refund['status'] !== 'pending' || $notice->status === 'pending') {
                return true; // known and already final, or nothing new
            }
            $error = $notice->status === 'failed' ? $provider . ': refund failed' : '';
            if (!$this->transactions->finish((int)$refund['uid'], $notice->status, $error, $now)) {
                return true; // a parallel delivery was faster
            }
            $this->memos->finishPendingRefund($notice->reference, $notice->status);
            $this->workflow->note($orderUid, $notice->status === 'refunded'
                ? sprintf('Online refund %s of %s %s completed (%s).', $notice->reference, $notice->amount, $notice->currency, $provider)
                : sprintf('Online refund %s of %s %s FAILED (%s) – the money did not go back. Pay it back by hand.', $notice->reference, $notice->amount, $notice->currency, $provider));
            if ($notice->status === 'failed') {
                $this->logger->warning('Order {order}: pending online refund {reference} failed at {provider}', ['order' => $orderUid, 'reference' => $notice->reference, 'provider' => $provider]);
            }
            $this->markFullyRefunded($sale, $provider);
            return true;
        }

        if ($notice->startedByShop() && !$notice->reversal && $notice->createdAt > $now - self::RETRY_WINDOW) {
            return false;
        }

        $what = match (true) {
            $notice->reversal => sprintf('Payment reversed by %s (chargeback): %s %s (%s). Check the case in the %s account.', $provider, $notice->amount, $notice->currency, $notice->reference, $provider),
            $notice->startedByShop() => sprintf('Refund %s of %s %s reported by %s, started by the shop (%s), but no credit memo has it – check the credit memos.', $notice->reference, $notice->amount, $notice->currency, $provider, $notice->requestId),
            default => sprintf('Refund of %s %s made in the %s account (%s) – there is no credit memo for it in the shop. Create one without online refund if the invoice must be corrected.', $notice->amount, $notice->currency, $provider, $notice->reference),
        };
        if ($notice->status === 'failed') {
            $this->workflow->note($orderUid, '(failed) ' . $what);
            return true;
        }
        if ($notice->currency !== '' && strcasecmp($notice->currency, (string)$sale['currency']) !== 0) {
            $what .= sprintf(' Currency differs from the payment (%s).', $sale['currency']);
        }
        $this->transactions->createRefund(
            $sale,
            $notice->amount,
            $notice->status,
            $notice->reference,
            $notice->reversal ? 'reversal' : 'refund outside the shop',
            json_encode(['reversal' => $notice->reversal, 'requestId' => $notice->requestId]) ?: '',
            $now
        );
        $this->workflow->note($orderUid, $notice->status === 'pending' ? '(pending) ' . $what : $what);
        $this->logger->warning('Order {order}: {provider} reported money back the shop did not start: {what}', ['order' => $orderUid, 'provider' => $provider, 'what' => $what]);
        if ($notice->status === 'refunded') {
            $this->markFullyRefunded($sale, $provider);
        }
        return true;
    }

    /** Everything paid went back → payment status "refunded" (skipped when the order is not "paid" any more). */
    private function markFullyRefunded(array $sale, string $provider): void
    {
        $refunded = $this->transactions->refundedAmount((int)$sale['uid']);
        if (bccomp($refunded, bcadd((string)$sale['amount'], '0', 2), 2) < 0) {
            return;
        }
        try {
            $this->workflow->changeBySystem((int)$sale['order_uid'], 'payment_status', 'refunded', sprintf('Fully refunded (reported by %s)', $provider), false, 'paid');
        } catch (OrderTransitionException) {
            // already refunded (credit memo) or not paid
        }
    }

    /** Name of the provider for the history (labels may be LLL references; webhooks run without backend user). */
    private function label(string $provider): string
    {
        $label = $this->providers->has($provider) ? $this->providers->get($provider)->getLabel() : $provider;
        if (str_starts_with($label, 'LLL:')) {
            $label = $this->languages->create('default')->sL($label);
        }
        return $label !== '' ? $label : $provider;
    }
}
