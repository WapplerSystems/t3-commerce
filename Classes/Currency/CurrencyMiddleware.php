<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Currency;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;

/**
 * <site language base>_commerce/currency: the store's display currencies and rates as JSON for currency.js – a
 * separate request, so the cached catalog pages never carry old rates. Cached by browsers for an hour.
 */
final readonly class CurrencyMiddleware implements MiddlewareInterface
{
    public const PATH = '_commerce/currency';

    public function __construct(
        private CurrencyService $currencies,
        private LanguageServiceFactory $languageServiceFactory,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $site = $request->getAttribute('site');
        if (!$site instanceof Site || !str_ends_with(rtrim($request->getUri()->getPath(), '/'), '/' . self::PATH)) {
            return $handler->handle($request);
        }
        $language = $request->getAttribute('language');
        $language = $language instanceof SiteLanguage ? $language : $site->getDefaultLanguage();
        $rates = $this->currencies->rates($site);
        $ls = $this->languageServiceFactory->createFromSiteLanguage($language);
        return (new JsonResponse($rates + [
            'note' => sprintf($ls->sL('LLL:EXT:ws_commerce/Resources/Private/Language/locallang.xlf:currency.note') ?: '%s', $rates['base']),
        ]))->withHeader('Cache-Control', 'public, max-age=3600');
    }
}
