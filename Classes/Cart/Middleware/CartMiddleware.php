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
 * merged on login), answers the cart summary endpoint and the links of the cart reminder mail and writes the cart cookie into the response.
 * No database access without cart cookie or login.
 */
final readonly class CartMiddleware implements MiddlewareInterface
{
    public function __construct(
        private CartSession $session,
        private CartSummaryResponder $summary,
        private \WapplerSystems\Commerce\Cart\CartReminderResponder $reminder,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->session->initialize($request);
        $response = match (true) {
            $this->summary->matches($request) => $this->summary->respond($request),
            // links of the cart reminder mail: restore the cart (sets the cookie below) or unsubscribe
            $this->reminder->matches($request) => $this->reminder->respond($request),
            default => $handler->handle($request),
        };
        return $this->session->applyCookie($response);
    }
}
