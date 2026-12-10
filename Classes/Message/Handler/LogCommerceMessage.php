<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Message\Handler;

use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use WapplerSystems\Commerce\Message\CommerceMessage;

/**
 * Default handler of every shop message: logs it (debug). Without it, the bus would fail for shops without own
 * handlers; project handlers (ERP, warehouse, accounting) run next to it.
 */
#[AsMessageHandler]
final readonly class LogCommerceMessage
{
    public function __construct(private LoggerInterface $logger) {}

    public function __invoke(CommerceMessage $message): void
    {
        $this->logger->debug('Commerce message {type}', ['type' => $message::class, 'data' => get_object_vars($message)]);
    }
}
