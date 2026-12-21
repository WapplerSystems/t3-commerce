<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Feed;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\ServerRequest;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Feed\ProductFeedBuilder;
use WapplerSystems\Commerce\Feed\ProductFeedMiddleware;
use WapplerSystems\Commerce\Tax\TaxRateRepository;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Product feed for Google Merchant Center and price portals: which products become items, prices with tax and
 * reductions, variants as an item group, and the endpoint (off by default, token, XML and CSV).
 */
final class ProductFeedTest extends CommerceTestCase
{
    /** @return array<string, array<string, string|list<string>>> items by id */
    private function items(): array
    {
        $items = [];
        foreach ($this->get(ProductFeedBuilder::class)->items($this->site(), $this->site()->getDefaultLanguage()) as $item) {
            self::assertArrayNotHasKey((string)$item['id'], $items, 'ids are unique');
            $items[(string)$item['id']] = $item;
        }
        return $items;
    }

    private function fetch(string $format = 'xml', string $query = ''): ResponseInterface
    {
        $this->get(CacheManager::class)->getCache(ProductFeedMiddleware::CACHE)->flush();
        $site = $this->site();
        $request = (new ServerRequest(self::BASE . ProductFeedMiddleware::PATH . $format . ($query !== '' ? '?' . $query : '')))
            ->withAttribute('site', $site)
            ->withAttribute('language', $site->getDefaultLanguage());
        parse_str($query, $params);
        $request = $request->withQueryParams($params);
        $next = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response('php://temp', 418);
            }
        };
        return $this->get(ProductFeedMiddleware::class)->process($request, $next);
    }

    #[Test]
    public function oneItemPerProductACustomerCanBuy(): void
    {
        $items = $this->items();

        $grinder = $items['DEMO-MUEHLE-01'];
        self::assertSame(['79.00 CHF', '69.00 CHF', 'in_stock', '0.34 kg', 'new', 'no'], [
            $grinder['price'], $grinder['sale_price'], $grinder['availability'], $grinder['shipping_weight'], $grinder['condition'], $grinder['identifier_exists'],
        ], 'regular price, reduced price as sale_price; no GTIN/MPN said explicitly');
        self::assertStringStartsWith(self::BASE, (string)$grinder['link']);
        self::assertNotSame('', $grinder['title']);
        self::assertNotSame('', $grinder['product_type'] ?? '', 'category path');
        self::assertArrayNotHasKey('sale_price', $items['DEMO-TASSE-01'], 'not reduced: no sale_price');

        // configurable: one item per variant, grouped by the parent's SKU; the parent itself is no item
        self::assertArrayNotHasKey('DEMO-JACKE', $items);
        $variants = array_filter($items, static fn(array $item) => ($item['item_group_id'] ?? '') === 'DEMO-JACKE');
        self::assertCount(6, $variants);
        self::assertSame('out_of_stock', $items['DEMO-JACKE-ROT-L']['availability'], 'variant without stock');
        self::assertStringContainsString('Rot', (string)$items['DEMO-JACKE-ROT-L']['title'], 'the variant is named in the title');
        self::assertSame(['189.00 CHF', '159.00 CHF'], [$items['DEMO-JACKE-SCHWARZ-L']['price'], $items['DEMO-JACKE-SCHWARZ-L']['sale_price']]);
        self::assertSame('0.25 kg', $items['DEMO-BOHNEN-250']['shipping_weight'], 'the variant\'s own weight');

        // no single price: grouped products and bundles priced "from" (dynamic, or fixed with a cheaper option)
        self::assertArrayNotHasKey('DEMO-SET-START', $items);
        self::assertArrayNotHasKey('DEMO-BUNDLE-ESPRESSO', $items);
        self::assertArrayNotHasKey('DEMO-BUNDLE-KURS', $items, 'fixed price, but an option costs 400 less');
        self::assertArrayHasKey('DEMO-REZEPTBUCH', $items, 'downloadable products are sold too');
    }

    #[Test]
    public function netPriceShopsShowThePriceWithTax(): void
    {
        $this->changeSiteSettings(['pricesIncludeTax' => false, 'tax' => ['originCountry' => 'CH']]);
        $settings = CheckoutSettings::fromSite($this->site());
        $rate = $this->get(TaxRateRepository::class)->rate('standard', 'CH', $settings->storagePids);
        self::assertGreaterThan(0, (float)$rate, 'precondition: the demo has a standard rate for CH');
        $expected = bcadd(bcmul('79.00', bcadd('1', bcdiv($rate, '100', 6), 6), 6), '0.005', 2);
        self::assertSame($expected . ' CHF', $this->items()['DEMO-MUEHLE-01']['price']);
    }

    #[Test]
    public function endpointOffByDefaultAndWithToken(): void
    {
        self::assertSame(404, $this->fetch()->getStatusCode(), 'off until commerce.feed.enabled');

        $this->changeSiteSettings(['feed' => ['enabled' => true]]);
        $response = $this->fetch();
        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('application/xml', $response->getHeaderLine('Content-Type'));
        self::assertSame('noindex', $response->getHeaderLine('X-Robots-Tag'));
        $xml = simplexml_load_string((string)$response->getBody());
        self::assertNotFalse($xml, 'well-formed XML');
        $items = $xml->channel->item;
        self::assertCount(count($this->items()), $items);
        $first = $items[0]->children('http://base.google.com/ns/1.0');
        self::assertNotSame('', (string)$first->id);
        self::assertMatchesRegularExpression('/^\d+\.\d{2} CHF$/', (string)$first->price);

        $csv = $this->fetch('csv');
        self::assertStringStartsWith('text/csv', $csv->getHeaderLine('Content-Type'));
        $lines = explode("\n", trim((string)$csv->getBody()));
        self::assertStringStartsWith("\xEF\xBB\xBFid,item_group_id,title,description,link", $lines[0]);
        self::assertCount(count($this->items()) + 1, $lines, 'header + one line per item (no line breaks inside cells)');

        self::assertSame(418, $this->fetch('json')->getStatusCode(), 'other paths go on to the page');

        $this->changeSiteSettings(['feed' => ['enabled' => true, 'token' => 's3cret']]);
        self::assertSame(404, $this->fetch()->getStatusCode(), 'without the token');
        self::assertSame(404, $this->fetch('xml', 'token=wrong')->getStatusCode());
        self::assertSame(200, $this->fetch('xml', 'token=s3cret')->getStatusCode());
    }
}
