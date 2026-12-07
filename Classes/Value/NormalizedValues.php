<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Value;

use WapplerSystems\Commerce\Value\Exception\InvalidValueException;

/** Result of ValueRepository::normalize(): valid values in storage form plus the errors of the invalid ones. */
final readonly class NormalizedValues
{
    /**
     * @param array<int, string|int|list<int>|null> $values attribute uid => storage form (null / [] = remove)
     * @param array<string, InvalidValueException> $errors attribute code (or given key) => error
     */
    public function __construct(
        public array $values,
        public array $errors,
    ) {}
}
