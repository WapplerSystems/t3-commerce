<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Cart\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use WapplerSystems\Commerce\Cart\CartSession;

/**
 * Sets up CartSession for the request (after frontend authentication: the customer is known, a guest cart can be
 * merged on login) and writes the cart cookie into the response. No database access without cart cookie.
 */
final readonly class CartMiddleware implements MiddlewareInterface
{
    public function __construct(private CartSession $session) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->session->initialize($request);
        return $this->session->applyCookie($handler->handle($request));
    }
}
