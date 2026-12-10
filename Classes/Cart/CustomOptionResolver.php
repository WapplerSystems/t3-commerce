<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Cart;

use WapplerSystems\Commerce\Cart\Exception\CartException;
use WapplerSystems\Commerce\Pricing\Amount;
use WapplerSystems\Commerce\Product\CustomOptionRepository;

/**
 * Custom options of a cart line (Magento "Customizable Options"): validates what the customer entered, computes
 * the surcharge and describes the choice for display. Normalized form, stored as JSON on the line and part of the
 * line key (same product with other options = other line): option uid (string) => string (text, date) or
 * list<int> (chosen value uids, also for single choice), ordered by option uid.
 *
 * File uploads are not supported yet: a product with a required file option cannot be put into the cart.
 */
final class CustomOptionResolver
{
    private const TEXT_TYPES = ['field', 'area'];
    private const CHOICE_TYPES = ['dropdown', 'radio', 'checkbox', 'multiple'];
    private const MULTI_TYPES = ['checkbox', 'multiple'];

    public function __construct(private readonly CustomOptionRepository $options) {}

    /**
     * @param array<int|string, mixed> $input option uid => submitted value (string, value uid or list of value uids)
     * @return array<string, string|list<int>>
     * @throws CartException
     */
    public function normalize(int $product, array $input): array
    {
        $normalized = [];
        foreach ($this->options->findForProduct($product) as $option) {
            $uid = (int)$option['uid'];
            $type = (string)$option['input_type'];
            $raw = $input[$uid] ?? $input[(string)$uid] ?? null;
            $value = match (true) {
                in_array($type, self::TEXT_TYPES, true) => $this->text($option, $raw),
                $type === 'date' => $this->date($option, $raw),
                in_array($type, self::CHOICE_TYPES, true) => $this->choice($option, $raw),
                // file: not supported yet
                default => null,
            };
            if ($value === null || $value === '' || $value === []) {
                if ((bool)$option['is_required']) {
                    throw new CartException($type === 'file' ? 'option_file_unsupported' : 'option_required', [(string)$option['title']]);
                }
                continue;
            }
            $normalized[(string)$uid] = $value;
        }
        ksort($normalized, SORT_NUMERIC);
        return $normalized;
    }

    /**
     * Surcharge per piece. Percent surcharges are a percentage of $base (the unit price before surcharges).
     *
     * @param array<string, string|list<int>> $normalized
     */
    public function surcharge(int $product, array $normalized, Amount $base): Amount
    {
        $total = Amount::zero();
        foreach ($this->options->findForProduct($product) as $option) {
            $value = $normalized[(string)$option['uid']] ?? null;
            if ($value === null) {
                continue;
            }
            if (is_array($value)) {
                foreach ($option['values'] as $optionValue) {
                    if (in_array((int)$optionValue['uid'], $value, true)) {
                        $total = $total->add($this->price($optionValue, $base));
                    }
                }
            } else {
                $total = $total->add($this->price($option, $base));
            }
        }
        return $total;
    }

    /**
     * @param array<string, string|list<int>> $normalized
     * @return list<array{title: string, value: string}> in option order, for cart and order
     */
    public function describe(int $product, array $normalized): array
    {
        $result = [];
        foreach ($this->options->findForProduct($product) as $option) {
            $value = $normalized[(string)$option['uid']] ?? null;
            if ($value === null) {
                continue;
            }
            if (is_array($value)) {
                $titles = [];
                foreach ($option['values'] as $optionValue) {
                    if (in_array((int)$optionValue['uid'], $value, true)) {
                        $titles[] = (string)$optionValue['title'];
                    }
                }
                $value = implode(', ', $titles);
            }
            $result[] = ['title' => (string)$option['title'], 'value' => $value];
        }
        return $result;
    }

    /** Has the product options the customer must fill in? Then it cannot be added from a listing. */
    public function hasRequired(int $product): bool
    {
        foreach ($this->options->findForProduct($product) as $option) {
            if ((bool)$option['is_required']) {
                return true;
            }
        }
        return false;
    }

    private function text(array $option, mixed $raw): ?string
    {
        if (!is_scalar($raw)) {
            return null;
        }
        $multiLine = $option['input_type'] === 'area';
        $text = str_replace("\r\n", "\n", (string)$raw);
        // no control characters (a newline only in a text area)
        $text = (string)preg_replace($multiLine ? '/[^\P{C}\n]/u' : '/\p{C}/u', '', $text);
        $text = trim($text);
        $max = (int)$option['max_characters'];
        if ($max > 0 && mb_strlen($text) > $max) {
            throw new CartException('option_too_long', [(string)$option['title'], $max]);
        }
        return $text;
    }

    private function date(array $option, mixed $raw): ?string
    {
        if (!is_scalar($raw) || trim((string)$raw) === '') {
            return null;
        }
        $date = trim((string)$raw);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            throw new CartException('option_invalid', [(string)$option['title']]);
        }
        return $date;
    }

    /** @return list<int> */
    private function choice(array $option, mixed $raw): array
    {
        $chosen = is_array($raw) ? $raw : ($raw === null || $raw === '' ? [] : [$raw]);
        $chosen = array_values(array_unique(array_map(intval(...), array_filter($chosen, is_scalar(...)))));
        $chosen = array_values(array_filter($chosen, static fn(int $v) => $v > 0));
        if ($chosen === []) {
            return [];
        }
        $valid = array_map(static fn(array $v) => (int)$v['uid'], $option['values']);
        if (array_diff($chosen, $valid) !== [] || (count($chosen) > 1 && !in_array($option['input_type'], self::MULTI_TYPES, true))) {
            throw new CartException('option_invalid', [(string)$option['title']]);
        }
        sort($chosen);
        return $chosen;
    }

    /** @param array<string, mixed> $row option or option value with price / price_type */
    private function price(array $row, Amount $base): Amount
    {
        $price = (string)($row['price'] ?? '0');
        if ($price === '' || !is_numeric($price)) {
            return Amount::zero();
        }
        if (($row['price_type'] ?? 'fixed') === 'percent') {
            return $base->multiply(bcdiv($price, '100', Amount::SCALE + 4));
        }
        return new Amount($price);
    }
}
