<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Store;

use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Site settings with the overrides of a site language – Magento's "store view" scope.
 *
 * A site language can override commerce settings in its configuration (Sites module, language, field "Shop
 * settings for this language", stored as "commerceSettings" in config.yaml), one per line:
 *
 *     mail.from = shop-en@example.com
 *     commerce.bankDetails = Example Ltd\nIBAN …
 *
 * The prefix "commerce." is optional, "\n" is a line break. Only settings the site knows (defined in a set) are
 * taken. Settings that concern money, numbering, storage and background jobs stay site-wide (SITE_ONLY): a language
 * shares prices, orders and the index configuration with its site.
 *
 * Without a language id, the language of the current store (context aspect) is used when it belongs to $site.
 */
final readonly class StoreSettings
{
    /** identifiers or prefixes (ending in ".") that cannot differ per language */
    public const SITE_ONLY = [
        'commerce.currency',
        'commerce.pricesIncludeTax',
        'commerce.tax.',
        'commerce.minimumOrderTotal',
        'commerce.storagePid',
        'commerce.orderStoragePid',
        'commerce.orderNumberPrefix',
        'commerce.lowStockThreshold',
        'commerce.numbers.',
        'commerce.search.',
        'commerce.cartReminder.',
        'commerce.downloads.',
    ];

    /** @param array<string, string|bool> $overrides */
    private function __construct(
        private Site $site,
        private int $languageId,
        private array $overrides,
    ) {}

    public static function of(Site $site, ?int $languageId = null): self
    {
        if ($languageId === null) {
            $context = GeneralUtility::makeInstance(Context::class);
            $languageId = StoreScope::site($context) === $site->getIdentifier()
                ? (int)$context->getPropertyFromAspect(StoreAspect::NAME, 'languageId', 0)
                : 0;
        }
        try {
            $raw = (string)($site->getLanguageById($languageId)->toArray()['commerceSettings'] ?? '');
        } catch (\InvalidArgumentException) {
            $raw = '';
        }
        return new self($site, $languageId, self::parse($raw, $site));
    }

    public function get(string $identifier, mixed $default = null): mixed
    {
        if (array_key_exists($identifier, $this->overrides)) {
            return $this->overrides[$identifier];
        }
        return $this->site->getSettings()->get($identifier, $default);
    }

    public function has(string $identifier): bool
    {
        return array_key_exists($identifier, $this->overrides) || $this->site->getSettings()->has($identifier);
    }

    public function languageId(): int
    {
        return $this->languageId;
    }

    /** @return array<string, string> the overrides that are taken */
    public function overrides(): array
    {
        return $this->overrides;
    }

    public static function isSiteOnly(string $identifier): bool
    {
        foreach (self::SITE_ONLY as $entry) {
            if ($identifier === $entry || (str_ends_with($entry, '.') && str_starts_with($identifier, $entry))) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, string|bool> */
    private static function parse(string $raw, Site $site): array
    {
        $result = [];
        foreach (preg_split('/\R/', $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = array_map('trim', explode('=', $line, 2));
            $key = str_starts_with($key, 'commerce.') ? $key : 'commerce.' . $key;
            if (self::isSiteOnly($key) || !$site->getSettings()->has($key)) {
                continue;
            }
            $value = str_replace('\n', "\n", $value);
            $result[$key] = match (strtolower($value)) {
                'true' => true,
                'false' => false,
                default => $value,
            };
        }
        return $result;
    }
}
