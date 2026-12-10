<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Cart;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Cookie;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;
use WapplerSystems\Commerce\Cart\Event\CartChangedEvent;

/**
 * Which cart belongs to the current visitor. Set up per request by CartMiddleware.
 *
 * - Guest: random 256-bit token in the cookie "wsc_cart" (HttpOnly, SameSite=Lax, Secure on https); the database
 *   holds only its sha256, so a database leak does not reveal usable tokens.
 * - Logged-in customer: the cart of the fe_user (per site); no cookie needed.
 * - On the first request after login a guest cart is merged into the customer's cart (or becomes it), the cookie
 *   is removed. After logout the customer cart stays with the account, the guest starts empty (Magento behaviour).
 *
 * SameSite=Lax keeps the cookie off cross-site POSTs, which is the CSRF protection of the cart forms.
 */
final class CartSession
{
    public const COOKIE = 'wsc_cart';
    private const COOKIE_DAYS = 30;

    private string $token = '';
    private int $feUser = 0;
    private string $site = '';
    private bool $https = false;
    private bool $sendCookie = false;
    private bool $expireCookie = false;
    private ?array $cart = null;
    private bool $looked = false;

    public function __construct(
        private readonly CartRepository $repository,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {}

    public function initialize(ServerRequestInterface $request): void
    {
        $this->token = '';
        $this->sendCookie = $this->expireCookie = false;
        $this->cart = null;
        $this->looked = false;

        $site = $request->getAttribute('site');
        $this->site = $site instanceof Site ? $site->getIdentifier() : '';
        $normalizedParams = $request->getAttribute('normalizedParams');
        $this->https = $normalizedParams instanceof NormalizedParams && $normalizedParams->isHttps();
        $user = $request->getAttribute('frontend.user');
        $this->feUser = $user instanceof FrontendUserAuthentication && is_array($user->user) ? (int)($user->user['uid'] ?? 0) : 0;

        $cookie = (string)($request->getCookieParams()[self::COOKIE] ?? '');
        if (preg_match('/^[a-f0-9]{64}$/', $cookie)) {
            $this->token = $cookie;
        } elseif ($cookie !== '') {
            $this->expireCookie = true;
        }

        if ($this->feUser > 0 && $this->token !== '') {
            $this->adoptGuestCart();
        }
    }

    /** The visitor's cart, or null if there is none yet (nothing is created). */
    public function getCart(): ?array
    {
        if (!$this->looked) {
            $this->looked = true;
            $this->cart = $this->feUser > 0
                ? $this->repository->findUserCart($this->feUser, $this->site)
                : $this->repository->findGuestCart($this->hash(), $this->site);
            if ($this->cart === null && $this->token !== '' && $this->feUser === 0) {
                // cookie of a cart that was cleaned up: drop it
                $this->expireCookie = true;
            }
        }
        return $this->cart;
    }

    /** The visitor's cart, created on first use (adding the first product). */
    public function getOrCreateCart(): array
    {
        $cart = $this->getCart();
        if ($cart !== null) {
            return $cart;
        }
        if ($this->feUser === 0) {
            $this->token = bin2hex(random_bytes(32));
            $this->sendCookie = true;
            $this->expireCookie = false;
        }
        $uid = $this->repository->create($this->hash(), $this->feUser, $this->site);
        $this->cart = $this->feUser > 0
            ? $this->repository->findUserCart($this->feUser, $this->site)
            : $this->repository->findGuestCart($this->hash(), $this->site);
        $this->looked = true;
        return $this->cart ?? throw new \RuntimeException(sprintf('Cart %d not found after creation', $uid), 1765400020);
    }

    /**
     * Link of a cart reminder: a guest cart becomes the cart of this browser (a new cookie token – the old cookie of
     * another device stops matching); a customer cart needs the customer's login and is not touched. An own cart of
     * this browser is merged into it, nothing gets lost.
     */
    public function adoptReminderCart(array $cart): void
    {
        if ((int)$cart['fe_user'] > 0 || (string)$cart['site'] !== $this->site) {
            return;
        }
        $own = $this->feUser > 0 ? $this->repository->findUserCart($this->feUser, $this->site) : $this->getCart();
        if ($this->feUser > 0) {
            if ($own === null) {
                $this->repository->assignToUser((int)$cart['uid'], $this->feUser);
            } elseif ((int)$own['uid'] !== (int)$cart['uid']) {
                $this->repository->merge((int)$cart['uid'], (int)$own['uid']);
            }
        } else {
            if ($own !== null && (int)$own['uid'] !== (int)$cart['uid']) {
                $this->repository->merge((int)$own['uid'], (int)$cart['uid']);
            }
            $this->token = bin2hex(random_bytes(32));
            $this->repository->setTokenHash((int)$cart['uid'], $this->hash());
            $this->sendCookie = true;
            $this->expireCookie = false;
        }
        $this->cart = null;
        $this->looked = false;
    }

    /** After a change: the cookie lifetime starts again. */
    public function changed(): void
    {
        if ($this->feUser === 0 && $this->token !== '') {
            $this->sendCookie = true;
        }
    }

    /** The cart was turned into an order and deleted: no cart any more, and the guest cookie goes. */
    public function forget(): void
    {
        $this->cart = null;
        $this->looked = true;
        if ($this->feUser === 0 && $this->token !== '') {
            $this->token = '';
            $this->sendCookie = false;
            $this->expireCookie = true;
        }
    }

    public function getSite(): string
    {
        return $this->site;
    }

    public function applyCookie(ResponseInterface $response): ResponseInterface
    {
        if ($this->sendCookie && $this->token !== '') {
            return $response->withAddedHeader('Set-Cookie', (string)$this->cookie($this->token, time() + self::COOKIE_DAYS * 86400));
        }
        if ($this->expireCookie) {
            return $response->withAddedHeader('Set-Cookie', (string)$this->cookie('', 1));
        }
        return $response;
    }

    private function adoptGuestCart(): void
    {
        $guest = $this->repository->findGuestCart($this->hash(), $this->site);
        $this->expireCookie = true;
        $this->token = '';
        if ($guest === null) {
            return;
        }
        $own = $this->repository->findUserCart($this->feUser, $this->site);
        if ($own === null) {
            $this->repository->assignToUser((int)$guest['uid'], $this->feUser);
            $cart = (int)$guest['uid'];
        } else {
            $this->repository->merge((int)$guest['uid'], (int)$own['uid']);
            $cart = (int)$own['uid'];
        }
        $this->eventDispatcher->dispatch(new CartChangedEvent($cart, 'merge'));
    }

    private function hash(): string
    {
        return $this->token === '' ? '' : hash('sha256', $this->token);
    }

    private function cookie(string $value, int $expire): Cookie
    {
        return Cookie::create(self::COOKIE, $value, $expire, '/', null, $this->https, true, false, Cookie::SAMESITE_LAX);
    }
}
