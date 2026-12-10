<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Download;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use WapplerSystems\Commerce\Product\DownloadableLinkRepository;

/**
 * GET <site base>_commerce/download/<token>: delivers a bought file. The token is checked, the download counted in
 * one UPDATE (limit, expiry, revoked), then the file is streamed from its FAL storage as attachment.
 * HEAD answers without counting (download managers probe first). The file should lie in a non-public storage:
 * otherwise it is also reachable by its plain URL – that is logged as a warning.
 */
final readonly class DownloadMiddleware implements MiddlewareInterface
{
    public function __construct(
        private DownloadService $downloads,
        private DownloadableLinkRepository $links,
        private LanguageServiceFactory $languageServiceFactory,
        private LoggerInterface $logger,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $site = $request->getAttribute('site');
        if (!$site instanceof Site) {
            return $handler->handle($request);
        }
        $prefix = rtrim($site->getBase()->getPath(), '/') . '/' . DownloadService::PATH;
        $path = $request->getUri()->getPath();
        if (!str_starts_with($path, $prefix)) {
            return $handler->handle($request);
        }
        if (!in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return $this->error($site, 405, 'invalid');
        }

        $purchase = $this->downloads->findByToken(substr($path, strlen($prefix)));
        if ($purchase === null) {
            return $this->error($site, 404, 'invalid');
        }
        $reference = $this->links->file((int)$purchase['link']);
        if ($reference === null) {
            $this->logger->error('Download {purchase}: link {link} has no file', ['purchase' => $purchase['uid'], 'link' => $purchase['link']]);
            return $this->error($site, 404, 'missing');
        }
        $file = $reference->getOriginalFile();
        if ($request->getMethod() === 'GET') {
            $result = $this->downloads->consume($purchase);
            if ($result !== 'ok') {
                return $this->error($site, $result === 'revoked' ? 404 : 410, $result);
            }
        }
        if ($file->getStorage()->isPublic()) {
            $this->logger->warning('Download {purchase}: file {file} is in a public storage and reachable without purchase', ['purchase' => $purchase['uid'], 'file' => $file->getCombinedIdentifier()]);
        }
        $response = $file->getStorage()->streamFile($file, true, $file->getName());
        $response = $response
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Robots-Tag', 'noindex')
            ->withHeader('Referrer-Policy', 'no-referrer');
        return $request->getMethod() === 'HEAD' ? $response->withBody((new HtmlResponse(''))->getBody()) : $response;
    }

    /** A small page in the site's default language: invalid link, missing file, expired, limit reached. */
    private function error(Site $site, int $status, string $reason): ResponseInterface
    {
        $language = $site->getDefaultLanguage();
        $ls = $this->languageServiceFactory->createFromSiteLanguage($language);
        $ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang.xlf:download.error.';
        $title = htmlspecialchars($ls->sL($ll . 'title') ?: 'Download');
        $text = htmlspecialchars($ls->sL($ll . $reason) ?: $reason);
        $html = '<!DOCTYPE html><html lang="' . htmlspecialchars($language->getLocale()->getLanguageCode()) . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>' . $title . '</title></head>'
            . '<body style="font-family:system-ui,sans-serif;max-width:36rem;margin:4rem auto;padding:0 1rem;color:#1a1a1a;line-height:1.5">'
            . '<h1 style="font-size:1.4rem">' . $title . '</h1><p>' . $text . '</p></body></html>';
        return (new HtmlResponse($html, $status))
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Robots-Tag', 'noindex')
            ->withHeader('Referrer-Policy', 'no-referrer');
    }
}
