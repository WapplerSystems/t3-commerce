<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Alert;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;

/**
 * Product alerts without a page (the detail page is cached):
 * - POST <site base>_commerce/alert/subscribe – the form of the detail page; answers JSON to the script of the page,
 *   a small page without JavaScript,
 * - GET …/alert/confirm/<uid>/<hmac> and …/alert/unsubscribe/<uid>/<hmac> – the links of the mails.
 */
final readonly class AlertMiddleware implements MiddlewareInterface
{
    public const PATH = '_commerce/alert/';

    public function __construct(
        private ProductAlertService $alerts,
        private LanguageServiceFactory $languageServiceFactory,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $site = $request->getAttribute('site');
        if (!$site instanceof Site) {
            return $handler->handle($request);
        }
        $path = $request->getUri()->getPath();
        $position = strpos($path, '/' . self::PATH);
        if ($position === false) {
            return $handler->handle($request);
        }
        $rest = substr($path, $position + strlen('/' . self::PATH));
        $language = $request->getAttribute('language');
        $language = $language instanceof SiteLanguage ? $language : $site->getDefaultLanguage();

        if ($rest === 'subscribe' && $request->getMethod() === 'POST') {
            return $this->subscribe($request, $site, $language);
        }
        if (preg_match('#^(confirm|unsubscribe)/(\d+)/([a-f0-9]{32})$#', $rest, $m)) {
            $alert = $m[1] === 'confirm' ? $this->alerts->confirm((int)$m[2], $m[3]) : $this->alerts->unsubscribe((int)$m[2], $m[3]);
            if ($alert !== null) {
                $language = $site->getLanguages()[(int)$alert['language']] ?? $language;
            }
            $key = $alert === null ? 'alert.page.invalid' : 'alert.page.' . $m[1];
            return $this->page($language, $key, $alert === null ? 404 : 200, (string)$site->getBase());
        }
        return $this->page($language, 'alert.page.invalid', 404, (string)$site->getBase());
    }

    private function subscribe(ServerRequestInterface $request, Site $site, SiteLanguage $language): ResponseInterface
    {
        $body = (array)$request->getParsedBody();
        $json = str_contains($request->getHeaderLine('Accept'), 'application/json');
        // honeypot: bots fill every field; answer as if it worked
        if (trim((string)($body['website'] ?? '')) !== '') {
            return $this->answer($json, $language, 'confirm', $this->back($request, $site));
        }
        $user = $request->getAttribute('frontend.user');
        $userRow = $user instanceof FrontendUserAuthentication && is_array($user->user) ? $user->user : [];
        $email = trim((string)($body['email'] ?? '')) ?: (string)($userRow['email'] ?? '');
        $result = $this->alerts->subscribe(
            $site,
            $language->getLanguageId(),
            (int)($body['product'] ?? 0),
            (string)($body['type'] ?? ''),
            $email,
            (int)($userRow['uid'] ?? 0),
            (string)($userRow['email'] ?? ''),
        );
        return $this->answer($json, $language, $result, $this->back($request, $site));
    }

    /** Back to the product page (Referer of the same host), else to the shop. */
    private function back(ServerRequestInterface $request, Site $site): string
    {
        $referer = $request->getHeaderLine('Referer');
        $host = $site->getBase()->getHost() ?: $request->getUri()->getHost();
        return $referer !== '' && parse_url($referer, PHP_URL_HOST) === $host && in_array(parse_url($referer, PHP_URL_SCHEME), ['http', 'https'], true)
            ? $referer
            : (string)$site->getBase();
    }

    private function answer(bool $json, SiteLanguage $language, string $result, string $back): ResponseInterface
    {
        $message = $this->label($language, 'alert.result.' . $result);
        $status = $result === 'invalid' ? 400 : 200;
        if ($json) {
            return (new JsonResponse(['result' => $result, 'message' => $message], $status))->withHeader('Cache-Control', 'no-store');
        }
        return $this->page($language, 'alert.result.' . $result, $status, $back);
    }

    /** A small page in the language of the alert: confirmed, unsubscribed, invalid link, result without JavaScript. */
    private function page(SiteLanguage $language, string $key, int $status, string $back): ResponseInterface
    {
        $title = htmlspecialchars($this->label($language, 'alert.page.title'));
        $text = htmlspecialchars($this->label($language, $key));
        $html = '<!DOCTYPE html><html lang="' . htmlspecialchars($language->getLocale()->getLanguageCode()) . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>' . $title . '</title></head>'
            . '<body style="font-family:system-ui,sans-serif;max-width:36rem;margin:4rem auto;padding:0 1rem;color:#1a1a1a;line-height:1.5">'
            . '<h1 style="font-size:1.4rem">' . $title . '</h1><p>' . $text . '</p><p><a href="' . htmlspecialchars($back) . '" style="color:#0b5cad">' . htmlspecialchars($this->label($language, 'alert.page.back')) . '</a></p></body></html>';
        return (new HtmlResponse($html, $status))
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Robots-Tag', 'noindex')
            ->withHeader('Referrer-Policy', 'no-referrer');
    }

    private function label(SiteLanguage $language, string $key): string
    {
        return $this->languageServiceFactory->createFromSiteLanguage($language)->sL('LLL:EXT:ws_commerce/Resources/Private/Language/locallang.xlf:' . $key) ?: $key;
    }
}
