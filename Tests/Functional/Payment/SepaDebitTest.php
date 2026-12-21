<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Payment;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Tester\CommandTester;
use WapplerSystems\Commerce\Checkout\CheckoutSubmission;
use WapplerSystems\Commerce\Command\SepaExportCommand;
use WapplerSystems\Commerce\Payment\Provider\SepaDebitProvider;
use WapplerSystems\Commerce\Payment\Sepa\Pain008Builder;
use WapplerSystems\Commerce\Payment\Sepa\SepaMandate;
use WapplerSystems\Commerce\Payment\Sepa\SepaSettings;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * SEPA direct debit collected by the shop: mandate fields in the checkout, the mandate stored with the order, the
 * pre-notification in the confirmation mail and the pain.008 export for the bank.
 */
final class SepaDebitTest extends CommerceTestCase
{
    private const IBAN = 'DE89370400440532013000';

    protected function siteSettings(): array
    {
        return [
            'currency' => 'EUR',
            'sepa' => ['creditorId' => 'DE98 ZZZ0 9999 9999 99', 'creditorName' => 'Testshop GmbH & Co. KG', 'iban' => 'DE02 1203 0000 0000 2020 51', 'leadDays' => 2],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_paymentmethod')->insert('tx_wscommerce_domain_model_paymentmethod', [
            'pid' => self::$demo['folder'], 'title' => 'Lastschrift', 'provider' => SepaDebitProvider::IDENTIFIER, 'sorting' => 1,
        ]);
    }

    #[Test]
    public function mandateRules(): void
    {
        self::assertTrue(SepaMandate::isValidIban(self::IBAN));
        self::assertFalse(SepaMandate::isValidIban('DE89370400440532013001'), 'wrong check digits');
        self::assertFalse(SepaMandate::isValidIban('BR1500000000000010932840814P2'), 'valid IBAN, but no SEPA country');
        self::assertTrue(SepaMandate::isValidCreditorId('DE98ZZZ09999999999'));
        self::assertFalse(SepaMandate::isValidCreditorId('DE97ZZZ09999999999'));
        self::assertTrue(SepaMandate::isValidCreditorId('AT61ZZZ01234567890'));
        self::assertSame('WSC-TEST-000012', SepaMandate::reference('TEST-000012'));
        self::assertSame('DE89 •••• •••• •••• •••• 00', SepaMandate::maskIban(self::IBAN));
        self::assertSame('Mueller + Soehne', Pain008Builder::text('Müller & Söhne', 70));
        self::assertSame('Francois Lopez', Pain008Builder::text('François <López>', 70));

        $settings = SepaSettings::fromSite($this->site());
        self::assertTrue($settings->isComplete());
        self::assertSame(['DE98ZZZ09999999999', 'DE02120300000000202051'], [$settings->creditorId, $settings->iban], 'spaces removed');
        // a Friday plus two working days is the Tuesday after
        self::assertSame('2026-12-22', SepaExportCommand::workingDays(new \DateTimeImmutable('2026-12-18 15:00'), 2)->format('Y-m-d'));
    }

    #[Test]
    public function offeredInEuroWithCompleteSettingsOnly(): void
    {
        $provider = $this->get(SepaDebitProvider::class);
        $this->frontendRequest('kasse');
        self::assertTrue($provider->isAvailable('EUR'));
        self::assertFalse($provider->isAvailable('CHF'), 'SEPA debits are euro only');
        $this->changeSiteSettings(['sepa' => ['creditorId' => '']]);
        $this->frontendRequest('kasse');
        self::assertFalse($provider->isAvailable('EUR'), 'no creditor id, no mandate');
    }

    #[Test]
    public function checkoutAsksForTheMandate(): void
    {
        $request = $this->frontendRequest('kasse');
        $this->get(\WapplerSystems\Commerce\Cart\CartSession::class)->initialize($request);
        $this->get(\WapplerSystems\Commerce\Cart\CartService::class)->add($this->productUid('DEMO-TASSE-01'), 1);
        $values = [
            'email' => 'buyer@example.org', 'terms' => 1, 'shipping_same' => 1,
            'shipping_method' => (string)$this->methodUid('tx_wscommerce_domain_model_shippingmethod', 'Paket Economy'),
            'payment_method' => (string)$this->methodUid('tx_wscommerce_domain_model_paymentmethod', 'Lastschrift'),
            'billing_first_name' => 'Max', 'billing_last_name' => 'Test', 'billing_street' => 'Weg 1', 'billing_zip' => '8000', 'billing_city' => 'Zürich', 'billing_country' => 'CH',
        ];
        $submission = $this->get(CheckoutSubmission::class);
        $errors = $submission->evaluate($values, $request)['errors'];
        self::assertSame(['checkout.sepa.error.holder', 'checkout.sepa.error.iban', 'checkout.sepa.error.mandate'], [
            $errors['sepa_account_holder']['key'] ?? '', $errors['sepa_iban']['key'] ?? '', $errors['sepa_mandate']['key'] ?? '',
        ]);

        $result = $submission->evaluate($values + ['sepa_account_holder' => 'Max Test', 'sepa_iban' => 'de89 3704 0044 0532 0130 00', 'sepa_mandate' => 1], $request);
        self::assertArrayNotHasKey('sepa_iban', $result['errors'], 'IBAN with spaces and lower case is fine');
        self::assertArrayNotHasKey('sepa_mandate', $result['errors']);
        self::assertSame(self::IBAN, $result['data']->sepaIban);
        self::assertArrayNotHasKey('sepa_mandate', $result['data']->toArray(), 'the mandate is given anew for every order, like the terms');

        $other = $submission->evaluate(['payment_method' => (string)$this->methodUid('tx_wscommerce_domain_model_paymentmethod', 'Vorkasse')] + $values, $request)['errors'];
        self::assertArrayNotHasKey('sepa_iban', $other, 'other payment methods do not ask for an account');
    }

    #[Test]
    public function mandateStoredExportedAndAnnounced(): void
    {
        $this->frontendRequest('kasse');
        $order = $this->placeOrder(['DEMO-TASSE-01' => 2], 'CH', 'Paket Economy', 'Lastschrift', [
            'sepa_account_holder' => 'Jürgen Müller', 'sepa_iban' => self::IBAN, 'sepa_mandate' => 1,
        ]);
        self::assertSame(SepaDebitProvider::IDENTIFIER, $order['payment_provider']);
        self::assertSame(['Jürgen Müller', self::IBAN, SepaMandate::reference((string)$order['order_number'])], [$order['sepa_account_holder'], $order['sepa_iban'], $order['sepa_mandate_reference']]);
        self::assertGreaterThan(0, (int)$order['sepa_mandate_date']);
        self::assertSame('pending', $order['payment_status'], 'collected later, by the export');
        self::assertSame('pending', $this->get(SepaDebitProvider::class)->initiate($order)->paymentStatus);

        // pre-notification in the confirmation mail: creditor, creditor id, mandate reference, masked account
        $mails = $this->sentMails();
        $mail = quoted_printable_decode((string)end($mails)['raw']);
        foreach (['Testshop GmbH & Co. KG', 'DE98ZZZ09999999999', (string)$order['sepa_mandate_reference'], 'DE89 •••• •••• •••• •••• 00', 'Jürgen Müller'] as $expected) {
            self::assertStringContainsString($expected, $mail);
        }
        self::assertStringNotContainsString(self::IBAN, $mail, 'the full IBAN is not sent by mail');

        $tester = new CommandTester($this->get(SepaExportCommand::class));
        $tester->execute(['--site' => self::SITE, '--dry-run' => true]);
        self::assertStringContainsString('1 debit(s)', $tester->getDisplay());
        self::assertSame(0, (int)$this->row('tx_wscommerce_order', ['uid' => (int)$order['uid']])['sepa_exported_at'], 'dry run changes nothing');

        $file = $this->instancePath . '/typo3temp/sepa-test.xml';
        $tester->execute(['--site' => self::SITE, '--output' => $file, '--mark-paid' => true]);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $doc = new \DOMDocument();
        self::assertTrue($doc->load($file));
        $xml = new \DOMXPath($doc);
        $xml->registerNamespace('p', 'urn:iso:std:iso:20022:tech:xsd:pain.008.001.08');
        $value = static fn(string $path): string => (string)$xml->evaluate('string(' . $path . ')');
        self::assertSame('1', $value('//p:GrpHdr/p:NbOfTxs'));
        self::assertSame(bcadd((string)$order['grand_total'], '0', 2), $value('//p:GrpHdr/p:CtrlSum'));
        self::assertSame('CORE', $value('//p:PmtTpInf/p:LclInstrm/p:Cd'));
        self::assertSame('OOFF', $value('//p:PmtTpInf/p:SeqTp'));
        self::assertSame('DE98ZZZ09999999999', $value('//p:CdtrSchmeId//p:Othr/p:Id'));
        self::assertSame('DE02120300000000202051', $value('//p:CdtrAcct/p:Id/p:IBAN'));
        self::assertSame('Testshop GmbH + Co. KG', $value('//p:Cdtr/p:Nm'));
        self::assertSame('NOTPROVIDED', $value('//p:CdtrAgt//p:Othr/p:Id'), 'no BIC set: IBAN-only');
        self::assertSame((string)$order['sepa_mandate_reference'], $value('//p:MndtRltdInf/p:MndtId'));
        self::assertSame(date('Y-m-d', (int)$order['sepa_mandate_date']), $value('//p:MndtRltdInf/p:DtOfSgntr'));
        self::assertSame('Juergen Mueller', $value('//p:Dbtr/p:Nm'));
        self::assertSame(self::IBAN, $value('//p:DbtrAcct/p:Id/p:IBAN'));
        self::assertSame('EUR', $value('//p:InstdAmt/@Ccy'));
        self::assertGreaterThanOrEqual(
            SepaExportCommand::workingDays(new \DateTimeImmutable('@' . (int)$order['sepa_mandate_date']), 2)->format('Y-m-d'),
            $value('//p:ReqdColltnDt'),
            'not before the announced date'
        );

        $row = $this->row('tx_wscommerce_order', ['uid' => (int)$order['uid']]);
        self::assertGreaterThan(0, (int)$row['sepa_exported_at']);
        self::assertSame('paid', $row['payment_status']);

        $tester->execute(['--site' => self::SITE, '--output' => $file]);
        self::assertStringContainsString('No open SEPA direct debits.', $tester->getDisplay(), 'every order goes into one file only');
    }
}
