<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Payment;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteSettings;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;
use WapplerSystems\Commerce\ViewHelpers\PaymentMethodsViewHelper;

/**
 * The list of payment methods for footer and info pages: what the shop accepts at all – limits of the checkout
 * (country, shipping method, order total) do not hide a method, a missing provider configuration and "hidden" do.
 */
final class PaymentMethodsViewHelperTest extends CommerceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser();
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_paymentmethod');
        foreach ([['PayPal', 'paypal', 0, 8], ['Alte Zahlart', 'prepayment', 1, 4]] as [$title, $provider, $hidden, $sorting]) {
            $connection->insert('tx_wscommerce_domain_model_paymentmethod', [
                'pid' => self::$demo['folder'], 'title' => $title, 'provider' => $provider, 'hidden' => $hidden, 'sorting' => $sorting, 'fee_type' => 'fixed',
            ]);
        }
    }

    /** @return list<string> titles the view helper lists for a frontend request on $site */
    private function titles(?Site $site = null): array
    {
        $request = $this->frontendRequest();
        if ($site !== null) {
            $request = $request->withAttribute('site', $site);
            $GLOBALS['TYPO3_REQUEST'] = $request;
        }
        return array_column($this->get(PaymentMethodsViewHelper::class)->forRequest($request), 'title');
    }

    #[Test]
    public function listsWhatTheShopAcceptsRegardlessOfCheckoutLimits(): void
    {
        $titles = $this->titles();
        // Rechnung only for CH/LI up to 2000, cash only with pickup – both are still payment methods of the shop
        self::assertContains('Rechnung', $titles);
        self::assertContains('Vorkasse', $titles);
        self::assertContains('Barzahlung bei Abholung', $titles);
        self::assertNotContains('Alte Zahlart', $titles, 'hidden records stay out');
    }

    #[Test]
    public function providerWithoutAccessDataIsLeftOut(): void
    {
        self::assertNotContains('PayPal', $this->titles(), 'PayPal without client id and secret cannot take a payment');

        $real = $this->site();
        $settings = $real->getSettings()->getAll();
        $settings['commerce']['paypal'] = ['clientId' => 'id', 'secret' => 'secret'];
        $configured = new Site($real->getIdentifier(), $real->getRootPageId(), $real->getConfiguration(), SiteSettings::createFromSettingsTree($settings));
        $titles = $this->titles($configured);
        self::assertContains('PayPal', $titles);
        self::assertSame('PayPal', $titles[0], 'in the order of the records (sorting)');
    }
}
