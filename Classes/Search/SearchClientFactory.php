<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Search;

use Meilisearch\Client;

/** One Meilisearch client per URL/key and request. */
final class SearchClientFactory
{
    /** @var array<string, Client> */
    private array $clients = [];

    public function client(SearchSettings $settings): Client
    {
        $key = $settings->url . '|' . $settings->apiKey;
        return $this->clients[$key] ??= new Client($settings->url, $settings->apiKey !== '' ? $settings->apiKey : null);
    }
}
