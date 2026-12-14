<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Unit\Webhook;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;
use WapplerSystems\Commerce\Webhook\WebhookSender;

final class WebhookSenderTest extends UnitTestCase
{
    /** The reference vector of the Standard Webhooks specification: receivers with its libraries accept our requests. */
    #[Test]
    public function signatureMatchesStandardWebhooksReference(): void
    {
        self::assertSame(
            'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=',
            WebhookSender::signature('whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', 'msg_p5jXN8AQM9LWM0D4loKWxJek', 1614265330, '{"test": 2432232314}')
        );
    }

    #[Test]
    public function newSecretIsWhsecWith32RandomBytes(): void
    {
        $secret = WebhookSender::newSecret();
        self::assertStringStartsWith('whsec_', $secret);
        self::assertSame(32, strlen((string)base64_decode(substr($secret, 6), true)));
        self::assertNotSame($secret, WebhookSender::newSecret());
    }

    #[Test]
    public function backoffEndsAfterAboutTwoDays(): void
    {
        self::assertCount(7, WebhookSender::BACKOFF);
        self::assertSame(60, WebhookSender::BACKOFF[0]);
        self::assertGreaterThan(40 * 3600, array_sum(WebhookSender::BACKOFF));
    }
}
