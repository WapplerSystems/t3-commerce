<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Attribute;

use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use WapplerSystems\Commerce\Attribute\Exception\UnknownAttributeException;

/**
 * Loads all attribute definitions once per request. The catalog has tens to a few hundred attributes,
 * so one query is cheaper than per-attribute lookups. Long-running processes call reset() after changes.
 */
final class AttributeDefinitionRepository
{
    public const TABLE = 'tx_wscommerce_domain_model_attribute';
    public const OPTION_TABLE = 'tx_wscommerce_domain_model_attributeoption';

    /** @var array<int, AttributeDefinition>|null */
    private ?array $byUid = null;

    /** @var array<string, int> */
    private array $uidByCode = [];

    public function __construct(private readonly ConnectionPool $connectionPool) {}

    /** @return array<int, AttributeDefinition> */
    public function findAll(): array
    {
        return $this->byUid ??= $this->load();
    }

    /** @throws UnknownAttributeException */
    public function get(int|string $uidOrCode): AttributeDefinition
    {
        $all = $this->findAll();
        $uid = is_int($uidOrCode) ? $uidOrCode : ($this->uidByCode[$uidOrCode] ?? 0);
        return $all[$uid] ?? throw new UnknownAttributeException(
            sprintf('Unknown attribute "%s"', $uidOrCode),
            1765100002
        );
    }

    public function reset(): void
    {
        $this->byUid = null;
        $this->uidByCode = [];
    }

    /** @return array<int, AttributeDefinition> */
    private function load(): array
    {
        $optionUids = $this->loadOptionUids();

        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $rows = $qb->select('uid', 'code', 'frontend_input', 'is_translatable', 'is_required', 'is_site_scoped')
            ->from(self::TABLE)
            // values always reference the default-language attribute record
            ->where($qb->expr()->in('sys_language_uid', [0, -1]))
            ->orderBy('sorting')
            ->executeQuery()
            ->fetchAllAssociative();

        $definitions = [];
        $this->uidByCode = [];
        foreach ($rows as $row) {
            $uid = (int)$row['uid'];
            try {
                $definition = new AttributeDefinition(
                    $uid,
                    (string)$row['code'],
                    (string)$row['frontend_input'],
                    (bool)$row['is_translatable'],
                    (bool)$row['is_required'],
                    $optionUids[$uid] ?? [],
                    (bool)$row['is_site_scoped'],
                );
            } catch (\UnexpectedValueException) {
                // unknown input type (e.g. from a removed extension): not usable, values are ignored
                continue;
            }
            $definitions[$uid] = $definition;
            $this->uidByCode[$definition->code] = $uid;
        }
        return $definitions;
    }

    /** @return array<int, list<int>> attribute uid => option uids in sorting order */
    private function loadOptionUids(): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::OPTION_TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $rows = $qb->select('uid', 'attribute')
            ->from(self::OPTION_TABLE)
            ->where($qb->expr()->in('sys_language_uid', [0, -1]))
            ->orderBy('attribute')
            ->addOrderBy('sorting')
            ->executeQuery()
            ->fetchAllAssociative();

        $result = [];
        foreach ($rows as $row) {
            $result[(int)$row['attribute']][] = (int)$row['uid'];
        }
        return $result;
    }
}
