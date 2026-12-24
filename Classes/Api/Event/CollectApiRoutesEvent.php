<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Api\Event;

use WapplerSystems\Commerce\Api\ApiRequest;

/**
 * Own endpoints in the shop API (same keys, IP allowlist, rate limit, Idempotency-Key, problem+json): dispatched once
 * per request before the routes are matched. Paths are relative to /v1/ (or /v1/stores/<store>/).
 */
final class CollectApiRoutesEvent
{
    /** @var list<array{0: string, 1: string, 2: string, 3: callable}> */
    private array $routes = [];

    /**
     * @param string $method GET, POST, PUT, PATCH, DELETE
     * @param string $pattern regex on the path after "v1/", named groups become parameters, e.g. '#^erp/orders/(?<id>[^/]+)/ack$#'
     * @param string $scope scope the key needs (ApiKey::SCOPES, or an own one added to the TCA select tx_wscommerce_apikey.scopes)
     * @param callable(ApiRequest): \Psr\Http\Message\ResponseInterface $handler
     */
    public function addRoute(string $method, string $pattern, string $scope, callable $handler): void
    {
        $this->routes[] = [strtoupper($method), $pattern, $scope, $handler];
    }

    /** @return list<array{0: string, 1: string, 2: string, 3: callable}> */
    public function getRoutes(): array
    {
        return $this->routes;
    }
}
