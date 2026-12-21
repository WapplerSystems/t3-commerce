<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment;

use Psr\Http\Message\ServerRequestInterface;

/**
 * An online provider whose webhook only names the payment (Mollie: "id=tr_…", no status, no signature). The provider
 * reads the payment at its API and reports everything it finds – the payment status and every refund and chargeback –
 * as notifications; those seen before are skipped by their event id, so one webhook call can carry several changes
 * without losing any.
 */
interface WebhookStatesProviderInterface extends OnlinePaymentProviderInterface
{
    /**
     * @return list<WebhookNotification> empty if the call is not meant for a payment of ours; an exception if the API
     *         could not be asked (the provider delivers again)
     */
    public function parseWebhookStates(ServerRequestInterface $request): array;
}
