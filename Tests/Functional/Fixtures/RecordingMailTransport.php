<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Fixtures;

use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;

/**
 * Mail transport of the functional tests ($GLOBALS['TYPO3_CONF_VARS']['MAIL']['transport']): keeps every sent mail
 * as a JSON line in transport_mbox_file – subject, visible recipients, the envelope recipients (Bcc included, which the
 * message itself no longer shows) and the raw message.
 */
final class RecordingMailTransport extends AbstractTransport
{
    private string $file;

    public function __construct(array $mailSettings = [])
    {
        parent::__construct();
        $this->file = (string)($mailSettings['transport_mbox_file'] ?? '');
    }

    protected function doSend(SentMessage $message): void
    {
        $original = $message->getOriginalMessage();
        $addresses = static fn(array $list) => array_map(static fn(Address $a) => $a->getAddress(), $list);
        file_put_contents($this->file, json_encode([
            'subject' => method_exists($original, 'getSubject') ? (string)$original->getSubject() : '',
            'to' => method_exists($original, 'getTo') ? $addresses($original->getTo()) : [],
            'recipients' => $addresses($message->getEnvelope()->getRecipients()),
            'raw' => $message->toString(),
        ], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
    }

    public function __toString(): string
    {
        return 'recording://';
    }
}
