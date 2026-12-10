<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Order\Exception;

/** A status change that is not allowed (wrong transition, no permission, order changed meanwhile). $reason = label key. */
final class OrderTransitionException extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $reason, 1765600001);
    }
}
