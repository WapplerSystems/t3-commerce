<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Returns\Exception;

/** A return request or step that is not possible; $reason is a label key ("return.error.<reason>"). */
final class ReturnException extends \RuntimeException
{
    /** @param list<string|int> $arguments */
    public function __construct(public readonly string $reason, public readonly array $arguments = [])
    {
        parent::__construct($reason . ' ' . json_encode($arguments), 1765950101);
    }
}
