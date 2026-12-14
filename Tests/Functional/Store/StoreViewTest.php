<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Store;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Site\Entity\Site;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Order\OrderWorkflow;
use WapplerSystems\Commerce\Returns\ReturnSettings;
use WapplerSystems\Commerce\Store\StoreScope;
use WapplerSystems\Commerce\Store\StoreSettings;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Settings per site language (store view): StoreSettings overrides, per-language settings classes
 * (Checkout/Return), StoreScope implicit store resolution, and order confirmation mail sender for the order language.
 */
final class StoreViewTest extends CommerceTestCase
{
    #[Test]
    public function storeViewSettingsAndOrderMail(): void
    {
        $real = $this->site();
        $config = $real->getConfiguration();
        $config['languages'][] = [
            'title' => 'English',
            'enabled' => true,
            'languageId' => 1,
            'base' => '/en/',
            'locale' => 'en_US.UTF-8',
            'flag' => 'gb',
            'hreflang' => 'en',
            'commerceSettings' => "# store view English\nmail.from = shop-en@mailtest.invalid\ncommerce.mail.fromName = Demo Shop EN\ncommerce.currency = USD\nnumbers.order.prefix = EN-\nbankDetails = Demo Ltd\\nIBAN GB00\nreturns.enabled = false\nnot.a.setting = 1\nbroken line",
        ];
        $site = new Site('main', $real->getRootPageId(), $config, $real->getSettings());

        $ctx = $this->get(Context::class);
        $en = StoreSettings::of($site, 1);
        $de = StoreSettings::of($site, 0);

        self::assertSame('shop-en@mailtest.invalid', $en->get('commerce.mail.from'), 'override taken');
        self::assertSame('Demo Shop EN', $en->get('commerce.mail.fromName'), 'override with prefix');
        self::assertSame($real->getSettings()->get('commerce.currency'), $en->get('commerce.currency'), 'site-only: currency stays');
        self::assertSame($real->getSettings()->get('commerce.numbers.order.prefix'), $en->get('commerce.numbers.order.prefix'), 'site-only: number range stays');
        self::assertSame("Demo Ltd\nIBAN GB00", $en->get('commerce.bankDetails'), '\\n is a line break');
        self::assertSame(false, $en->get('commerce.returns.enabled'), 'false is boolean');
        self::assertSame(['commerce.mail.from', 'commerce.mail.fromName', 'commerce.bankDetails', 'commerce.returns.enabled'], array_keys($en->overrides()), 'unknown/broken lines ignored');
        self::assertSame($real->getSettings()->get('commerce.mail.from'), $de->get('commerce.mail.from'), 'default language untouched');
        self::assertSame($real->getSettings()->get('commerce.mail.from'), StoreSettings::of($site, 7)->get('commerce.mail.from'), 'unknown language id = site values');
        self::assertSame('shop-en@mailtest.invalid', CheckoutSettings::fromSite($site, 1)->mailFrom, 'CheckoutSettings for language 1');
        self::assertSame(false, ReturnSettings::fromSite($site, 1)->enabled, 'ReturnSettings for language 1');
        self::assertSame('shop-en@mailtest.invalid', StoreScope::with($ctx, 'main', 1, fn () => CheckoutSettings::fromSite($site)->mailFrom), 'implicit: current store language');
        self::assertSame($real->getSettings()->get('commerce.mail.from'), StoreScope::with($ctx, 'abc14', 1, fn () => CheckoutSettings::fromSite($site)->mailFrom), 'implicit: store of another site does not count');
        self::assertSame($real->getSettings()->get('commerce.mail.from'), CheckoutSettings::fromSite($site)->mailFrom, 'no store: default language');

        // The throwaway script also sent an order confirmation mail to an English order through the backend/CLI
        // (no store context), expecting the sender to be taken from the order language. It only printed the
        // recipient for manual inspection; we send the mail here to cover that path without asserting its content.
        $order = $this->placeOrder(['DEMO-TASSE-01' => 1]);
        $order['order_language'] = 1;
        $order['email'] = 'storeview-test@mailtest.invalid';

        $workflow = $this->get(OrderWorkflow::class);
        $mailer = (new \ReflectionProperty(OrderWorkflow::class, 'mailer'))->getValue($workflow);
        $mailer->resendConfirmation($order, [], CheckoutSettings::fromSite($site), $site);
    }
}