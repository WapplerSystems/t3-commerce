<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Checkout\Event;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Checkout values the customer may not change, e.g. the billing address of a B2B account kept in an ERP or an
 * identity provider. The fields are shown read-only (a select only offers the locked option), and the server takes
 * the locked value whatever is submitted – for the review page, the validation and the order.
 * Identifiers are those of the checkout form (billing_company, billing_street, billing_country, email …).
 */
final class CollectLockedCheckoutValuesEvent
{
    /** @var array<string, string> */
    private array $values = [];

    public function __construct(
        public readonly ServerRequestInterface $request,
        /** fe_users uid, 0 = guest */
        public readonly int $feUser,
    ) {}

    public function lock(string $identifier, string $value): void
    {
        $this->values[$identifier] = $value;
    }

    public function unlock(string $identifier): void
    {
        unset($this->values[$identifier]);
    }

    /** @return array<string, string> identifier => value */
    public function getValues(): array
    {
        return $this->values;
    }
}
