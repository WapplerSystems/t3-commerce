<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Feed;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use WapplerSystems\Commerce\Store\StoreSettings;

/**
 * GET <language base>_commerce/feed/products.xml (Google Merchant Center RSS) and …/products.csv (price portals):
 * the product feed of the site in that language, e.g. /en/_commerce/feed/products.xml. Off until commerce.feed.enabled;
 * with commerce.feed.token only with ?token=<token> (otherwise 404, like a disabled feed). Built once per
 * commerce.feed.lifetime seconds and kept in the cache "ws_commerce_feed" (group pages: cache:flush empties it).
 */
final readonly class ProductFeedMiddleware implements MiddlewareInterface
{
    public const PATH = '_commerce/feed/products.';
    public const CACHE = 'ws_commerce_feed';

    public function __construct(
        private ProductFeedBuilder $builder,
        private ProductFeedWriter $writer,
        private CacheManager $caches,
    ) {}

    public static function url(SiteLanguage $language, string $format = 'xml'): string
    {
        return rtrim((string)$language->getBase(), '/') . '/' . self::PATH . $format;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $site = $request->getAttribute('site');
        $language = $request->getAttribute('language');
        if (!$site instanceof Site || !$language instanceof SiteLanguage) {
            return $handler->handle($request);
        }
        $prefix = rtrim($language->getBase()->getPath(), '/') . '/' . self::PATH;
        $path = $request->getUri()->getPath();
        if (!str_starts_with($path, $prefix) || !in_array($format = substr($path, strlen($prefix)), ['xml', 'csv'], true)) {
            return $handler->handle($request);
        }
        $settings = StoreSettings::of($site, $language->getLanguageId());
        $token = trim((string)$settings->get('commerce.feed.token', ''));
        if (!(bool)$settings->get('commerce.feed.enabled', false)
            || ($token !== '' && !hash_equals($token, (string)($request->getQueryParams()['token'] ?? '')))) {
            return new HtmlResponse('Not found', 404, ['X-Robots-Tag' => 'noindex']);
        }
        if (!in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return (new Response())->withStatus(405)->withHeader('Allow', 'GET, HEAD');
        }
        $cache = $this->caches->getCache(self::CACHE);
        $key = sha1($site->getIdentifier() . '|' . $language->getLanguageId() . '|' . $format);
        $body = $cache->get($key);
        if (!is_string($body)) {
            $body = $this->build($site, $language, $format);
            $cache->set($key, $body, [], max(60, (int)$settings->get('commerce.feed.lifetime', 3600)));
        }
        $response = new Response();
        $response->getBody()->write($body);
        return $response
            ->withHeader('Content-Type', $format === 'xml' ? 'application/xml; charset=utf-8' : 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'inline; filename="products-' . $language->getLocale()->getLanguageCode() . '.' . $format . '"')
            ->withHeader('X-Robots-Tag', 'noindex')
            ->withHeader('Cache-Control', 'public, max-age=900');
    }

    private function build(Site $site, SiteLanguage $language, string $format): string
    {
        $items = $this->builder->items($site, $language);
        if ($format === 'csv') {
            return $this->writer->csv($items);
        }
        $title = trim((string)($site->getConfiguration()['websiteTitle'] ?? '')) ?: $site->getBase()->getHost();
        return $this->writer->xml($items, $title, (string)$language->getBase(), $title . ' – ' . $language->getTitle());
    }
}
