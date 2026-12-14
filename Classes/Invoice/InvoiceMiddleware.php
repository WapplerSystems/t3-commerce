<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Invoice;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;
use WapplerSystems\Commerce\Order\OrderRepository;

/**
 * GET <site base>_commerce/invoice/<token>: the invoice of the order behind the confirmation link (same token, only
 * its hash is stored). GET <site base>_commerce/invoice/account/<order uid>: for the logged-in owner (customer account).
 * Printable HTML; with ".pdf" the ZUGFeRD PDF (PDF/A-3 with EN 16931 XML), with ".xml" the XRechnung – both only if
 * e-invoices are enabled and the seller data is complete. Never cached, not indexed, no referrer.
 */
final readonly class InvoiceMiddleware implements MiddlewareInterface
{
    public const PATH = '_commerce/invoice/';
    public const ACCOUNT = 'account/';
    public const CREDIT_NOTE = 'credit-note';

    public function __construct(
        private OrderRepository $orders,
        private InvoiceRenderer $renderer,
        private ZugferdPdfGenerator $zugferd,
        private \WapplerSystems\Commerce\Refund\CreditMemoRepository $memos,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $site = $request->getAttribute('site');
        if (!$site instanceof Site) {
            return $handler->handle($request);
        }
        $prefix = rtrim($site->getBase()->getPath(), '/') . '/' . self::PATH;
        $path = $request->getUri()->getPath();
        if (!str_starts_with($path, $prefix)) {
            return $handler->handle($request);
        }
        if ($request->getMethod() !== 'GET') {
            return $this->notFound(405);
        }
        // invoices come from an ERP: the shop shows none
        if (!InvoiceSettings::isEnabledFor($site)) {
            return $this->notFound(404);
        }
        $rest = substr($path, strlen($prefix));
        $format = 'html';
        if (preg_match('/\.(pdf|xml)$/', $rest, $m)) {
            $format = $m[1];
            $rest = substr($rest, 0, -4);
        }
        // …/credit-note/<n>: the n-th credit memo of the order (without n: the latest)
        $creditNote = null;
        if (preg_match('#/' . self::CREDIT_NOTE . '(?:/(\d{1,4}))?$#', $rest, $m)) {
            $creditNote = isset($m[1]) ? (int)$m[1] : 0;
            $rest = substr($rest, 0, -strlen($m[0]));
        }
        if (str_starts_with($rest, self::ACCOUNT)) {
            $uid = substr($rest, strlen(self::ACCOUNT));
            $user = $request->getAttribute('frontend.user');
            $feUser = $user instanceof FrontendUserAuthentication && is_array($user->user) ? (int)($user->user['uid'] ?? 0) : 0;
            $order = ctype_digit($uid) ? $this->orders->findForCustomer((int)$uid, $feUser, $site->getIdentifier()) : null;
        } else {
            $order = $this->orders->findByToken($rest);
            $order = $order !== null && (string)$order['site'] === $site->getIdentifier() ? $order : null;
        }
        if ($order === null) {
            return $this->notFound(404);
        }
        $memo = null;
        if ($creditNote !== null) {
            $memos = $this->memos->findForOrder((int)$order['uid']);
            $memo = $creditNote > 0 ? $this->memos->findBySequence((int)$order['uid'], $creditNote) : ($memos !== [] ? end($memos) : null);
            if ($memo === null) {
                return $this->notFound(404);
            }
        }
        $eInvoice = EInvoiceBuilder::isEnabledFor($site);
        if ($format !== 'html') {
            // the PDF always (plain or ZUGFeRD), the XRechnung only with e-invoice
            if ($format === 'xml' && !$eInvoice) {
                return $this->notFound(404);
            }
            $body = $format === 'pdf' ? $this->zugferd->pdf($order, $site, $memo) : $this->zugferd->xrechnung($order, $site, $memo);
            return (new Response())
                ->withHeader('Content-Type', $format === 'pdf' ? 'application/pdf' : 'application/xml; charset=utf-8')
                ->withHeader('Content-Disposition', ($format === 'pdf' ? 'inline' : 'attachment') . '; filename="' . ZugferdPdfGenerator::fileName($order, $format === 'pdf' ? 'pdf' : 'xrechnung.xml', $memo) . '"')
                ->withHeader('Cache-Control', 'no-store, private')
                ->withHeader('X-Robots-Tag', 'noindex')
                ->withHeader('Referrer-Policy', 'no-referrer')
                ->withBody((new StreamFactory())->createStream($body));
        }
        $pdfUrl = $request->getUri()->getPath() . '.pdf';
        return (new HtmlResponse($this->renderer->render($order, $site, $request, false, $pdfUrl, $memo)))
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex')
            ->withHeader('Referrer-Policy', 'no-referrer');
    }

    public static function url(Site $site, string $tokenOrAccountPath): string
    {
        return rtrim((string)$site->getBase(), '/') . '/' . self::PATH . $tokenOrAccountPath;
    }

    private function notFound(int $status): ResponseInterface
    {
        return (new HtmlResponse('<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex"><title>404</title></head><body><p>Not found.</p></body></html>', $status))
            ->withHeader('Cache-Control', 'no-store');
    }
}
