<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class PaymentProviderRegistry
{
    /** @var array<string, PaymentProviderInterface> */
    private array $providers = [];

    /** @param iterable<PaymentProviderInterface> $providers */
    public function __construct(#[AutowireIterator(PaymentProviderInterface::TAG)] iterable $providers)
    {
        foreach ($providers as $provider) {
            $this->providers[$provider->getIdentifier()] = $provider;
        }
    }

    public function has(string $identifier): bool
    {
        return isset($this->providers[$identifier]);
    }

    /** @return array<string, PaymentProviderInterface> */
    public function all(): array
    {
        return $this->providers;
    }

    public function get(string $identifier): PaymentProviderInterface
    {
        return $this->providers[$identifier] ?? throw new \InvalidArgumentException(sprintf('Unknown payment provider "%s"', $identifier), 1765500001);
    }
}
