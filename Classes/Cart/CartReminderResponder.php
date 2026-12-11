<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Cart;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * Links of the cart reminder mail:
 * - GET  <site base>_commerce/cart/remind/<token>: restores the cart in this browser and opens the cart page;
 * - GET/POST <site base>_commerce/cart/remind-stop/<token>: no reminders any more for the address (POST = one-click
 *   unsubscribe of the mail client, RFC 8058), answered with a short confirmation page.
 */
final readonly class CartReminderResponder
{
    public function __construct(
        private CartReminder $reminder,
        private CartSession $session,
        private LanguageServiceFactory $languageServiceFactory,
    ) {}

    public function matches(ServerRequestInterface $request): bool
    {
        $site = $request->getAttribute('site');
        return $site instanceof Site && $this->token($request, $site) !== null;
    }

    public function respond(ServerRequestInterface $request): ResponseInterface
    {
        /** @var Site $site */
        $site = $request->getAttribute('site');
        [$path, $token] = $this->token($request, $site);
        $headers = ['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex', 'Referrer-Policy' => 'no-referrer'];
        if ($path === CartReminder::PATH_STOP) {
            $done = $this->reminder->stop($token, $site);
            if ($request->getMethod() === 'POST') {
                return new HtmlResponse('', $done ? 200 : 404, $headers);
            }
            return new HtmlResponse($this->page($site, $done ? 'reminder.stopped' : 'reminder.invalid'), $done ? 200 : 404, $headers);
        }
        $cart = $request->getMethod() === 'GET' ? $this->reminder->findByToken($token, $site) : null;
        if ($cart === null) {
            return new HtmlResponse($this->page($site, 'reminder.invalid'), 404, $headers);
        }
        $this->session->adoptReminderCart($cart);
        $cartPid = (int)\WapplerSystems\Commerce\Store\StoreSettings::of($site)->get('commerce.cartPid', 0);
        $target = $cartPid > 0 ? (string)$site->getRouter()->generateUri($cartPid) : (string)$site->getBase();
        return new RedirectResponse($target, 303, $headers);
    }

    /** @return array{0: string, 1: string}|null path constant and token */
    private function token(ServerRequestInterface $request, Site $site): ?array
    {
        $path = $request->getUri()->getPath();
        $base = rtrim($site->getBase()->getPath(), '/') . '/';
        foreach ([CartReminder::PATH_RESTORE, CartReminder::PATH_STOP] as $prefix) {
            if (str_starts_with($path, $base . $prefix)) {
                $token = substr($path, strlen($base . $prefix));
                return preg_match('/^[a-f0-9]{64}$/', $token) ? [$prefix, $token] : [$prefix, ''];
            }
        }
        return null;
    }

    private function page(Site $site, string $key): string
    {
        $language = $site->getDefaultLanguage();
        $text = $this->languageServiceFactory->createFromSiteLanguage($language)->sL('LLL:EXT:ws_commerce/Resources/Private/Language/locallang.xlf:' . $key) ?: $key;
        $back = htmlspecialchars((string)$site->getBase());
        $title = htmlspecialchars((string)($site->getConfiguration()['websiteTitle'] ?? '') ?: $site->getBase()->getHost());
        return '<!DOCTYPE html><html lang="' . htmlspecialchars($language->getLocale()->getLanguageCode()) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>' . $title . '</title>'
            . '<style>body{font:1rem/1.5 system-ui,sans-serif;max-width:36rem;margin:4rem auto;padding:0 1rem;color:#1d1d1d;background:#fff}a{color:#0b57a4}</style></head>'
            . '<body><h1>' . $title . '</h1><p>' . htmlspecialchars($text) . '</p><p><a href="' . $back . '">' . $back . '</a></p></body></html>';
    }
}
