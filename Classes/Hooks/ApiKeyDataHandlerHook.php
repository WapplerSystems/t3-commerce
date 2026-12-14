<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Hooks;

use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WapplerSystems\Commerce\Api\ApiAuthenticator;

/**
 * API keys: a new key (or one with "generate a new secret" ticked) gets a random secret. Only its sha256 and a
 * prefix (to recognise the key in lists and logs) are stored; the secret itself is shown once in a flash message.
 */
final class ApiKeyDataHandlerHook
{
    /** the last generated secret (tests, CLI) */
    public static string $lastSecret = '';

    public function processDatamap_postProcessFieldArray(string $status, string $table, int|string $id, array &$fieldArray, DataHandler $dataHandler): void
    {
        if ($table !== ApiAuthenticator::TABLE || ($status !== 'new' && empty($fieldArray['regenerate']))) {
            return;
        }
        $secret = 'wsc_' . bin2hex(random_bytes(24));
        self::$lastSecret = $secret;
        $fieldArray['token_hash'] = hash('sha256', $secret);
        $fieldArray['token_prefix'] = substr($secret, 0, 12);
        $fieldArray['regenerate'] = 0;
        if (!\TYPO3\CMS\Core\Core\Environment::isCli()) {
            GeneralUtility::makeInstance(FlashMessageService::class)->getMessageQueueByIdentifier()->enqueue(new FlashMessage(
                $secret,
                'API key – copy it now, it is not shown again',
                ContextualFeedbackSeverity::WARNING,
                true
            ));
        }
    }
}
