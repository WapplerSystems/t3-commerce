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
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;
use WapplerSystems\Commerce\Order\OrderRepository;
use WapplerSystems\Commerce\Product\DownloadableLinkRepository;

/**
 * GET <site base>_commerce/download/<token>: delivers a bought file. The token is checked, the download counted in
 * one UPDATE (limit, expiry, revoked), then the file is streamed from its FAL storage as attachment.
 * HEAD answers without counting (download managers probe first). The file should lie in a non-public storage:
 * otherwise it is also reachable by its plain URL – that is logged as a warning.
 *
 * POST <site base>_commerce/download/account/<purchase uid>: the same from the customer account, without token – the
 * logged-in customer must own the order. POST only (a link on a foreign page cannot use up a download: the login
 * cookie is SameSite=Lax), and a foreign Origin is refused.
 */
final readonly class DownloadMiddleware implements MiddlewareInterface
{
    public const ACCOUNT = 'account/';
    public const SAMPLE = 'sample/';

    public function __construct(
        private DownloadService $downloads,
        private DownloadableLinkRepository $links,
        private OrderRepository $orders,
        private \WapplerSystems\Commerce\Product\ProductRowRepository $products,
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
        $rest = substr($path, strlen($prefix));
        if (str_starts_with($rest, self::SAMPLE)) {
            return $this->sample($request, $site, substr($rest, strlen(self::SAMPLE)));
        }
        if (str_starts_with($rest, self::ACCOUNT)) {
            return $this->fromAccount($request, $site, substr($rest, strlen(self::ACCOUNT)));
        }
        if (!in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return $this->error($site, 405, 'invalid');
        }

        $purchase = $this->downloads->findByToken($rest);
        if ($purchase === null) {
            return $this->error($site, 404, 'invalid');
        }
        return $this->deliver($request, $site, $purchase);
    }

    /**
     * The free sample of a link of a visible product, also from a non-public storage (the bought file and its sample
     * may lie in the same protected folder). Not counted, cacheable for a short time.
     */
    private function sample(ServerRequestInterface $request, Site $site, string $uid): ResponseInterface
    {
        if (!in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return $this->error($site, 405, 'invalid');
        }
        $link = ctype_digit($uid) ? $this->links->findByUid((int)$uid) : null;
        if ($link === null || (int)$link['deleted'] === 1 || (int)($link['hidden'] ?? 0) === 1
            || $this->products->findByUid((int)$link['product']) === null
            || ($reference = $this->links->sample((int)$link['uid'])) === null) {
            return $this->error($site, 404, 'invalid');
        }
        $file = $reference->getOriginalFile();
        $response = $file->getStorage()->streamFile($file, false, $file->getName())
            ->withHeader('Cache-Control', 'public, max-age=3600')
            ->withHeader('X-Robots-Tag', 'noindex');
        return $request->getMethod() === 'HEAD' ? $response->withBody((new HtmlResponse(''))->getBody()) : $response;
    }

    private function fromAccount(ServerRequestInterface $request, Site $site, string $uid): ResponseInterface
    {
        if ($request->getMethod() !== 'POST') {
            return $this->error($site, 405, 'invalid');
        }
        $origin = $request->getHeaderLine('Origin');
        if ($origin !== '' && $origin !== 'null' && strcasecmp(rtrim($origin, '/'), $request->getUri()->getScheme() . '://' . $request->getUri()->getAuthority()) !== 0) {
            return $this->error($site, 403, 'invalid');
        }
        $user = $request->getAttribute('frontend.user');
        $feUser = $user instanceof FrontendUserAuthentication && is_array($user->user) ? (int)($user->user['uid'] ?? 0) : 0;
        $purchase = ctype_digit($uid) && $feUser > 0 ? $this->downloads->findByUid((int)$uid) : null;
        if ($purchase === null || $this->orders->findForCustomer((int)$purchase['order_uid'], $feUser, $site->getIdentifier()) === null) {
            return $this->error($site, 404, 'invalid');
        }
        return $this->deliver($request, $site, $purchase);
    }

    /** @param array<string, mixed> $purchase */
    private function deliver(ServerRequestInterface $request, Site $site, array $purchase): ResponseInterface
    {
        $reference = $this->links->file((int)$purchase['link']);
        if ($reference === null) {
            $this->logger->error('Download {purchase}: link {link} has no file', ['purchase' => $purchase['uid'], 'link' => $purchase['link']]);
            return $this->error($site, 404, 'missing');
        }
        $file = $reference->getOriginalFile();
        if ($request->getMethod() !== 'HEAD') {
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
