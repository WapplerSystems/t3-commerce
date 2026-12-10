<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Form\Finisher;

use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Address;
use TYPO3\CMS\Core\Http\PropagateResponseException;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Mail\FluidEmail;
use TYPO3\CMS\Core\Mail\MailerInterface;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\MailUtility;
use TYPO3\CMS\Extbase\Utility\LocalizationUtility;
use TYPO3\CMS\Form\Domain\Finishers\AbstractFinisher;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Checkout\CheckoutSubmission;
use WapplerSystems\Commerce\Form\Factory\AbstractCommerceFormFactory;
use WapplerSystems\Commerce\Review\ReviewRepository;
use WapplerSystems\Commerce\Review\ReviewSettings;

/**
 * Stores a product review: hidden until approved when moderation is on, one per customer and product, "verified" for
 * buyers. Mails the shop (commerce.reviews.notify) and goes back to the reviews of the product with a message.
 */
final class SaveReviewFinisher extends AbstractFinisher
{
    public function __construct(
        private readonly ReviewRepository $reviews,
        private readonly FlashMessageService $flashMessageService,
        private readonly MailerInterface $mailer,
        private readonly LoggerInterface $reviewLogger,
    ) {}

    protected function executeInternal()
    {
        $context = $this->finisherContext->getFormRuntime()->getFormDefinition()->getRenderingOptions()[AbstractCommerceFormFactory::CONTEXT] ?? [];
        $request = $this->finisherContext->getRequest();
        $values = $this->finisherContext->getFormValues();
        $site = $request->getAttribute('site');
        $settings = ReviewSettings::fromSite($site);
        $product = (int)($context['product'] ?? 0);
        $feUser = CheckoutSubmission::feUser($request);
        $key = 'review.thanks' . ($settings->moderation ? 'Moderated' : '');
        if ($feUser > 0 && $this->reviews->hasReviewed($product, $feUser)) {
            $key = 'review.already';
        } else {
            $hidden = $settings->moderation;
            $uid = $this->reviews->create($product, (int)($context['pid'] ?? 0), [
                'rating' => (int)($values['rating'] ?? 0),
                'title' => (string)($values['title'] ?? ''),
                'text' => (string)($values['text'] ?? ''),
                'author' => $feUser > 0 ? (string)($context['author'] ?? '') : (string)($values['author'] ?? ''),
                'fe_user' => $feUser,
                'verified' => (bool)($context['verified'] ?? false),
                'language' => $request->getAttribute('language')?->getLanguageId() ?? 0,
                'hidden' => $hidden,
            ]);
            if ($settings->notify) {
                $this->notify($site, $uid, $values, (string)($context['productTitle'] ?? ''), $hidden);
            }
        }
        $message = LocalizationUtility::translate($key, 'WsCommerce') ?? $key;
        $this->flashMessageService->getMessageQueueByIdentifier((string)($context['flashQueue'] ?? 'core.template.flashMessages'))
            ->enqueue(new FlashMessage($message, '', $key === 'review.already' ? ContextualFeedbackSeverity::WARNING : ContextualFeedbackSeverity::OK, true));
        throw new PropagateResponseException(new RedirectResponse((string)($context['redirect'] ?? '/'), 303), 1765960401);
    }

    private function notify(\TYPO3\CMS\Core\Site\Entity\Site $site, int $uid, array $values, string $productTitle, bool $hidden): void
    {
        $checkout = CheckoutSettings::fromSite($site);
        if ($checkout->shopEmail === '') {
            return;
        }
        try {
            $email = (new FluidEmail())
                ->format(FluidEmail::FORMAT_PLAIN)
                ->setTemplate('ReviewNotification')
                ->assignMultiple(['review' => $values + ['uid' => $uid], 'product' => $productTitle, 'hidden' => $hidden, 'languageKey' => $site->getDefaultLanguage()->getTypo3Language()])
                ->from($checkout->mailFrom !== '' ? new Address($checkout->mailFrom, $checkout->mailFromName) : new Address(MailUtility::getSystemFromAddress(), MailUtility::getSystemFromName() ?? ''))
                ->to(new Address($checkout->shopEmail));
            $this->mailer->send($email);
        } catch (\Throwable $e) {
            $this->reviewLogger->error('Review notification failed: {message}', ['message' => $e->getMessage()]);
        }
    }
}
