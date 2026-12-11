<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Hooks;

use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\SysLog\Action\Database as SystemLogDatabaseAction;
use TYPO3\CMS\Core\SysLog\Error as SystemLogErrorClassification;
use TYPO3\CMS\Core\Utility\MathUtility;
use WapplerSystems\Commerce\Backend\Form\AttributeFieldNames;
use WapplerSystems\Commerce\Backend\Form\AttributeFormData;
use WapplerSystems\Commerce\Product\Exception\ProductAccessDeniedException;
use WapplerSystems\Commerce\Product\Exception\ProductNotFoundException;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\Product\ProductValueService;
use WapplerSystems\Commerce\Value\Exception\ValueValidationFailedException;

/**
 * Takes the virtual attribute fields (ProductAttributeFields) out of the product datamap – the DataHandler would drop
 * them – and saves them after all records are written (new products have their uid then) through ProductValueService:
 * one call per store, nothing of a call is written when a value is invalid; the errors appear as messages after saving.
 */
final class ProductAttributeDataHandlerHook
{
    private const LL = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:';

    /** @var array<string|int, array<string, mixed>> datamap id => attribute fields */
    private array $pending = [];

    public function __construct(
        private readonly ProductValueService $valueService,
        private readonly AttributeFormData $attributes,
        private readonly SiteFinder $siteFinder,
    ) {}

    public function processDatamap_preProcessFieldArray(array &$incomingFieldArray, $table, $id, DataHandler $dataHandler): void
    {
        if ($table !== ProductRowRepository::TABLE) {
            return;
        }
        foreach ($incomingFieldArray as $field => $value) {
            if (str_starts_with((string)$field, AttributeFieldNames::PREFIX)) {
                $this->pending[$id][$field] = $value;
                unset($incomingFieldArray[$field]);
            }
        }
    }

    public function processDatamap_afterAllOperations(DataHandler $dataHandler): void
    {
        $pending = $this->pending;
        $this->pending = [];
        foreach ($pending as $id => $fields) {
            $uid = MathUtility::canBeInterpretedAsInteger($id) ? (int)$id : (int)($dataHandler->substNEWwithIDs[$id] ?? 0);
            if ($uid <= 0) {
                continue;
            }
            if ((int)$dataHandler->BE_USER->workspace !== 0) {
                $this->error($dataHandler, $uid, $this->label('attributes.error.workspace'));
                continue;
            }
            $row = BackendUtility::getRecord(ProductRowRepository::TABLE, $uid, 'uid,sys_language_uid,l10n_parent');
            if ($row === null) {
                continue;
            }
            $language = max(0, (int)$row['sys_language_uid']);
            $product = $language > 0 ? (int)$row['l10n_parent'] : $uid;

            $sites = ['' => ''];
            foreach ($this->siteFinder->getAllSites() as $site) {
                $sites[AttributeFieldNames::siteHash($site->getIdentifier())] = $site->getIdentifier();
            }
            $byStore = [];
            $uids = [];
            foreach ($fields as $field => $value) {
                $parsed = AttributeFieldNames::parse((string)$field);
                if ($parsed === null || !isset($sites[$parsed['siteHash']])) {
                    continue;
                }
                $byStore[$sites[$parsed['siteHash']]][$parsed['attribute']] = $value;
                $uids[] = $parsed['attribute'];
            }
            $info = $this->attributes->get(array_values(array_unique($uids)));
            foreach ($byStore as $site => $values) {
                $converted = [];
                foreach ($values as $attribute => $value) {
                    if (isset($info[$attribute])) {
                        $converted[$attribute] = self::convert($info[$attribute]['input'], $value);
                    }
                }
                try {
                    $this->valueService->save($product, $converted, $language, (string)$site);
                } catch (ValueValidationFailedException $e) {
                    foreach ($e->errors as $code => $error) {
                        $label = '';
                        foreach ($info as $attribute) {
                            if ($attribute['code'] === $code) {
                                $label = $attribute['label'];
                            }
                        }
                        $reason = $this->label('attributes.error.' . $error->reason);
                        $this->error($dataHandler, $uid, sprintf(
                            $this->label('attributes.error'),
                            $label !== '' ? $label : $code,
                            $reason !== '' && !str_starts_with($reason, 'attributes.') ? $reason : $error->getMessage(),
                        ) . ($site !== '' ? ' [' . $site . ']' : ''));
                    }
                } catch (ProductAccessDeniedException|ProductNotFoundException $e) {
                    $this->error($dataHandler, $uid, $e->getMessage());
                }
            }
        }
    }

    /** Submitted form value → value for ProductValueService (null / [] = no value / use the fallback). */
    private static function convert(string $input, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        return match ($input) {
            'multiselect' => array_values(array_filter(array_map('intval', is_array($value) ? $value : explode(',', (string)$value)), static fn(int $v) => $v > 0)),
            'select' => (string)$value === '' || (string)$value === '0' ? null : (int)$value,
            'boolean' => (string)$value === '' ? null : ((string)$value === '1' ? 1 : 0),
            // FormEngine sends "2026-12-31T00:00:00Z" (local time marked as UTC): the date part is the date
            'date' => (string)$value === '' ? null : substr((string)$value, 0, 10),
            default => is_array($value) ? implode(',', $value) : (string)$value,
        };
    }

    private function error(DataHandler $dataHandler, int $uid, string $message): void
    {
        $dataHandler->log(ProductRowRepository::TABLE, $uid, SystemLogDatabaseAction::UPDATE, null, SystemLogErrorClassification::USER_ERROR, $message);
    }

    private function label(string $key): string
    {
        $language = $GLOBALS['LANG'] ?? null;
        return $language instanceof LanguageService ? (string)$language->sL(self::LL . $key) : $key;
    }
}
