<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Value\Exception;

/** All invalid values of one save() call, so a form can show every error at once. Nothing was written. */
final class ValueValidationFailedException extends \InvalidArgumentException
{
    /** @param array<string, InvalidValueException> $errors keyed by attribute code (or the given key if unknown) */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(
            'Invalid attribute values: ' . implode('; ', array_map(static fn(\Throwable $e) => $e->getMessage(), $errors)),
            1765100004
        );
    }
}
