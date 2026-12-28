<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Analytics\EventListener;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Http\ApplicationType;
use TYPO3\CMS\Core\Page\Event\BeforeJavaScriptsRenderingEvent;
use WapplerSystems\Commerce\Analytics\MatomoTracking;

/**
 * Puts matomo.js on every frontend page of a site with commerce.analytics.matomo, also where no shop plugin rendered
 * (cart updates from the mini cart drawer). Attributes the plugins added (view, order) stay: the collector merges.
 */
#[AsEventListener(identifier: 'ws-commerce/add-matomo-script')]
final readonly class AddMatomoScript
{
    public function __construct(private MatomoTracking $tracking) {}

    public function __invoke(BeforeJavaScriptsRenderingEvent $event): void
    {
        if ($event->isInline() || !$event->isPriority()) {
            return;
        }
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        if (!$request instanceof ServerRequestInterface || !ApplicationType::fromRequest($request)->isFrontend()
            || !MatomoTracking::enabled($request->getAttribute('site'))) {
            return;
        }
        $this->tracking->register();
    }
}
