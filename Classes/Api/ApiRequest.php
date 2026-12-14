<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Api;

/** One API call: the key, the store from the path (null = not given), path parameters, query and JSON body. */
final readonly class ApiRequest
{
    /**
     * @param array<string, string> $params
     * @param array<string, mixed> $query
     * @param array<mixed> $body
     */
    public function __construct(
        public ApiKey $key,
        public ?string $storeInPath,
        public array $params,
        public array $query,
        public array $body,
        public int $now,
    ) {}

    /** The store the call works in (path, else the key's only store). */
    public function store(): string
    {
        return $this->key->store($this->storeInPath);
    }

    /** Stores the call may see: the one in the path, else all of the key. @return list<string> */
    public function stores(): array
    {
        return $this->storeInPath !== null ? [$this->key->store($this->storeInPath)] : $this->key->stores;
    }

    public function int(string $name, int $default, int $min, int $max): int
    {
        $value = $this->query[$name] ?? null;
        return is_numeric($value) ? max($min, min($max, (int)$value)) : $default;
    }

    /** ISO 8601 date/time from the query as timestamp; null = not given. @throws ApiException 400 */
    public function time(string $name): ?int
    {
        $value = $this->query[$name] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable((string)$value))->getTimestamp();
        } catch (\Exception) {
            throw new ApiException(400, 'Bad request', '', [$name => 'not an ISO 8601 date/time']);
        }
    }
}
