<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Order;

use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\Mime\Address;
use TYPO3\CMS\Core\Mail\FluidEmail;
use TYPO3\CMS\Core\Mail\MailerInterface;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Utility\MailUtility;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;

/**
 * Mails about an order, always in the language of the order (also when sent from the backend: the templates get
 * languageKey and locale instead of relying on the request).
 *
 * - OrderConfirmation: customer + copy to the shop (commerce.mail.shopEmail)
 * - OrderShipped, OrderCanceled, PaymentReceived: customer, sent from the backend module on request
 * - DownloadsReady: customer, the download links after payment (or new links from the backend)
 *
 * Templates: EXT:ws_commerce/Resources/Private/Templates/Email/<Name>.fluid.(html|txt), registered in
 * $GLOBALS['TYPO3_CONF_VARS']['MAIL']['templateRootPaths'] – override them there with a higher key.
 */
final class OrderMailer
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly \Psr\EventDispatcher\EventDispatcherInterface $eventDispatcher,
    ) {}

    /**
     * @param array<string, mixed> $order
     * @param list<array<string, mixed>> $items
     */
    public function sendConfirmation(array $order, array $items, CheckoutSettings $settings, Site $site, string $invoiceUrl = ''): void
    {
        // the invoice link carries the customer's token: not in the shop copy
        $this->send('OrderConfirmation', $order, $items, $settings, $site, false, '', ['invoiceUrl' => $invoiceUrl]);
        if ($settings->shopEmail !== '') {
            $this->send('OrderConfirmation', $order, $items, $settings, $site, true);
        }
    }

    /**
     * To the shop address: products that fell to or below the low-stock threshold with an order.
     *
     * @param list<array{uid: int, title: string, sku: string, stock: int}> $products
     */
    public function sendLowStock(array $products, CheckoutSettings $settings, Site $site): void
    {
        if ($settings->shopEmail === '') {
            return;
        }
        $this->send('LowStock', ['order_language' => 0, 'email' => $settings->shopEmail, 'billing_first_name' => '', 'billing_last_name' => ''], [], $settings, $site, true, '', ['products' => $products, 'threshold' => $settings->lowStockThreshold]);
    }

    /**
     * The confirmation once more, to the customer only (lost mail, typo in the spam filter) – from the order module.
     *
     * @param array<string, mixed> $order
     * @param list<array<string, mixed>> $items
     */
    public function resendConfirmation(array $order, array $items, CheckoutSettings $settings, Site $site): void
    {
        $this->send('OrderConfirmation', $order, $items, $settings, $site, false);
    }

    /**
     * @param 'OrderShipped'|'OrderCanceled'|'PaymentReceived' $template
     * @param array<string, mixed> $order
     * @param list<array<string, mixed>> $items
     */
    public function sendStatusMail(string $template, array $order, array $items, CheckoutSettings $settings, Site $site, string $comment = ''): void
    {
        $this->send($template, $order, $items, $settings, $site, false, $comment);
    }

    /**
     * A shipment: the shipped pieces, carrier and tracking link; $complete = nothing left to ship.
     *
     * @param array<string, mixed> $shipment with "items" and "trackingUrl"
     */
    public function sendShipment(array $order, array $shipment, bool $complete, CheckoutSettings $settings, Site $site): void
    {
        $this->send('OrderShipment', $order, $shipment['items'], $settings, $site, false, (string)$shipment['comment'], ['shipment' => $shipment, 'complete' => $complete]);
    }

    /**
     * @param array<string, mixed> $order
     * @param list<array<string, mixed>> $downloads purchase rows plus "url"
     */
    public function sendDownloads(array $order, array $downloads, CheckoutSettings $settings, Site $site): void
    {
        $this->send('DownloadsReady', $order, [], $settings, $site, false, '', ['downloads' => $downloads]);
    }

    /**
     * The credit memo to the customer, with the ZUGFeRD PDF when given.
     *
     * @param array<string, mixed> $memo
     * @param list<array<string, mixed>> $memoItems
     * @param array{body: string, name: string}|null $pdf
     */
    public function sendCreditMemo(array $order, array $memo, array $memoItems, CheckoutSettings $settings, Site $site, string $url, ?array $pdf): void
    {
        $this->send('CreditMemo', $order, $memoItems, $settings, $site, false, (string)$memo['comment'], ['memo' => $memo, 'memoUrl' => $url], $pdf !== null ? [$pdf] : []);
    }

    /**
     * The invoice as its own mail, with the PDF (commerce.invoice.send = paid / shipped).
     *
     * @param list<array<string, mixed>> $items
     * @param array{body: string, name: string} $pdf
     */
    public function sendInvoice(array $order, array $items, CheckoutSettings $settings, Site $site, string $url, array $pdf): void
    {
        $this->send('Invoice', $order, $items, $settings, $site, false, '', ['invoiceUrl' => $url], [$pdf]);
    }

    /**
     * Return request steps: to the customer (requested, approved, rejected) or, for a new request, to the shop.
     *
     * @param array<string, mixed> $return with "lines"
     */
    public function sendReturn(array $order, array $return, CheckoutSettings $settings, Site $site, bool $forShop): void
    {
        $this->send('ReturnStatus', $order, $return['lines'], $settings, $site, $forShop, $forShop ? (string)$return['comment'] : (string)$return['answer'], ['return' => $return]);
    }

    /**
     * Withdrawal: acknowledgement of receipt to the consumer (content, date and time – durable medium) or the declaration
     * to the shop. $order is the order or, without a match, name/e-mail/number as entered.
     *
     * @param array<string, mixed> $withdrawal
     */
    public function sendWithdrawal(array $order, array $withdrawal, CheckoutSettings $settings, Site $site, bool $forShop): void
    {
        $this->send('Withdrawal', $order, [], $settings, $site, $forShop, (string)$withdrawal['statement'], ['withdrawal' => $withdrawal]);
    }

    /**
     * Quote request: confirmation to the customer or the request to the shop.
     *
     * @param array<string, mixed> $quote with "items"
     */
    public function sendQuote(array $order, array $quote, CheckoutSettings $settings, Site $site, bool $forShop): void
    {
        $this->send('QuoteRequest', $order, $quote['items'], $settings, $site, $forShop, (string)$quote['comment'], ['quote' => $quote]);
    }

    /**
     * Mails of product alerts (confirmation of the address, back in stock, lower price) – no order: the recipient and
     * the language stand in for it.
     *
     * @param 'ProductAlertConfirm'|'ProductAlert' $template
     * @param array<string, mixed> $variables product, alert, productUrl, confirmUrl / unsubscribeUrl, …
     */
    public function sendProductAlert(string $template, string $email, int $languageId, array $variables, Site $site): void
    {
        $recipient = ['email' => $email, 'order_language' => $languageId, 'billing_first_name' => '', 'billing_last_name' => ''];
        $this->send($template, $recipient, [], CheckoutSettings::fromSite($site, $languageId), $site, false, '', $variables);
    }

    /** @param list<array{body: string, name: string}> $attachments PDF files */
    private function send(string $template, array $order, array $items, CheckoutSettings $settings, Site $site, bool $forShop, string $comment = '', array $variables = [], array $attachments = []): void
    {
        $language = $this->language($site, (int)($order['order_language'] ?? 0));
        // sender, reply-to and bank details of the order language (store view), also when sent from the backend
        $settings = CheckoutSettings::fromSite($site, $language->getLanguageId());
        $from = $settings->mailFrom !== ''
            ? new Address($settings->mailFrom, $settings->mailFromName)
            : new Address(MailUtility::getSystemFromAddress(), MailUtility::getSystemFromName() ?? '');
        $email = (new FluidEmail())
            ->format(FluidEmail::FORMAT_BOTH)
            ->setTemplate($template)
            ->assignMultiple([
                'order' => $order,
                'items' => $items,
                'taxLines' => json_decode((string)($order['tax_breakdown'] ?? '[]'), true) ?: [],
                'bankDetails' => $settings->bankDetails,
                // name of the shop in the subject: website title, else sender name, else host
                'siteTitle' => trim((string)($site->getConfiguration()['websiteTitle'] ?? '')) ?: ($settings->mailFromName ?: $site->getBase()->getHost()),
                'forShop' => $forShop,
                'comment' => $comment,
                'languageKey' => $language->getTypo3Language(),
                'locale' => (string)$language->getLocale(),
            ] + $variables)
            ->from($from);
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        if ($request instanceof ServerRequestInterface) {
            $email->setRequest($request);
        }
        if ($forShop) {
            $email->to(new Address($settings->shopEmail))->replyTo(new Address((string)$order['email']));
        } else {
            $email->to(new Address((string)$order['email'], trim($order['billing_first_name'] . ' ' . $order['billing_last_name'])));
            if ($settings->shopEmail !== '') {
                $email->replyTo(new Address($settings->shopEmail));
            }
        }
        foreach ($attachments as $attachment) {
            $email->attach($attachment['body'], $attachment['name'], 'application/pdf');
        }
        if ($this->eventDispatcher->dispatch(new Event\BeforeOrderMailSentEvent($template, $email, $order, $forShop))->isSkipped()) {
            return;
        }
        $this->mailer->send($email);
    }

    private function language(Site $site, int $id): SiteLanguage
    {
        try {
            return $site->getLanguageById($id);
        } catch (\InvalidArgumentException) {
            return $site->getDefaultLanguage();
        }
    }
}
