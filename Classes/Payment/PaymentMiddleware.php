<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Site\Entity\Site;
use WapplerSystems\Commerce\Payment\Provider\TestProvider;

/**
 * Endpoints of the online payment, before the page resolver (no page, no cHash):
 *
 * - GET  <base>_commerce/payment/return/<order token>   back from the provider: check, then to the confirmation page
 * - GET  <base>_commerce/payment/cancel/<order token>   payment canceled: to the confirmation page (retry offered)
 * - POST <base>_commerce/payment/retry/<order token>    new attempt (button on the confirmation page)
 * - POST <base>_commerce/payment/webhook/<provider>     server-to-server notification
 * - GET/POST <base>_commerce/payment/test/<reference>   payment page of the test provider (only when enabled)
 */
final readonly class PaymentMiddleware implements MiddlewareInterface
{
    public function __construct(
        private PaymentService $payments,
        private PaymentTransactionRepository $transactions,
        private TestProvider $testProvider,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $site = $request->getAttribute('site');
        if (!$site instanceof Site) {
            return $handler->handle($request);
        }
        $prefix = rtrim($site->getBase()->getPath(), '/') . '/' . PaymentService::PATH;
        $path = $request->getUri()->getPath();
        if (!str_starts_with($path, $prefix)) {
            return $handler->handle($request);
        }
        [$action, $value] = array_pad(explode('/', substr($path, strlen($prefix)), 2), 2, '');
        $method = $request->getMethod();

        return match (true) {
            $action === 'return' && $method === 'GET' => $this->toConfirmation($site, $value, $this->payments->handleReturn($value, $request) !== null),
            $action === 'cancel' && $method === 'GET' => $this->toConfirmation($site, $value, $this->payments->handleCancel($value) !== null),
            $action === 'retry' && $method === 'POST' && $this->sameOrigin($request) => $this->retry($site, $value, $request),
            $action === 'webhook' && $method === 'POST' => (new Response())->withStatus($this->payments->handleWebhook($value, $request)),
            $action === 'test' && TestProvider::enabled() => $this->testPage($site, $value, $request),
            default => (new HtmlResponse('Not found', 404))->withHeader('Cache-Control', 'no-store'),
        };
    }

    private function retry(Site $site, string $token, ServerRequestInterface $request): ResponseInterface
    {
        $result = $this->payments->retry($token, $site, $request);
        return $result->redirectUrl !== null
            ? new RedirectResponse($result->redirectUrl, 303)
            : $this->toConfirmation($site, $token, true);
    }

    /** Confirmation page of the checkout plugin (the link the customer also has from the mail). */
    private function toConfirmation(Site $site, string $token, bool $found): ResponseInterface
    {
        $checkoutPid = (int)\WapplerSystems\Commerce\Store\StoreSettings::of($site)->get('commerce.checkoutPid', 0);
        if (!$found || $checkoutPid <= 0) {
            return (new HtmlResponse('Not found', 404))->withHeader('Cache-Control', 'no-store');
        }
        $uri = $site->getRouter()->generateUri($checkoutPid, ['tx_wscommerce_checkout' => ['action' => 'confirmation', 'controller' => 'Checkout', 'order' => $token]]);
        return (new RedirectResponse((string)$uri, 303))->withHeader('Referrer-Policy', 'no-referrer')->withHeader('Cache-Control', 'no-store');
    }

    /** A foreign Origin may not start payments in the customer's name. */
    private function sameOrigin(ServerRequestInterface $request): bool
    {
        $origin = $request->getHeaderLine('Origin');
        return $origin === '' || $origin === 'null' || strcasecmp(rtrim($origin, '/'), $request->getUri()->getScheme() . '://' . $request->getUri()->getAuthority()) === 0;
    }

    /** Simulated hosted payment page. */
    private function testPage(Site $site, string $reference, ServerRequestInterface $request): ResponseInterface
    {
        $transaction = $this->transactions->findByReference(TestProvider::IDENTIFIER, $reference);
        if ($transaction === null) {
            return new HtmlResponse('Unknown payment', 404);
        }
        $payload = $this->testProvider->payload($transaction);
        if ($request->getMethod() === 'POST') {
            $choice = (string)($request->getParsedBody()['choice'] ?? '');
            $webhookUrl = PaymentService::url($site, 'webhook', TestProvider::IDENTIFIER);
            switch ($choice) {
                case 'pay':
                    $this->testProvider->setState($transaction, 'paid');
                    return new RedirectResponse((string)$payload['returnUrl'], 303);
                case 'pay-webhook':
                    // the customer closes the window; only the provider's notification books the payment
                    $this->testProvider->setState($transaction, 'paid');
                    $this->payments->handleWebhook(TestProvider::IDENTIFIER, $this->testProvider->webhookRequest($webhookUrl, $reference, 'paid'));
                    return new HtmlResponse($this->page('Zahlung ausgeführt. Sie können dieses Fenster schliessen.', $payload, ''));
                case 'fail':
                    $this->testProvider->setState($transaction, 'failed');
                    return new RedirectResponse((string)$payload['returnUrl'], 303);
                case 'cancel':
                    return new RedirectResponse((string)$payload['cancelUrl'], 303);
            }
        }
        return (new HtmlResponse($this->page('', $payload, (string)$request->getUri()->getPath())))->withHeader('Cache-Control', 'no-store');
    }

    private function page(string $message, array $payload, string $action): string
    {
        $e = static fn($v) => htmlspecialchars((string)$v);
        $buttons = $action === '' ? '' : '<form method="post" action="' . $e($action) . '">'
            . '<button name="choice" value="pay">Bezahlen</button> '
            . '<button name="choice" value="pay-webhook">Bezahlen, ohne Rückkehr (nur Webhook)</button> '
            . '<button name="choice" value="fail">Zahlung schlägt fehl</button> '
            . '<button name="choice" value="cancel">Abbrechen</button></form>';
        return '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>Testzahlung</title>'
            . '<style>body{font-family:system-ui,sans-serif;max-width:40rem;margin:3rem auto;padding:0 1rem;color:#1a1a1a}.banner{background:#8a5a00;color:#fff;padding:.5rem 1rem;border-radius:4px}button{font:inherit;margin:.25rem 0;padding:.5rem 1rem;cursor:pointer}</style></head>'
            . '<body><p class="banner">TESTZAHLUNG – kein echtes Geld</p><h1>Bestellung ' . $e($payload['orderNumber'] ?? '') . '</h1>'
            . '<p>Betrag: <strong>' . $e($payload['amount'] ?? '') . ' ' . $e($payload['currency'] ?? '') . '</strong></p>'
            . ($message !== '' ? '<p>' . $e($message) . '</p>' : '') . $buttons . '</body></html>';
    }
}
