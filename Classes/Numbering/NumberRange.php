<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Numbering;

use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * A number range (Magento: sequence) of one document type on one site: prefix + counter (padded) + suffix.
 * Prefix and suffix may contain {Y} (2026), {y} (26), {m} (12), {d} (10) – the date of the document.
 * reset: "never", "yearly" or "monthly" – the counter starts again at "start" in a new year/month (use {Y} then).
 *
 * Site settings commerce.numbers.<type>.prefix / suffix / start / step / padLength / reset; types: order, invoice,
 * creditmemo, return, quote.
 */
final readonly class NumberRange
{
    public const TYPES = ['order', 'invoice', 'creditmemo', 'return', 'quote'];
    public const RESETS = ['never', 'yearly', 'monthly'];

    public function __construct(
        public string $type,
        public string $site,
        public string $prefix,
        public string $suffix = '',
        public int $start = 1,
        public int $step = 1,
        public int $padLength = 6,
        public string $reset = 'never',
    ) {}

    public static function fromSite(Site $site, string $type): self
    {
        $settings = $site->getSettings();
        $get = static fn(string $key, mixed $default) => $settings->get('commerce.numbers.' . $type . '.' . $key, $default);
        $prefix = (string)$get('prefix', '');
        if ($type === 'order' && $prefix === '') {
            // older setting
            $prefix = (string)$settings->get('commerce.orderNumberPrefix', '');
        }
        if ($prefix === '') {
            $prefix = ['creditmemo' => 'GS-', 'return' => 'RMA-', 'quote' => 'Q-'][$type] ?? '';
        }
        $reset = (string)$get('reset', 'never');
        return new self(
            $type,
            $site->getIdentifier(),
            mb_substr($prefix, 0, 20),
            mb_substr((string)$get('suffix', ''), 0, 20),
            max(0, (int)$get('start', 1)),
            max(1, (int)$get('step', 1)),
            min(12, max(1, (int)$get('padLength', 6))),
            in_array($reset, self::RESETS, true) ? $reset : 'never',
        );
    }

    /** Counter row: one per type, site and – with reset – period. */
    public function sequenceName(int $timestamp): string
    {
        $period = match ($this->reset) {
            'yearly' => ':' . date('Y', $timestamp),
            'monthly' => ':' . date('Y-m', $timestamp),
            default => '',
        };
        return $this->type . ':' . $this->site . $period;
    }

    public function format(int $value, int $timestamp): string
    {
        $placeholders = ['{Y}' => date('Y', $timestamp), '{y}' => date('y', $timestamp), '{m}' => date('m', $timestamp), '{d}' => date('d', $timestamp)];
        return strtr($this->prefix, $placeholders) . str_pad((string)$value, $this->padLength, '0', STR_PAD_LEFT) . strtr($this->suffix, $placeholders);
    }
}
