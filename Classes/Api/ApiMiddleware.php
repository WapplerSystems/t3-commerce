<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Api;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\RateLimiter\RateLimiterFactory;
use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * The shop API on its own site (set wapplersystems/commerce-api, e.g. api.example.com): this middleware answers
 * every request of that site – JSON only, never a page, also for errors (application/problem+json). Shop sites never
 * answer API paths, so admin functions are not reachable on the public shop domain, and the API host can be protected
 * on its own (firewall, VPN, client certificates).
 *
 * Per request: key (Bearer) → rate limit per key → route (scope) → Idempotency-Key replay for writes → endpoint.
 * Paths: /v1/… or /v1/stores/{store}/… (store = site identifier the key must be allowed for).
 */
final class ApiMiddleware implements MiddlewareInterface
{
    private const IDEMPOTENCY_TABLE = 'tx_wscommerce_api_request';

    /** @var list<array{0: string, 1: string, 2: string, 3: callable}> method, path regex, scope, handler */
    private array $routes = [];

    public function __construct(
        private readonly ApiAuthenticator $authenticator,
        private readonly RateLimiterFactory $rateLimiterFactory,
        private readonly ConnectionPool $connectionPool,
        private readonly LoggerInterface $logger,
        Endpoint\OrderEndpoint $orders,
        Endpoint\StockEndpoint $stock,
        Endpoint\PriceEndpoint $prices,
        Endpoint\ProductEndpoint $products,
        private readonly \Psr\EventDispatcher\EventDispatcherInterface $eventDispatcher,
    ) {
        $this->routes = [
            ['GET', '#^orders$#', 'orders:read', $orders->list(...)],
            ['GET', '#^orders/(?<number>[^/]{1,64})$#', 'orders:read', $orders->show(...)],
            ['POST', '#^orders/(?<number>[^/]{1,64})/status$#', 'orders:write', $orders->status(...)],
            ['POST', '#^orders/(?<number>[^/]{1,64})/shipments$#', 'orders:write', $orders->shipment(...)],
            ['PATCH', '#^stock$#', 'stock:write', $stock->update(...)],
            ['PATCH', '#^prices$#', 'prices:write', $prices->update(...)],
            ['GET', '#^products$#', 'products:read', $products->list(...)],
            ['PUT', '#^products$#', 'products:write', $products->put(...)],
            ['GET', '#^products/(?<sku>[^/]{1,64})$#', 'products:read', $products->show(...)],
            ['PUT', '#^products/(?<sku>[^/]{1,64})$#', 'products:write', $products->put(...)],
        ];
    }

    /** @param array{0: string, 1: string, 2: string, 3: callable} $route */
    public function addRoute(array $route): void
    {
        $this->routes[] = $route;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $site = $request->getAttribute('site');
        if (!$site instanceof Site || !$site->getSettings()->has('commerce.api.enabled')) {
            return $handler->handle($request);
        }
        try {
            if (!(bool)$site->getSettings()->get('commerce.api.enabled', true)) {
                throw new ApiException(503, 'Service unavailable', 'The API is switched off.');
            }
            return $this->handle($request, $site);
        } catch (ApiException $e) {
            return self::problem($e);
        } catch (\Throwable $e) {
            $id = bin2hex(random_bytes(6));
            $this->logger->error('API error {id}: {message}', ['id' => $id, 'message' => $e->getMessage(), 'exception' => $e]);
            return self::problem(new ApiException(500, 'Internal error', 'See the TYPO3 log, error id ' . $id . '.'));
        }
    }

    private function handle(ServerRequestInterface $request, Site $site): ResponseInterface
    {
        $now = time();
        $path = trim(substr($request->getUri()->getPath(), strlen(rtrim($site->getBase()->getPath(), '/'))), '/');
        if ($path === '' || $path === 'v1') {
            return new JsonResponse(['name' => 'Commerce API', 'version' => 'v1']);
        }
        if (!str_starts_with($path . '/', 'v1/')) {
            throw new ApiException(404, 'Not found', 'Paths start with /v1/.');
        }
        $path = substr($path, 3);
        $store = null;
        if (preg_match('#^stores/([a-zA-Z0-9_-]{1,64})/(.+)$#', $path, $m) === 1) {
            [$store, $path] = [$m[1], $m[2]];
        }
        $key = $this->authenticator->authenticate($request, $now);
        $limit = (int)$site->getSettings()->get('commerce.api.rateLimit', 300);
        if ($limit > 0) {
            $limiter = $this->rateLimiterFactory->createLimiter(['id' => 'wscommerce-api', 'policy' => 'sliding_window', 'limit' => $limit, 'interval' => '1 minute'], 'key' . $key->uid);
            if (!$limiter->consume()->isAccepted()) {
                throw new ApiException(429, 'Too many requests', sprintf('At most %d requests per minute.', $limit));
            }
        }
        $method = $request->getMethod();
        $allowed = [];
        $routes = [...$this->routes, ...$this->eventDispatcher->dispatch(new Event\CollectApiRoutesEvent())->getRoutes()];
        foreach ($routes as [$routeMethod, $pattern, $scope, $callable]) {
            if (preg_match($pattern, $path, $params) !== 1) {
                continue;
            }
            if ($routeMethod !== $method) {
                $allowed[] = $routeMethod;
                continue;
            }
            $key->require($scope);
            $body = [];
            $raw = (string)$request->getBody();
            if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
                $body = $raw === '' ? [] : json_decode($raw, true);
                if (!is_array($body)) {
                    throw new ApiException(400, 'Bad request', 'The body must be a JSON object or array.');
                }
            }
            $call = new ApiRequest($key, $store, array_filter($params, 'is_string', ARRAY_FILTER_USE_KEY), $request->getQueryParams(), $body, $now);
            $idempotencyKey = in_array($method, ['POST', 'PUT', 'PATCH'], true) ? trim($request->getHeaderLine('Idempotency-Key')) : '';
            if ($idempotencyKey !== '') {
                return $this->idempotent($key, mb_substr($idempotencyKey, 0, 255), hash('sha256', $method . ' ' . $path . ' ' . (string)$store . ' ' . $raw), $now, static fn() => $callable($call));
            }
            return $callable($call);
        }
        if ($allowed !== []) {
            return self::problem(new ApiException(405, 'Method not allowed'))->withHeader('Allow', implode(', ', array_unique($allowed)));
        }
        throw new ApiException(404, 'Not found', 'No such endpoint.');
    }

    /**
     * The same write again (same key and Idempotency-Key) gets the stored answer instead of being done twice; the
     * same key with another request is refused. Answers are kept 24 hours.
     */
    private function idempotent(ApiKey $key, string $idempotencyKey, string $requestHash, int $now, \Closure $run): ResponseInterface
    {
        $connection = $this->connectionPool->getConnectionForTable(self::IDEMPOTENCY_TABLE);
        if (random_int(1, 100) === 1) {
            $connection->executeStatement('DELETE FROM ' . self::IDEMPOTENCY_TABLE . ' WHERE crdate < ?', [$now - 86400], [Connection::PARAM_INT]);
        }
        $stored = $connection->select(['request_hash', 'status_code', 'response', 'crdate'], self::IDEMPOTENCY_TABLE, ['apikey' => $key->uid, 'idempotency_key' => $idempotencyKey])->fetchAssociative();
        if ($stored !== false && (int)$stored['crdate'] >= $now - 86400) {
            if ($stored['request_hash'] !== $requestHash) {
                throw new ApiException(422, 'Idempotency key reused', 'This Idempotency-Key was used for another request.');
            }
            if ((int)$stored['status_code'] === 0) {
                throw new ApiException(409, 'Request in progress', 'The first request with this Idempotency-Key is still running.');
            }
            return (new JsonResponse(json_decode((string)$stored['response'], true), (int)$stored['status_code']))->withHeader('Idempotent-Replayed', 'true');
        }
        if ($stored !== false) {
            $connection->delete(self::IDEMPOTENCY_TABLE, ['apikey' => $key->uid, 'idempotency_key' => $idempotencyKey]);
        }
        try {
            // claim first: a parallel duplicate hits the unique key and is told to wait
            $connection->insert(self::IDEMPOTENCY_TABLE, ['crdate' => $now, 'apikey' => $key->uid, 'idempotency_key' => $idempotencyKey, 'request_hash' => $requestHash]);
        } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
            throw new ApiException(409, 'Request in progress', 'The first request with this Idempotency-Key is still running.');
        }
        try {
            $response = $run();
        } catch (ApiException $e) {
            $response = self::problem($e);
        } catch (\Throwable $e) {
            // not answered: the key may be used again
            $connection->delete(self::IDEMPOTENCY_TABLE, ['apikey' => $key->uid, 'idempotency_key' => $idempotencyKey]);
            throw $e;
        }
        $connection->update(self::IDEMPOTENCY_TABLE, ['status_code' => $response->getStatusCode(), 'response' => (string)$response->getBody()], ['apikey' => $key->uid, 'idempotency_key' => $idempotencyKey]);
        return $response;
    }

    public static function problem(ApiException $e): ResponseInterface
    {
        $body = ['type' => 'about:blank', 'title' => $e->title, 'status' => $e->status];
        if ($e->getMessage() !== '') {
            $body['detail'] = $e->getMessage();
        }
        if ($e->errors !== []) {
            $body['errors'] = $e->errors;
        }
        return (new JsonResponse($body, $e->status))
            ->withHeader('Content-Type', 'application/problem+json')
            ->withHeader('Cache-Control', 'no-store');
    }
}
