<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Attribute;

/** Read model of an attribute record (default language), as needed to store and read values. */
final readonly class AttributeDefinition
{
    public BackendType $backendType;

    /**
     * @param list<int> $optionUids uids of the attribute's options (default language, not deleted), in sorting order
     */
    public function __construct(
        public int $uid,
        public string $code,
        public string $frontendInput,
        public bool $isTranslatable,
        public bool $isRequired,
        public array $optionUids = [],
        public bool $isSiteScoped = false,
    ) {
        $this->backendType = BackendType::fromFrontendInput($frontendInput);
    }

    public function isMultiple(): bool
    {
        return $this->frontendInput === 'multiselect';
    }

    public function isBoolean(): bool
    {
        return $this->frontendInput === 'boolean';
    }

    public function isDateOnly(): bool
    {
        return $this->frontendInput === 'date';
    }

    /** Whether values may be stored for one store (site); '' (all stores) always. */
    public function acceptsSite(string $site): bool
    {
        return $site === '' || $this->isSiteScoped;
    }

    /** Whether values may be stored per language. Option attributes never are. */
    public function acceptsLanguage(int $language): bool
    {
        return $language === 0 || ($this->isTranslatable && $this->backendType->isLanguageAware());
    }
}
