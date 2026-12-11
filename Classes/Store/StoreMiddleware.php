<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Store;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;

/** Sets the store aspect (site of the request) before any commerce middleware or plugin runs. */
final readonly class StoreMiddleware implements MiddlewareInterface
{
    public function __construct(private Context $context) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $site = $request->getAttribute('site');
        $language = $request->getAttribute('language');
        if ($site instanceof Site) {
            $this->context->setAspect(StoreAspect::NAME, new StoreAspect(
                $site->getIdentifier(),
                $language instanceof SiteLanguage ? $language->getLanguageId() : 0,
            ));
        }
        return $handler->handle($request);
    }
}
