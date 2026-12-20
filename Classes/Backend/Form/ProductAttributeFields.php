<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Backend\Form;

use TYPO3\CMS\Backend\Form\FormDataProviderInterface;
use TYPO3\CMS\Core\Localization\LanguageService;
use WapplerSystems\Commerce\Store\StoreSites;
use TYPO3\CMS\Core\Utility\MathUtility;
use WapplerSystems\Commerce\Attribute\AttributeDefinitionRepository;
use WapplerSystems\Commerce\Attribute\AttributeSetRepository;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\Value\ValueRepository;

/**
 * Attribute values in the product form (Magento's attribute tabs): every group of the product's attribute set becomes
 * a tab with one virtual field per attribute, typed after the attribute's input type. Saved by
 * ProductAttributeDataHandlerHook through ProductValueService (validation, access, history, reindex).
 *
 * - Default language: the general values; required attributes are marked required.
 * - Translation record: only translatable attributes, each with "use the default-language value" (placeholder) –
 *   an empty override removes the translation.
 * - Stores: attributes with "Value per store" get one tab per store (StoreSites), same placeholder logic against the value
 *   without store ("Use default value" in Magento).
 * - Configurable products leave out their variant axes (the variants carry them). Changing the attribute set reloads
 *   the form.
 */
final readonly class ProductAttributeFields implements FormDataProviderInterface
{
    private const MEDIA_TAB = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:product.tab.media';

    private const LL = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:';

    public function __construct(
        private AttributeSetRepository $sets,
        private AttributeFormData $attributes,
        private AttributeDefinitionRepository $definitions,
        private ValueRepository $values,
        private StoreSites $stores,
    ) {}

    public function addData(array $result): array
    {
        if ($result['tableName'] !== ProductRowRepository::TABLE) {
            return $result;
        }
        $row = $result['databaseRow'];
        $language = max(0, (int)self::scalar($row['sys_language_uid'] ?? 0));
        $source = $language > 0 && is_array($result['defaultLanguageRow'] ?? null) ? $result['defaultLanguageRow'] : $row;
        $set = (int)self::scalar($source['attribute_set'] ?? 0);
        $groups = $this->sets->getGroups($set);
        if ($groups === []) {
            return $result;
        }
        $isNew = !MathUtility::canBeInterpretedAsInteger($row['uid'] ?? '');
        $product = $isNew ? 0 : ($language > 0 ? (int)self::scalar($row['l10n_parent'] ?? 0) : (int)$row['uid']);
        $configurable = self::scalar($source['product_type'] ?? '') === 'configurable';

        $info = $this->attributes->get(array_merge([], ...array_map(static fn(array $g) => $g['attributes'], $groups)));
        $definitions = $this->definitions->findAll();
        $usable = static fn(int $uid): bool => isset($info[$uid], $definitions[$uid]) && !($configurable && $info[$uid]['variantAxis'])
            && $definitions[$uid]->acceptsLanguage($language);

        $own = $product > 0 ? $this->values->findExact($product, $language) : [];
        $fallback = $product > 0 && $language > 0 ? $this->values->findForProduct($product, 0, '') : [];

        $tabs = [];
        /** @var list<array{title: string, fields: list<string>}> $groupTabs */
        $groupTabs = [];
        foreach ($groups as $group) {
            $fields = [];
            foreach ($group['attributes'] as $uid) {
                if (!$usable($uid)) {
                    continue;
                }
                $name = AttributeFieldNames::general($uid);
                $result['processedTca']['columns'][$name] = $language === 0
                    ? $this->generalColumn($info[$uid])
                    : $this->overrideColumn($info[$uid], $fallback[$uid] ?? null, self::LL . 'attributes.useDefaultLanguage');
                $result['databaseRow'][$name] = $this->toForm($info[$uid], $own[$uid] ?? null, $language > 0);
                $fields[] = $name;
            }
            if ($fields !== []) {
                $groupTabs[] = ['title' => (string)$group['title'], 'fields' => $fields];
            }
        }

        // store values: one tab per site with the attributes that may differ per store
        $scoped = array_values(array_filter(array_keys($info), fn(int $uid) => $usable($uid) && $info[$uid]['siteScoped']));
        if ($scoped !== []) {
            $general = $product > 0 ? $this->values->findForProduct($product, $language, '') : [];
            foreach ($this->stores->all() as $site) {
                $stored = $product > 0 ? $this->values->findExact($product, $language, $site->getIdentifier()) : [];
                $fields = [];
                foreach ($scoped as $uid) {
                    $name = AttributeFieldNames::store($uid, $site->getIdentifier());
                    $result['processedTca']['columns'][$name] = $this->overrideColumn($info[$uid], $general[$uid] ?? null, self::LL . 'attributes.useGeneral');
                    $result['databaseRow'][$name] = $this->toForm($info[$uid], $stored[$uid] ?? null, true);
                    $fields[] = $name;
                }
                $tabs[] = '--div--;' . $this->label('attributes.storeTab') . ' ' . StoreSites::title($site) . ', ' . implode(', ', $fields);
            }
        }
        $type = (string)$result['recordTypeValue'];
        $showitem = (string)($result['processedTca']['types'][$type]['showitem'] ?? '');
        // a group named like a tab of the form ("General" / "Allgemein" next to the form's own "General") goes into
        // that tab – Magento's "General" group is the place of the base data, and two tabs of the same name confuse
        $storeTabs = $tabs;
        $tabs = [];
        foreach ($groupTabs as $groupTab) {
            $merged = self::appendToTab($showitem, $groupTab['title'], $groupTab['fields']);
            if ($merged !== null) {
                $showitem = $merged;
            } else {
                $tabs[] = '--div--;' . $groupTab['title'] . ', ' . implode(', ', $groupTab['fields']);
            }
        }
        $tabs = [...$tabs, ...$storeTabs];
        $result['processedTca']['types'][$type]['showitem'] = $showitem;
        if ($tabs === []) {
            return $result;
        }

        // the attribute tabs follow the first tab ("General")
        // before the images tab (after what the product is, costs and has in stock); without one after the first tab
        $position = strpos($showitem, '--div--;' . self::MEDIA_TAB);
        if ($position === false) {
            $position = strpos($showitem, '--div--', 7);
        }
        $insert = implode(', ', $tabs);
        $result['processedTca']['types'][$type]['showitem'] = $position === false
            ? $showitem . ', ' . $insert
            : rtrim(substr($showitem, 0, $position), ', ') . ', ' . $insert . ', ' . substr($showitem, $position);
        return $result;
    }

    /** @param array{label: string, unit: string, input: string, required: bool, code: string, options: array<int, string>} $attribute */
    private function generalColumn(array $attribute): array
    {
        $config = match ($attribute['input']) {
            'textarea' => ['type' => 'text', 'rows' => 5, 'cols' => 60],
            'number' => ['type' => 'number', 'nullable' => true, 'default' => null],
            'decimal' => ['type' => 'number', 'format' => 'decimal', 'nullable' => true, 'default' => null],
            'boolean' => ['type' => 'check', 'renderType' => 'checkboxToggle'],
            'date' => ['type' => 'datetime', 'format' => 'date', 'dbType' => 'date', 'nullable' => true, 'default' => null],
            'select' => ['type' => 'select', 'renderType' => 'selectSingle', 'items' => [['label' => '', 'value' => ''], ...$this->optionItems($attribute)]],
            'multiselect' => ['type' => 'select', 'renderType' => count($attribute['options']) > 12 ? 'selectMultipleSideBySide' : 'selectCheckBox', 'items' => $this->optionItems($attribute), 'size' => 8],
            default => ['type' => 'input', 'size' => 40, 'max' => 255],
        };
        if ($attribute['required'] && in_array($attribute['input'], ['text', 'textarea', 'number', 'decimal', 'date'], true)) {
            $config['required'] = true;
        }
        return $this->column($attribute, $config);
    }

    /** A value that may fall back ("use default"): empty / not set = the fallback shown as placeholder. */
    private function overrideColumn(array $attribute, mixed $fallback, string $useLabel): array
    {
        $shown = $this->display($attribute, $fallback);
        $config = match ($attribute['input']) {
            'textarea' => ['type' => 'text', 'rows' => 5, 'cols' => 60],
            'number' => ['type' => 'number'],
            'decimal' => ['type' => 'number', 'format' => 'decimal'],
            'date' => ['type' => 'datetime', 'format' => 'date', 'dbType' => 'date'],
            'boolean', 'select' => ['type' => 'select', 'renderType' => 'selectSingle', 'items' => [
                ['label' => $this->label(substr($useLabel, strlen(self::LL))) . ($shown !== '' ? ': ' . $shown : ''), 'value' => ''],
                ...($attribute['input'] === 'boolean'
                    ? [['label' => $this->label('attributes.yes'), 'value' => '1'], ['label' => $this->label('attributes.no'), 'value' => '0']]
                    : $this->optionItems($attribute)),
            ]],
            'multiselect' => ['type' => 'select', 'renderType' => count($attribute['options']) > 12 ? 'selectMultipleSideBySide' : 'selectCheckBox', 'items' => $this->optionItems($attribute), 'size' => 8],
            default => ['type' => 'input', 'size' => 40, 'max' => 255],
        };
        if (in_array($attribute['input'], ['text', 'textarea', 'number', 'decimal', 'date'], true)) {
            $config += ['nullable' => true, 'default' => null, 'mode' => 'useOrOverridePlaceholder', 'placeholder' => $shown];
        }
        $column = $this->column($attribute, $config);
        if ($attribute['input'] === 'multiselect') {
            $column['description'] = $this->label('attributes.multiselectFallback') . ($shown !== '' ? ' (' . $shown . ')' : '');
        }
        return $column;
    }

    private function column(array $attribute, array $config): array
    {
        return [
            'label' => $attribute['label'] . ($attribute['unit'] !== '' ? ' (' . $attribute['unit'] . ')' : ''),
            'description' => $attribute['code'],
            'config' => $config,
        ];
    }

    /** @return list<array{label: string, value: string}> */
    private function optionItems(array $attribute): array
    {
        $items = [];
        foreach ($attribute['options'] as $uid => $label) {
            $items[] = ['label' => $label, 'value' => (string)$uid];
        }
        return $items;
    }

    /** Read-form value → databaseRow value of the field. */
    private function toForm(array $attribute, mixed $value, bool $override): mixed
    {
        return match (true) {
            $value === null || $value === [] => match ($attribute['input']) {
                'boolean' => $override ? '' : 0,
                'select', 'multiselect' => '',
                default => null,
            },
            $value instanceof \DateTimeInterface => $value->format('Y-m-d'),
            is_bool($value) => $override ? ($value ? '1' : '0') : (int)$value,
            is_array($value) => implode(',', $value),
            default => (string)$value,
        };
    }

    /** Read-form value as text for the "use default" placeholder. */
    private function display(array $attribute, mixed $value): string
    {
        return match (true) {
            $value === null || $value === [] => '',
            $value instanceof \DateTimeInterface => $value->format('d.m.Y'),
            is_bool($value) => $this->label($value ? 'attributes.yes' : 'attributes.no'),
            is_array($value) => implode(', ', array_map(static fn(int $o) => $attribute['options'][$o] ?? (string)$o, $value)),
            is_int($value) && $attribute['input'] === 'select' => $attribute['options'][$value] ?? (string)$value,
            default => mb_strimwidth(str_replace(["\r", "\n"], ' ', (string)$value), 0, 80, '…'),
        };
    }

    /**
     * Appends the fields to the tab of the showitem whose label (in the editor's language or in English) is the
     * title; null if there is no such tab.
     *
     * @param list<string> $fields
     */
    private static function appendToTab(string $showitem, string $title, array $fields): ?string
    {
        $wanted = mb_strtolower(trim($title));
        if ($wanted === '' || !preg_match_all('/--div--;([^,]+)/', $showitem, $matches, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        foreach ($matches[1] as $index => [$label, $offset]) {
            if (!in_array($wanted, self::tabLabels(trim($label)), true)) {
                continue;
            }
            // end of this tab: the next tab, else the end of the showitem
            $end = $matches[0][$index + 1][1] ?? strlen($showitem);
            $head = rtrim(substr($showitem, 0, $end), ', ');
            $tail = substr($showitem, $end);
            return $head . ', ' . implode(', ', $fields) . ($tail !== '' ? ', ' . $tail : '');
        }
        return null;
    }

    /** @return list<string> the tab label in the editor's language and in English, lower case */
    private static function tabLabels(string $label): array
    {
        $labels = [mb_strtolower($label)];
        $language = $GLOBALS['LANG'] ?? null;
        if ($language instanceof LanguageService) {
            $labels[] = mb_strtolower(trim($language->sL($label)));
        }
        $english = \TYPO3\CMS\Core\Utility\GeneralUtility::makeInstance(\TYPO3\CMS\Core\Localization\LanguageServiceFactory::class)->create('default');
        $labels[] = mb_strtolower(trim($english->sL($label)));
        return array_values(array_unique(array_filter($labels)));
    }

    private function label(string $key): string
    {
        $language = $GLOBALS['LANG'] ?? null;
        return $language instanceof LanguageService ? $language->sL(self::LL . $key) : $key;
    }

    private static function scalar(mixed $value): mixed
    {
        return is_array($value) ? ($value[0] ?? '') : $value;
    }
}
