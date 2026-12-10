<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Refund\Exception;

/** A credit memo that cannot be created; $reason is a label key ("refund.error.<reason>"). */
final class RefundException extends \RuntimeException
{
    /** @param list<string|int> $arguments */
    public function __construct(public readonly string $reason, public readonly array $arguments = [])
    {
        parent::__construct($reason . ' ' . json_encode($arguments), 1765950001);
    }
}
