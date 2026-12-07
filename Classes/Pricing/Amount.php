<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Pricing;

/**
 * Exact decimal amount (bcmath, 4 decimal places like the price columns). Never a float: 0.1 + 0.2 must be 0.3.
 * Rounding to the currency's minor unit happens only when an amount is shown or stored on an order.
 */
final readonly class Amount implements \Stringable
{
    public const SCALE = 4;

    private string $value;

    public function __construct(string|int $value)
    {
        $value = trim((string)$value);
        if (!preg_match('/^-?\d+(\.\d+)?$/', $value)) {
            throw new \InvalidArgumentException(sprintf('Invalid amount "%s"', $value), 1765100020);
        }
        $this->value = bcadd($value, '0', self::SCALE);
    }

    public static function zero(): self
    {
        return new self('0');
    }

    public function add(self $other): self
    {
        return new self(bcadd($this->value, $other->value, self::SCALE));
    }

    public function subtract(self $other): self
    {
        return new self(bcsub($this->value, $other->value, self::SCALE));
    }

    /** @param string|int $factor decimal string, e.g. a quantity "2.5" */
    public function multiply(string|int $factor): self
    {
        return new self(self::round(bcmul($this->value, (string)$factor, self::SCALE + 4), self::SCALE));
    }

    /** "15" → 15 % off. Result is never negative. */
    public function percentOff(string|int $percent): self
    {
        $factor = bcsub('1', bcdiv((string)$percent, '100', self::SCALE + 4), self::SCALE + 4);
        $result = $this->multiply($factor);
        return $result->isNegative() ? self::zero() : $result;
    }

    public function compare(self $other): int
    {
        return bccomp($this->value, $other->value, self::SCALE);
    }

    public function isLessThan(self $other): bool
    {
        return $this->compare($other) < 0;
    }

    public function isNegative(): bool
    {
        return bccomp($this->value, '0', self::SCALE) < 0;
    }

    public function isZero(): bool
    {
        return bccomp($this->value, '0', self::SCALE) === 0;
    }

    /** Rounded to $decimals places, half away from zero (commercial rounding). */
    public function toDecimalString(int $decimals = 2): string
    {
        return self::round($this->value, $decimals);
    }

    public function __toString(): string
    {
        return $this->value;
    }

    private static function round(string $value, int $decimals): string
    {
        $offset = '0.' . str_repeat('0', $decimals) . '5';
        $rounded = str_starts_with($value, '-') ? bcsub($value, $offset, $decimals) : bcadd($value, $offset, $decimals);
        // bcadd/bcsub truncate to $decimals, which after adding half a unit is commercial rounding
        return $rounded === '-' . bcadd('0', '0', $decimals) ? bcadd('0', '0', $decimals) : $rounded;
    }
}
