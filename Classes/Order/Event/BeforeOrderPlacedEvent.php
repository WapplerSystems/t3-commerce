<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Order\Event;

use WapplerSystems\Commerce\Checkout\CheckoutData;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Checkout\CheckoutSummary;

/**
 * Before the order transaction starts: the last chance to refuse (credit check, ERP stock, blocked customer) or to add
 * values of own columns of tx_wscommerce_order. A refused order writes nothing; the customer sees the reason on the
 * checkout page (translated with the given key below "checkout.error.cart.", or the text as it is).
 */
final class BeforeOrderPlacedEvent
{
    private ?string $refusal = null;
    /** @var list<string|int> */
    private array $refusalArguments = [];
    /** @var array<string, mixed> */
    private array $additionalFields = [];
    /** @var array<int, array<string, mixed>> cart line uid => own columns of tx_wscommerce_order_item */
    private array $additionalItemFields = [];

    public function __construct(
        public readonly CheckoutData $data,
        public readonly CheckoutSummary $summary,
        public readonly CheckoutSettings $settings,
        public readonly string $site,
        public readonly int $feUser,
    ) {}

    /** @param list<string|int> $arguments */
    public function refuse(string $reason, array $arguments = []): void
    {
        $this->refusal = $reason;
        $this->refusalArguments = $arguments;
    }

    public function getRefusal(): ?string
    {
        return $this->refusal;
    }

    /** @return list<string|int> */
    public function getRefusalArguments(): array
    {
        return $this->refusalArguments;
    }

    /** Values for own columns of the order table; the extension's own fields cannot be overwritten this way. */
    public function addFields(array $fields): void
    {
        $this->additionalFields = array_replace($this->additionalFields, $fields);
    }

    /** @return array<string, mixed> */
    public function getAdditionalFields(): array
    {
        return $this->additionalFields;
    }

    /**
     * Values for own columns of the order item table, per cart line ($summary->cart->lines[*]->uid), e.g. an ERP
     * article key or the list price the partner discount was taken from. The shop's own columns cannot be overwritten.
     *
     * @param array<string, mixed> $fields
     */
    public function addItemFields(int $cartLineUid, array $fields): void
    {
        $this->additionalItemFields[$cartLineUid] = array_replace($this->additionalItemFields[$cartLineUid] ?? [], $fields);
    }

    /** @return array<string, mixed> */
    public function getAdditionalItemFields(int $cartLineUid): array
    {
        return $this->additionalItemFields[$cartLineUid] ?? [];
    }
}
