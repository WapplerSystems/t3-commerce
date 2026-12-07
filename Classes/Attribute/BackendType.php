<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Attribute;

/**
 * Storage type of an attribute value. Each type has exactly one fixed value table (ext_tables.sql).
 * The backend type is derived from the attribute's frontend_input, it is not stored separately.
 */
enum BackendType: string
{
    case Varchar = 'varchar';
    case Int = 'int';
    case Decimal = 'decimal';
    case Text = 'text';
    case Datetime = 'datetime';
    case Option = 'option';

    public static function fromFrontendInput(string $frontendInput): self
    {
        return match ($frontendInput) {
            'text' => self::Varchar,
            'textarea' => self::Text,
            'number', 'boolean' => self::Int,
            'decimal' => self::Decimal,
            'date' => self::Datetime,
            'select', 'multiselect' => self::Option,
            default => throw new \UnexpectedValueException(sprintf('Unknown frontend_input "%s"', $frontendInput), 1765100001),
        };
    }

    public function table(): string
    {
        return 'tx_wscommerce_product_value_' . $this->value;
    }

    /** Option values are language independent: the option labels are translated, not the choice. */
    public function isLanguageAware(): bool
    {
        return $this !== self::Option;
    }
}
