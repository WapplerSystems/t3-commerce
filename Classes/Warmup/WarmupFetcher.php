<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Warmup;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Pool;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\TransferStats;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;

/**
 * Requests URLs like a visitor without cookies, a few at a time, so the page cache fills.
 *
 * Few at a time on purpose: a cold page costs the server a full rendering, and the warmup runs right after the cache
 * was emptied – the moment real visitors find the shop slow anyway. Redirects are not followed (the target is warmed
 * as a URL of its own), error statuses are results, not exceptions.
 */
final class WarmupFetcher
{
    public const USER_AGENT = 'ws_commerce warmup';

    public function __construct(private readonly GuzzleClientFactory $clientFactory) {}

    /**
     * @param list<string> $urls
     * @param callable(string $url, int $status, float $seconds, string $error): void $onResult status 0 = no answer
     */
    public function fetch(array $urls, int $concurrency, callable $onResult, ?ClientInterface $client = null): void
    {
        $client ??= $this->clientFactory->getClient();
        $seconds = [];
        $requests = static function () use ($urls): \Generator {
            foreach ($urls as $index => $url) {
                yield $index => new Request('GET', $url, ['User-Agent' => self::USER_AGENT, 'Accept' => 'text/html']);
            }
        };
        $pool = new Pool($client, $requests(), [
            'concurrency' => max(1, $concurrency),
            'options' => [
                'allow_redirects' => false,
                'http_errors' => false,
                'timeout' => 60,
                'on_stats' => static function (TransferStats $stats) use (&$seconds): void {
                    $seconds[(string)$stats->getEffectiveUri()] = (float)$stats->getTransferTime();
                },
            ],
            'fulfilled' => static function (ResponseInterface $response, int $index) use ($urls, &$seconds, $onResult): void {
                $onResult($urls[$index], $response->getStatusCode(), $seconds[$urls[$index]] ?? 0.0, '');
            },
            'rejected' => static function (\Throwable $reason, int $index) use ($urls, &$seconds, $onResult): void {
                $message = $reason instanceof TransferException ? $reason->getMessage() : $reason::class . ': ' . $reason->getMessage();
                $onResult($urls[$index], 0, $seconds[$urls[$index]] ?? 0.0, $message);
            },
        ]);
        $pool->promise()->wait();
    }
}
