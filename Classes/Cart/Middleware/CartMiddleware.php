<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Cart\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use WapplerSystems\Commerce\Cart\CartSession;
use WapplerSystems\Commerce\Cart\CartSummaryResponder;

/**
 * Sets up CartSession for the request (after frontend authentication: the customer is known, a guest cart can be
 * merged on login), answers the cart summary endpoint and writes the cart cookie into the response.
 * No database access without cart cookie or login.
 */
final readonly class CartMiddleware implements MiddlewareInterface
{
    public function __construct(
        private CartSession $session,
        private CartSummaryResponder $summary,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->session->initialize($request);
        $response = $this->summary->matches($request) ? $this->summary->respond($request) : $handler->handle($request);
        return $this->session->applyCookie($response);
    }
}
