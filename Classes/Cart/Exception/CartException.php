<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Cart\Exception;

/**
 * Something the customer has to fix (choose a variant, fewer pieces, fill a required option). $reason is the
 * translation key below "cart.error." in locallang.xlf, $arguments its sprintf arguments.
 */
final class CartException extends \RuntimeException
{
    /** @param list<string|int> $arguments */
    public function __construct(public readonly string $reason, public readonly array $arguments = [], ?\Throwable $previous = null)
    {
        parent::__construct(sprintf('Cart: %s %s', $reason, json_encode($arguments, JSON_UNESCAPED_UNICODE)), 1765400001, $previous);
    }
}
