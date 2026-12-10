<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Order;

use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\Mime\Address;
use TYPO3\CMS\Core\Mail\FluidEmail;
use TYPO3\CMS\Core\Mail\MailerInterface;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\MailUtility;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;

/**
 * Order confirmation to the customer and a copy to the shop (site setting commerce.mail.shopEmail).
 * Templates: EXT:ws_commerce/Resources/Private/Templates/Email/OrderConfirmation.fluid.(html|txt), registered in
 * $GLOBALS['TYPO3_CONF_VARS']['MAIL']['templateRootPaths'] – override them there with a higher key.
 */
final class OrderMailer
{
    public function __construct(private readonly MailerInterface $mailer) {}

    /**
     * @param array<string, mixed> $order
     * @param list<array<string, mixed>> $items
     */
    public function sendConfirmation(array $order, array $items, CheckoutSettings $settings, Site $site): void
    {
        $from = $settings->mailFrom !== ''
            ? new Address($settings->mailFrom, $settings->mailFromName)
            : new Address(MailUtility::getSystemFromAddress(), MailUtility::getSystemFromName() ?? '');
        $variables = [
            'order' => $order,
            'items' => $items,
            'taxLines' => json_decode((string)($order['tax_breakdown'] ?? '[]'), true) ?: [],
            'bankDetails' => $settings->bankDetails,
            // name of the shop in the subject: website title, else sender name, else host
            'siteTitle' => trim((string)($site->getConfiguration()['websiteTitle'] ?? '')) ?: ($settings->mailFromName ?: $site->getBase()->getHost()),
        ];

        $customer = $this->email('OrderConfirmation', $variables + ['forShop' => false])
            ->from($from)
            ->to(new Address((string)$order['email'], trim($order['billing_first_name'] . ' ' . $order['billing_last_name'])));
        if ($settings->shopEmail !== '') {
            $customer->replyTo(new Address($settings->shopEmail));
        }
        $this->mailer->send($customer);

        if ($settings->shopEmail !== '') {
            $shop = $this->email('OrderConfirmation', $variables + ['forShop' => true])
                ->from($from)
                ->to(new Address($settings->shopEmail))
                ->replyTo(new Address((string)$order['email']));
            $this->mailer->send($shop);
        }
    }

    private function email(string $template, array $variables): FluidEmail
    {
        $email = (new FluidEmail())->format(FluidEmail::FORMAT_BOTH)->setTemplate($template)->assignMultiple($variables);
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        if ($request instanceof ServerRequestInterface) {
            // translations, number formats and links in the language of the order
            $email->setRequest($request);
        }
        return $email;
    }
}
