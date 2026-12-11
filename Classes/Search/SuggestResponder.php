<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Search;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\LanguageAspectFactory;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use WapplerSystems\Commerce\Catalog\CatalogRepository;
use WapplerSystems\Commerce\Catalog\ProductViewFactory;
use WapplerSystems\Commerce\Pricing\PriceContext;

/**
 * GET <site base>_commerce/search/suggest?q=<text>&language=<id> → suggestions while typing (search.js): up to six
 * products with link and price (the customer's price), and the categories with the most hits. No page is rendered;
 * texts and prices come from the database like on the search page. From two characters; Meilisearch down → empty
 * list (the search page itself still works).
 */
final readonly class SuggestResponder implements MiddlewareInterface
{
    public const PATH = '_commerce/search/suggest';

    public function __construct(
        private ProductSearch $search,
        private CatalogRepository $catalog,
        private ProductViewFactory $views,
        private Context $context,
        private LoggerInterface $logger,
    ) {}

    public static function path(Site $site): string
    {
        return rtrim($site->getBase()->getPath(), '/') . '/' . self::PATH;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $site = $request->getAttribute('site');
        if (!$site instanceof Site || $request->getUri()->getPath() !== self::path($site)) {
            return $handler->handle($request);
        }
        if ($request->getMethod() !== 'GET') {
            return (new JsonResponse(['error' => 'method not allowed'], 405))->withHeader('Allow', 'GET');
        }
        $params = $request->getQueryParams();
        $text = mb_substr(trim((string)($params['q'] ?? '')), 0, 100);
        $language = $this->language($site, (int)($params['language'] ?? 0));
        $this->context->setAspect('language', LanguageAspectFactory::createFromSiteLanguage($language));
        $payload = ['query' => $text, 'products' => [], 'categories' => []];
        if (mb_strlen($text) >= 2 && $this->search->isEnabled($site)) {
            try {
                $found = $this->search->suggest($site, $language, $text, (bool)\WapplerSystems\Commerce\Store\StoreSettings::of($site)->get('commerce.hideSoldOut', false));
                $payload['products'] = $this->products($site, $language, $found['uids']);
                $payload['categories'] = $found['categories'];
            } catch (\Throwable $e) {
                $this->logger->warning('Search suggestions failed: {message}', ['message' => $e->getMessage()]);
            }
        }
        // prices depend on the customer group: not for shared caches
        return (new JsonResponse($payload))
            ->withHeader('Cache-Control', 'private, max-age=60')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /** @return list<array{title: string, url: string, price: string}> */
    private function products(Site $site, SiteLanguage $language, array $uids): array
    {
        if ($uids === []) {
            return [];
        }
        $detailPid = (int)\WapplerSystems\Commerce\Store\StoreSettings::of($site)->get('commerce.detailPid', 0);
        $currency = (string)\WapplerSystems\Commerce\Store\StoreSettings::of($site)->get('commerce.currency', 'EUR') ?: 'EUR';
        $formatter = new \NumberFormatter((string)$language->getLocale(), \NumberFormatter::CURRENCY);
        $rows = $this->catalog->findByUids($uids);
        $result = [];
        foreach ($this->views->cards($rows, PriceContext::fromContext($this->context)) as $card) {
            $price = $card->price !== null ? $formatter->formatCurrency((float)$card->price->amount->toDecimalString(2), $currency) : '';
            $result[] = [
                'title' => $card->title,
                'url' => $detailPid > 0 ? (string)$site->getRouter()->generateUri($detailPid, [
                    '_language' => $language,
                    'tx_wscommerce_productdetail' => ['action' => 'show', 'controller' => 'Product', 'product' => $card->uid],
                ]) : '',
                'price' => $price === false ? '' : $price,
            ];
        }
        return $result;
    }

    private function language(Site $site, int $id): SiteLanguage
    {
        try {
            $language = $site->getLanguageById($id);
            return $language->isEnabled() ? $language : $site->getDefaultLanguage();
        } catch (\InvalidArgumentException) {
            return $site->getDefaultLanguage();
        }
    }
}
