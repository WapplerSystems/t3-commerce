<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Hooks;

use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\SysLog\Action\Database as DatabaseAction;
use TYPO3\CMS\Core\SysLog\Error as SystemLogErrorClassification;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WapplerSystems\Commerce\Promotion\CartRuleEngine;
use WapplerSystems\Commerce\Promotion\Condition\ConditionTree;
use WapplerSystems\Commerce\Promotion\CouponGenerator;
use WapplerSystems\Commerce\Promotion\PriceRuleRepository;

/**
 * Cart rules in the backend: condition trees are normalized (ConditionTree) before they are stored. Coupon codes:
 * - a code is unique over the single codes of the rules and the generated codes (each table checks only itself);
 * - saving a cart rule with "generate count" > 0 generates that many codes (CouponGenerator) and sets the count back
 *   to 0 – saving again does not generate a second series.
 */
final class PriceRuleDataHandlerHook
{
    public function __construct(private readonly CouponGenerator $generator) {}

    public function processDatamap_postProcessFieldArray(string $status, string $table, int|string $id, array &$fieldArray, DataHandler $dataHandler): void
    {
        if ($table === PriceRuleRepository::TABLE) {
            // condition trees: only the known shape is stored (the editor and hand-made JSON alike)
            foreach (['conditions' => ConditionTree::MODE_CART, 'actions' => ConditionTree::MODE_ACTIONS] as $treeField => $mode) {
                if (array_key_exists($treeField, $fieldArray)) {
                    // JSON column: DataHandler encodes the array; [] = no conditions
                    $fieldArray[$treeField] = ConditionTree::normalize($fieldArray[$treeField], $mode) ?? [];
                }
            }
        }
        $field = match ($table) {
            PriceRuleRepository::TABLE => 'coupon_code',
            CouponGenerator::TABLE => 'code',
            default => null,
        };
        if ($field === null || !isset($fieldArray[$field]) || (string)$fieldArray[$field] === '') {
            return;
        }
        $code = CartRuleEngine::normalizeCode(preg_replace('/\s+/', '', (string)$fieldArray[$field]) ?? '');
        $other = $table === PriceRuleRepository::TABLE ? CouponGenerator::TABLE : PriceRuleRepository::TABLE;
        $otherField = $table === PriceRuleRepository::TABLE ? 'code' : 'coupon_code';
        $qb = GeneralUtility::makeInstance(\TYPO3\CMS\Core\Database\ConnectionPool::class)->getQueryBuilderForTable($other);
        $qb->getRestrictions()->removeAll();
        $qb->count('uid')->from($other)->where($qb->expr()->eq($otherField, $qb->createNamedParameter($code)));
        if ($other === PriceRuleRepository::TABLE) {
            $qb->andWhere($qb->expr()->eq('deleted', 0));
        }
        if ((int)$qb->executeQuery()->fetchOne() > 0) {
            unset($fieldArray[$field]);
            $dataHandler->log($table, is_int($id) ? $id : 0, DatabaseAction::UPDATE, null, SystemLogErrorClassification::USER_ERROR,
                sprintf('Coupon code "%s" not saved: it is already used by another price rule or coupon series.', $code));
            return;
        }
        $fieldArray[$field] = $code;
    }

    public function processDatamap_afterDatabaseOperations(string $status, string $table, int|string $id, array $fieldArray, DataHandler $dataHandler): void
    {
        if ($table !== PriceRuleRepository::TABLE || (int)($fieldArray['generate_count'] ?? 0) <= 0) {
            return;
        }
        $uid = is_int($id) || ctype_digit((string)$id) ? (int)$id : (int)($dataHandler->substNEWwithIDs[$id] ?? 0);
        $connection = GeneralUtility::makeInstance(\TYPO3\CMS\Core\Database\ConnectionPool::class)->getConnectionForTable($table);
        $row = $connection->select(['generate_count', 'generate_length', 'generate_prefix', 'generate_uses'], $table, ['uid' => $uid])->fetchAssociative();
        if ($row === false) {
            return;
        }
        // back to 0 first: an error below must not leave a count that generates on the next save
        $connection->update($table, ['generate_count' => 0], ['uid' => $uid]);
        try {
            $codes = $this->generator->generate($uid, (int)$row['generate_count'], (int)$row['generate_length'], (string)$row['generate_prefix'], (int)$row['generate_uses']);
            $this->flash(sprintf('%d coupon codes generated (list module, table "Coupon codes").', count($codes)), ContextualFeedbackSeverity::OK);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $dataHandler->log($table, $uid, DatabaseAction::UPDATE, null, SystemLogErrorClassification::USER_ERROR, 'No coupon codes generated: ' . $e->getMessage());
        }
    }

    private function flash(string $message, ContextualFeedbackSeverity $severity): void
    {
        if (!(\TYPO3\CMS\Core\Core\Environment::isCli())) {
            GeneralUtility::makeInstance(FlashMessageService::class)->getMessageQueueByIdentifier()
                ->enqueue(new FlashMessage($message, '', $severity, true));
        }
    }
}
