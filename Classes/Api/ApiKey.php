<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Api;

/** An authenticated API key: what it may do (scopes) and in which stores (site identifiers). */
final readonly class ApiKey
{
    public const SCOPES = ['orders:read', 'orders:write', 'stock:write', 'prices:write', 'products:read', 'products:write'];

    /**
     * Scopes a key can have: the shop's own plus those an extension adds to the TCA select of
     * tx_wscommerce_apikey.scopes (Configuration/TCA/Overrides) for its endpoints (CollectApiRoutesEvent).
     *
     * @return list<string>
     */
    public static function knownScopes(): array
    {
        $items = $GLOBALS['TCA']['tx_wscommerce_apikey']['columns']['scopes']['config']['items'] ?? [];
        $fromTca = array_values(array_filter(array_map(static fn($item) => is_array($item) ? (string)($item['value'] ?? '') : '', $items)));
        return array_values(array_unique([...self::SCOPES, ...$fromTca]));
    }

    /**
     * @param list<string> $scopes
     * @param list<string> $stores
     */
    public function __construct(
        public int $uid,
        public string $title,
        public array $scopes,
        public array $stores,
        /** product writes: backend user the key acts as, product folder */
        public int $backendUser = 0,
        public int $productFolder = 0,
    ) {}

    /** @throws ApiException 403 */
    public function require(string $scope): void
    {
        if (!in_array($scope, $this->scopes, true)) {
            throw new ApiException(403, 'Forbidden', sprintf('The key lacks the scope "%s".', $scope));
        }
    }

    /**
     * The store of a request: the one in the path, else the key's only store.
     *
     * @throws ApiException 403 (store not allowed) / 400 (no store given and the key has several)
     */
    public function store(?string $fromPath): string
    {
        if ($fromPath !== null) {
            if (!in_array($fromPath, $this->stores, true)) {
                throw new ApiException(403, 'Forbidden', sprintf('The key has no access to the store "%s".', $fromPath));
            }
            return $fromPath;
        }
        if (count($this->stores) === 1) {
            return $this->stores[0];
        }
        throw new ApiException(400, 'Store required', 'The key has access to several stores: use /v1/stores/{store}/…');
    }
}
