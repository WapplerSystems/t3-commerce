<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Value;

use WapplerSystems\Commerce\Attribute\AttributeDefinition;
use WapplerSystems\Commerce\Attribute\BackendType;
use WapplerSystems\Commerce\Value\Exception\InvalidValueException;

/**
 * Converts between PHP values and the storage form of the value tables.
 *
 * Storage form (what normalize() returns and what is compared for change detection):
 *   varchar/text: string · int: int · decimal: canonical string ("12.5") · datetime: "Y-m-d H:i:s"
 *   in the PHP default time zone (TYPO3 phpTimeZone) · option: list<int>
 *   null (scalar) or [] (option) means "no value" and deletes the stored row(s).
 *
 * Read form (what hydrate() returns): as above, except boolean attributes → bool,
 * datetime → DateTimeImmutable, select → int, multiselect → list<int>.
 *
 * Localized input ("12,50", "31.12.2026") is not parsed here; that is the job of the form layer.
 */
final class ValueNormalizer
{
    private const VARCHAR_MAX_LENGTH = 255;
    private const INT_MIN = -2147483648;
    private const INT_MAX = 2147483647;
    // decimal(20,6): 14 digits before, 6 after the point
    private const DECIMAL_PATTERN = '/^-?\d{1,14}(?:\.\d{1,6})?$/';
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /** @throws InvalidValueException */
    public function normalize(AttributeDefinition $attribute, mixed $value): string|int|array|null
    {
        return match ($attribute->backendType) {
            BackendType::Varchar => $this->normalizeVarchar($attribute, $value),
            BackendType::Text => $this->normalizeText($attribute, $value),
            BackendType::Int => $attribute->isBoolean() ? $this->normalizeBoolean($attribute, $value) : $this->normalizeInt($attribute, $value),
            BackendType::Decimal => $this->normalizeDecimal($attribute, $value),
            BackendType::Datetime => $this->normalizeDatetime($attribute, $value),
            BackendType::Option => $this->normalizeOptions($attribute, $value),
        };
    }

    /**
     * Raw database value → storage form. Database drivers return ints and decimals as strings,
     * so stored and new values are only comparable after this step.
     */
    public function fromDatabase(AttributeDefinition $attribute, mixed $raw): string|int|null
    {
        if ($raw === null) {
            return null;
        }
        return match ($attribute->backendType) {
            BackendType::Int => (int)$raw,
            BackendType::Decimal => $this->canonicalDecimal((string)$raw),
            BackendType::Datetime => substr((string)$raw, 0, 19),
            default => (string)$raw,
        };
    }

    /** Storage form → read form. */
    public function hydrate(AttributeDefinition $attribute, string|int|array|null $stored): mixed
    {
        if ($attribute->backendType === BackendType::Option) {
            $stored = is_array($stored) ? array_values(array_map(intval(...), $stored)) : [];
            return $attribute->isMultiple() ? $stored : ($stored[0] ?? null);
        }
        if ($stored === null) {
            return null;
        }
        return match (true) {
            $attribute->isBoolean() => (bool)$stored,
            $attribute->backendType === BackendType::Datetime => new \DateTimeImmutable((string)$stored),
            default => $stored,
        };
    }

    private function normalizeVarchar(AttributeDefinition $attribute, mixed $value): ?string
    {
        $string = $this->toString($attribute, $value);
        if ($string === null) {
            return null;
        }
        $string = trim($string);
        if ($string === '') {
            return null;
        }
        if (mb_strlen($string) > self::VARCHAR_MAX_LENGTH) {
            throw InvalidValueException::create($attribute, 'too_long', sprintf('at most %d characters', self::VARCHAR_MAX_LENGTH));
        }
        return $string;
    }

    private function normalizeText(AttributeDefinition $attribute, mixed $value): ?string
    {
        $string = $this->toString($attribute, $value);
        // keep leading/trailing whitespace of multi-line text, only treat blank text as "no value"
        return ($string === null || trim($string) === '') ? null : $string;
    }

    private function normalizeInt(AttributeDefinition $attribute, mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_string($value) && preg_match('/^\s*-?\d+\s*$/', $value)) {
            $value = trim($value);
            // compare as string first: (int) on an overflowing string silently clamps
            if (strlen(ltrim($value, '-')) > 10) {
                throw InvalidValueException::create($attribute, 'out_of_range', 'number out of range');
            }
            $value = (int)$value;
        } elseif (is_float($value) && floor($value) === $value && abs($value) <= self::INT_MAX + 1) {
            $value = (int)$value;
        }
        if (!is_int($value)) {
            throw InvalidValueException::create($attribute, 'not_integer', 'whole number expected');
        }
        if ($value < self::INT_MIN || $value > self::INT_MAX) {
            throw InvalidValueException::create($attribute, 'out_of_range', 'number out of range');
        }
        return $value;
    }

    private function normalizeBoolean(AttributeDefinition $attribute, mixed $value): ?int
    {
        return match (true) {
            $value === null, $value === '' => null,
            $value === true, $value === 1, $value === '1' => 1,
            $value === false, $value === 0, $value === '0' => 0,
            default => throw InvalidValueException::create($attribute, 'not_boolean', 'yes/no expected'),
        };
    }

    private function normalizeDecimal(AttributeDefinition $attribute, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value)) {
            $value = (string)$value;
        } elseif (is_float($value)) {
            if (!is_finite($value)) {
                throw InvalidValueException::create($attribute, 'not_numeric', 'number expected');
            }
            // floats carry binary noise; 6 places is the column's precision
            $value = sprintf('%.6F', $value);
        } elseif (is_string($value)) {
            $value = trim($value);
        } else {
            throw InvalidValueException::create($attribute, 'not_numeric', 'number expected');
        }
        if (!preg_match(self::DECIMAL_PATTERN, $value)) {
            throw InvalidValueException::create($attribute, 'not_numeric', 'number with at most 14 digits and 6 decimal places expected (decimal point, no thousands separator)');
        }
        return $this->canonicalDecimal($value);
    }

    private function normalizeDatetime(AttributeDefinition $attribute, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $timeZone = new \DateTimeZone(date_default_timezone_get());
        try {
            $date = match (true) {
                $value instanceof \DateTimeInterface => \DateTimeImmutable::createFromInterface($value),
                is_int($value) => new \DateTimeImmutable('@' . $value),
                is_string($value) => new \DateTimeImmutable($value, $timeZone),
                default => null,
            };
        } catch (\Exception) {
            $date = null;
        }
        if ($date === null) {
            throw InvalidValueException::create($attribute, 'invalid_date', 'date expected');
        }
        $date = $date->setTimezone($timeZone);
        if ($attribute->isDateOnly()) {
            $date = $date->setTime(0, 0);
        }
        return $date->format(self::DATETIME_FORMAT);
    }

    /** @return list<int> */
    private function normalizeOptions(AttributeDefinition $attribute, mixed $value): array
    {
        if ($value === null || $value === '' || $value === 0 || $value === '0') {
            return [];
        }
        $values = is_array($value) ? array_values($value) : [$value];
        $uids = [];
        foreach ($values as $item) {
            if (is_string($item) && ctype_digit($item)) {
                $item = (int)$item;
            }
            if (!is_int($item) || $item <= 0) {
                throw InvalidValueException::create($attribute, 'invalid_option', 'option uid expected');
            }
            if (!in_array($item, $attribute->optionUids, true)) {
                throw InvalidValueException::create($attribute, 'unknown_option', sprintf('option %d does not belong to this attribute', $item));
            }
            $uids[$item] = $item;
        }
        $uids = array_values($uids);
        if (!$attribute->isMultiple() && count($uids) > 1) {
            throw InvalidValueException::create($attribute, 'multiple_not_allowed', 'only one option allowed');
        }
        return $uids;
    }

    private function toString(AttributeDefinition $attribute, mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_string($value) => $value,
            is_int($value), is_float($value), $value instanceof \Stringable => (string)$value,
            default => throw InvalidValueException::create($attribute, 'not_string', 'text expected'),
        };
    }

    /** "12.500000" → "12.5", "-0.000000" → "0" */
    private function canonicalDecimal(string $value): string
    {
        if (str_contains($value, '.')) {
            $value = rtrim(rtrim($value, '0'), '.');
        }
        $negative = str_starts_with($value, '-');
        $value = ltrim($value, '-');
        $value = ltrim($value, '0');
        if ($value === '' || str_starts_with($value, '.')) {
            $value = '0' . $value;
        }
        return ($negative && $value !== '0') ? '-' . $value : $value;
    }
}
