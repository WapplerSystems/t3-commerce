<?php

defined('TYPO3') or die();

// Offer the value history to the scheduler task "Table garbage collection" (only if EXT:scheduler is installed).
$task = \TYPO3\CMS\Scheduler\Task\TableGarbageCollectionTask::class;
if (isset($GLOBALS['TCA']['tx_scheduler_task']['types'][$task])) {
    $GLOBALS['TCA']['tx_scheduler_task']['types'][$task]['taskOptions']['tables']['tx_wscommerce_value_history'] = [
        'dateField' => 'tstamp',
        'expirePeriod' => 730,
    ];
}
