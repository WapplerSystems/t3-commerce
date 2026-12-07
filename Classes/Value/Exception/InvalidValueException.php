<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Value\Exception;

use WapplerSystems\Commerce\Attribute\AttributeDefinition;

/**
 * One value does not fit its attribute. $reason is a stable key (too_long, not_numeric, unknown_option, ...)
 * for translated form messages; the message text is for logs and developers.
 */
final class InvalidValueException extends \InvalidArgumentException
{
    public function __construct(
        public readonly string $attributeCode,
        public readonly string $reason,
        string $message,
    ) {
        parent::__construct(sprintf('Attribute "%s": %s', $attributeCode, $message), 1765100003);
    }

    public static function create(AttributeDefinition $attribute, string $reason, string $message): self
    {
        return new self($attribute->code, $reason, $message);
    }
}
