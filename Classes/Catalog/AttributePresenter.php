<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Catalog;

use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\LanguageAspect;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WapplerSystems\Commerce\Attribute\AttributeDefinition;
use WapplerSystems\Commerce\Attribute\AttributeDefinitionRepository;
use WapplerSystems\Commerce\Attribute\BackendType;
use WapplerSystems\Commerce\Catalog\View\AttributeView;
use WapplerSystems\Commerce\Catalog\View\OptionView;

/**
 * Attribute values in read form (ValueRepository) → AttributeView for the frontend: labels and option labels in
 * the site language (falling back to the default label if there is no translation – a missing label must never
 * hide a value), numbers and dates in the site locale, booleans as yes/no.
 */
final class AttributePresenter
{
    private const LL = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang.xlf:';

    /** @var array<int, array{uid: int, code: string, label: string, unit: string, input: string, variantAxis: bool}>|null */
    private ?array $attributes = null;
    /** @var array<int, OptionView>|null option uid => option, in sorting order */
    private ?array $options = null;
    private ?int $loadedLanguage = null;

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly Context $context,
        private readonly AttributeDefinitionRepository $definitions,
        private readonly LanguageServiceFactory $languageServiceFactory,
    ) {}

    /**
     * @param array<int, mixed> $values attribute uid => read-form value
     * @param list<int> $order attribute uids to present, in this order; attributes without value are skipped
     * @return list<AttributeView>
     */
    public function present(array $values, array $order, SiteLanguage $language): array
    {
        $result = [];
        foreach ($order as $uid) {
            if (!array_key_exists($uid, $values)) {
                continue;
            }
            $view = $this->presentOne($uid, $values[$uid], $language);
            if ($view !== null) {
                $result[] = $view;
            }
        }
        return $result;
    }

    public function presentOne(int $uid, mixed $value, SiteLanguage $language): ?AttributeView
    {
        $meta = $this->attributes()[$uid] ?? null;
        if ($meta === null || $value === null || $value === [] || $value === '') {
            return null;
        }
        $definition = $this->definitions->get($uid);
        $options = [];
        if ($definition->backendType === BackendType::Option) {
            foreach ((array)$value as $optionUid) {
                if (isset($this->options()[(int)$optionUid])) {
                    $options[] = $this->options()[(int)$optionUid];
                }
            }
            if ($options === []) {
                return null;
            }
            // multiselect in the order of the option list, not in storage order
            $order = array_flip(array_keys($this->options()));
            usort($options, static fn(OptionView $a, OptionView $b) => $order[$a->uid] <=> $order[$b->uid]);
        }
        return new AttributeView(
            $uid,
            $meta['code'],
            $meta['label'],
            $meta['unit'],
            $meta['input'],
            $this->format($definition, $value, $options, $language),
            $options,
        );
    }

    public function isVariantAxis(int $uid): bool
    {
        return $this->attributes()[$uid]['variantAxis'] ?? false;
    }

    public function label(int $uid): string
    {
        return $this->attributes()[$uid]['label'] ?? '';
    }

    public function option(int $uid): ?OptionView
    {
        return $this->options()[$uid] ?? null;
    }

    /** Position of an option in its list (sorting), to order values like the editor does; unknown ones last. */
    public function optionPosition(int $uid): int
    {
        $position = array_search($uid, array_keys($this->options()), true);
        return $position === false ? PHP_INT_MAX : $position;
    }

    /** @param list<OptionView> $options */
    private function format(AttributeDefinition $definition, mixed $value, array $options, SiteLanguage $language): string
    {
        $locale = (string)$language->getLocale();
        return match (true) {
            $definition->backendType === BackendType::Option => implode(', ', array_map(static fn(OptionView $o) => $o->label, $options)),
            $definition->isBoolean() => $this->languageServiceFactory->createFromSiteLanguage($language)->sL(self::LL . ($value ? 'yes' : 'no')),
            $value instanceof \DateTimeInterface => $this->formatDate($value, $definition->isDateOnly(), $locale),
            $definition->backendType === BackendType::Int => $this->formatNumber((string)$value, $locale, 0),
            $definition->backendType === BackendType::Decimal => $this->formatNumber((string)$value, $locale, 4),
            default => (string)$value,
        };
    }

    private function formatNumber(string $value, string $locale, int $maxFractionDigits): string
    {
        $formatter = new \NumberFormatter($locale, \NumberFormatter::DECIMAL);
        $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, $maxFractionDigits);
        // via string → float is fine for display: values are scale 4 and far below float precision limits
        $formatted = $formatter->format((float)$value);
        return $formatted === false ? $value : $formatted;
    }

    private function formatDate(\DateTimeInterface $date, bool $dateOnly, string $locale): string
    {
        $formatter = new \IntlDateFormatter(
            $locale,
            \IntlDateFormatter::MEDIUM,
            $dateOnly ? \IntlDateFormatter::NONE : \IntlDateFormatter::SHORT,
            $date->getTimezone(),
        );
        $formatted = $formatter->format($date);
        return $formatted === false ? $date->format($dateOnly ? 'Y-m-d' : 'Y-m-d H:i') : $formatted;
    }

    /** @return array<int, array{uid: int, code: string, label: string, unit: string, input: string, variantAxis: bool}> */
    private function attributes(): array
    {
        $this->resetOnLanguageChange();
        if ($this->attributes === null) {
            $this->attributes = [];
            foreach ($this->load(AttributeDefinitionRepository::TABLE) as $row) {
                $this->attributes[(int)$row['uid']] = [
                    'uid' => (int)$row['uid'],
                    'code' => (string)$row['code'],
                    'label' => (string)$row['label'],
                    'unit' => (string)$row['unit'],
                    'input' => (string)$row['frontend_input'],
                    'variantAxis' => (bool)$row['is_variant_axis'],
                ];
            }
        }
        return $this->attributes;
    }

    /** @return array<int, OptionView> */
    private function options(): array
    {
        $this->resetOnLanguageChange();
        if ($this->options === null) {
            $this->options = [];
            foreach ($this->load(AttributeDefinitionRepository::OPTION_TABLE, 'sorting') as $row) {
                $swatch = trim((string)($row['swatch'] ?? ''));
                $this->options[(int)$row['uid']] = new OptionView((int)$row['uid'], (string)$row['label'], $swatch !== '' ? $swatch : null);
            }
        }
        return $this->options;
    }

    /** @return list<array<string, mixed>> default-language rows with the label of the current language laid over */
    private function load(string $table, string $orderBy = 'uid'): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $rows = $qb->select('*')->from($table)
            ->where($qb->expr()->in('sys_language_uid', [0, -1]))
            ->orderBy($orderBy)
            ->executeQuery()
            ->fetchAllAssociative();
        $language = $this->languageAspect();
        if ($language->getContentId() === 0) {
            return $rows;
        }
        // mixed overlay on purpose: an untranslated label falls back to the default label instead of hiding the value
        $mixed = new LanguageAspect($language->getId(), $language->getContentId(), LanguageAspect::OVERLAYS_MIXED, $language->getFallbackChain());
        $pageRepository = GeneralUtility::makeInstance(PageRepository::class, $this->context);
        return array_map(
            static fn(array $row) => array_replace($row, $pageRepository->getLanguageOverlay($table, $row, $mixed) ?? [], ['uid' => $row['uid']]),
            $rows
        );
    }

    private function resetOnLanguageChange(): void
    {
        $language = $this->languageAspect()->getContentId();
        if ($this->loadedLanguage !== $language) {
            $this->loadedLanguage = $language;
            $this->attributes = null;
            $this->options = null;
        }
    }

    private function languageAspect(): LanguageAspect
    {
        return $this->context->getAspect('language');
    }
}
