<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Attribute;

use Doctrine\DBAL\ArrayParameterType;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WapplerSystems\Commerce\Product\ProductRowRepository;

/**
 * Reading and writing attribute sets as a whole (Magento's attribute set editor): groups in order with their attributes
 * in order, the attributes not in the set, usage by products. Writes go through the DataHandler (permissions,
 * history, reference index); every method that writes returns the DataHandler's error messages.
 */
final class AttributeSetEditor
{
    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly AttributeSetRepository $sets,
    ) {}

    /** @return list<array{uid: int, title: string, groups: int, attributes: int, products: int}> sets stored in $pid */
    public function overview(int $pid): array
    {
        $qb = $this->qb(AttributeSetRepository::SET_TABLE);
        $rows = $qb->select('uid', 'title')->from(AttributeSetRepository::SET_TABLE)
            ->where($qb->expr()->eq('pid', $qb->createNamedParameter($pid, Connection::PARAM_INT)))
            ->orderBy('sorting')->addOrderBy('title')
            ->executeQuery()->fetchAllAssociative();
        $result = [];
        foreach ($rows as $row) {
            $uid = (int)$row['uid'];
            $result[] = [
                'uid' => $uid,
                'title' => (string)$row['title'],
                'groups' => count($this->groups($uid)),
                'attributes' => count($this->sets->getAttributeUids($uid)),
                'products' => $this->productCount($uid),
            ];
        }
        return $result;
    }

    /**
     * @return array{uid: int, pid: int, title: string, products: int,
     *   groups: list<array{uid: int, title: string, attributes: list<array<string, mixed>>}>,
     *   pool: list<array<string, mixed>>}|null
     */
    public function load(int $set): ?array
    {
        $qb = $this->qb(AttributeSetRepository::SET_TABLE);
        $row = $qb->select('uid', 'pid', 'title')->from(AttributeSetRepository::SET_TABLE)
            ->where($qb->expr()->eq('uid', $qb->createNamedParameter($set, Connection::PARAM_INT)))
            ->executeQuery()->fetchAssociative();
        if ($row === false) {
            return null;
        }
        $attributes = $this->attributes();
        $withValues = $this->productsWithValues($set);
        $decorate = static fn(int $uid): ?array => isset($attributes[$uid]) ? $attributes[$uid] + ['products' => $withValues[$uid] ?? 0] : null;
        $groups = [];
        $used = [];
        foreach ($this->groups($set) as $group) {
            $list = [];
            foreach ($group['attributes'] as $uid) {
                if (($attribute = $decorate($uid)) !== null && !isset($used[$uid])) {
                    $list[] = $attribute;
                    $used[$uid] = true;
                }
            }
            $groups[] = ['uid' => $group['uid'], 'title' => $group['title'], 'attributes' => $list];
        }
        $pool = [];
        foreach (array_keys($attributes) as $uid) {
            if (!isset($used[$uid])) {
                $pool[] = $decorate($uid);
            }
        }
        return [
            'uid' => (int)$row['uid'],
            'pid' => (int)$row['pid'],
            'title' => (string)$row['title'],
            'products' => $this->productCount($set),
            'groups' => $groups,
            'pool' => $pool,
        ];
    }

    /**
     * Writes title and structure. Groups: in order; uid 0 = new. Groups of the set missing from the list are deleted.
     * An attribute in two groups stays in the first.
     *
     * @param list<array{uid?: int, title?: string, attributes?: list<int>}> $groups
     * @return list<string> errors
     */
    public function save(int $set, string $title, array $groups): array
    {
        $current = $this->load($set);
        if ($current === null) {
            return ['Attribute set ' . $set . ' not found'];
        }
        $known = array_flip(array_map(static fn(array $g) => $g['uid'], $current['groups']));
        $existingAttributes = $this->attributes();
        $data = [];
        $children = [];
        $seen = [];
        $kept = [];
        foreach (array_values($groups) as $i => $group) {
            $uid = (int)($group['uid'] ?? 0);
            $id = $uid > 0 && isset($known[$uid]) ? $uid : 'NEWgroup' . $i;
            if (is_int($id)) {
                $kept[$id] = true;
            }
            $attributes = [];
            foreach ((array)($group['attributes'] ?? []) as $attribute) {
                $attribute = (int)$attribute;
                if (isset($existingAttributes[$attribute]) && !isset($seen[$attribute])) {
                    $attributes[] = $attribute;
                    $seen[$attribute] = true;
                }
            }
            $groupTitle = trim((string)($group['title'] ?? '')) ?: 'Group ' . ($i + 1);
            $data[AttributeSetRepository::GROUP_TABLE][$id] = [
                'title' => mb_substr($groupTitle, 0, 255),
                'attributes' => implode(',', $attributes),
            ] + (is_int($id) ? [] : ['pid' => $current['pid']]);
            $children[] = $id;
        }
        $data[AttributeSetRepository::SET_TABLE][$set] = [
            'title' => mb_substr(trim($title) ?: $current['title'], 0, 255),
            'groups' => implode(',', $children),
        ];
        $commands = [];
        foreach ($current['groups'] as $group) {
            if (!isset($kept[$group['uid']])) {
                $commands[AttributeSetRepository::GROUP_TABLE][$group['uid']]['delete'] = 1;
            }
        }
        $errors = $this->process($data, $commands);
        $this->sets->reset();
        return $errors;
    }

    /**
     * New set in $pid; with $basedOn its groups and attributes are copied (Magento "Based On"), otherwise one group.
     *
     * @return array{uid: int, errors: list<string>}
     */
    public function create(int $pid, string $title, int $basedOn, string $defaultGroupTitle): array
    {
        $groups = [];
        $source = $basedOn > 0 ? $this->load($basedOn) : null;
        foreach ($source['groups'] ?? [] as $group) {
            $groups[] = ['title' => $group['title'], 'attributes' => array_map(static fn(array $a) => (int)$a['uid'], $group['attributes'])];
        }
        if ($groups === []) {
            $groups[] = ['title' => $defaultGroupTitle, 'attributes' => []];
        }
        $data = [AttributeSetRepository::SET_TABLE => ['NEWset' => ['pid' => $pid, 'title' => mb_substr(trim($title) ?: 'Attribute set', 0, 255), 'groups' => '']]];
        $ids = [];
        foreach ($groups as $i => $group) {
            $data[AttributeSetRepository::GROUP_TABLE]['NEWgroup' . $i] = ['pid' => $pid, 'title' => $group['title'], 'attributes' => implode(',', $group['attributes'])];
            $ids[] = 'NEWgroup' . $i;
        }
        $data[AttributeSetRepository::SET_TABLE]['NEWset']['groups'] = implode(',', $ids);
        $dataHandler = $this->dataHandler($data, []);
        $this->sets->reset();
        return ['uid' => (int)($dataHandler->substNEWwithIDs['NEWset'] ?? 0), 'errors' => array_values($dataHandler->errorLog)];
    }

    /** @return list<string> errors; refused while products use the set */
    public function delete(int $set): array
    {
        if ($this->productCount($set) > 0) {
            return ['in_use'];
        }
        $errors = $this->process([], [AttributeSetRepository::SET_TABLE => [$set => ['delete' => 1]]]);
        $this->sets->reset();
        return $errors;
    }

    /** Products (default language, not deleted) with this set. */
    public function productCount(int $set): int
    {
        $qb = $this->qb(ProductRowRepository::TABLE);
        return (int)$qb->count('uid')->from(ProductRowRepository::TABLE)->where(
            $qb->expr()->eq('attribute_set', $qb->createNamedParameter($set, Connection::PARAM_INT)),
            $qb->expr()->in('sys_language_uid', [0, -1]),
        )->executeQuery()->fetchOne();
    }

    /**
     * All attributes (default language), keyed by uid, in title order.
     *
     * @return array<int, array{uid: int, code: string, label: string, input: string, required: bool, variantAxis: bool}>
     */
    public function attributes(): array
    {
        $qb = $this->qb(AttributeDefinitionRepository::TABLE);
        $result = [];
        foreach ($qb->select('uid', 'code', 'label', 'frontend_input', 'is_required', 'is_variant_axis')
            ->from(AttributeDefinitionRepository::TABLE)
            ->where($qb->expr()->in('sys_language_uid', [0, -1]))
            ->orderBy('label')->addOrderBy('code')
            ->executeQuery()->fetchAllAssociative() as $row) {
            $result[(int)$row['uid']] = [
                'uid' => (int)$row['uid'],
                'code' => (string)$row['code'],
                'label' => (string)$row['label'],
                'input' => (string)$row['frontend_input'],
                'required' => (bool)$row['is_required'],
                'variantAxis' => (bool)$row['is_variant_axis'],
            ];
        }
        return $result;
    }

    /**
     * Per attribute: products of this set that have a value (any language/store) – removing the attribute from the
     * set hides these values (they stay stored and come back when the attribute is added again).
     *
     * @return array<int, int>
     */
    public function productsWithValues(int $set): array
    {
        $result = [];
        foreach (BackendType::cases() as $type) {
            $qb = $this->connectionPool->getQueryBuilderForTable($type->table());
            $qb->getRestrictions()->removeAll();
            $rows = $qb->selectLiteral('v.attribute', 'COUNT(DISTINCT v.product) AS products')
                ->from($type->table(), 'v')
                ->join('v', ProductRowRepository::TABLE, 'p', $qb->expr()->eq('p.uid', $qb->quoteIdentifier('v.product')))
                ->where(
                    $qb->expr()->eq('p.attribute_set', $qb->createNamedParameter($set, Connection::PARAM_INT)),
                    $qb->expr()->eq('p.deleted', 0),
                )
                ->groupBy('v.attribute')
                ->executeQuery()->fetchAllAssociative();
            foreach ($rows as $row) {
                $result[(int)$row['attribute']] = max($result[(int)$row['attribute']] ?? 0, (int)$row['products']);
            }
        }
        return $result;
    }

    /** @return list<array{uid: int, title: string, attributes: list<int>}> all groups, also empty ones */
    private function groups(int $set): array
    {
        $qb = $this->qb(AttributeSetRepository::GROUP_TABLE);
        $groups = [];
        foreach ($qb->select('uid', 'title')->from(AttributeSetRepository::GROUP_TABLE)
            ->where($qb->expr()->eq('attribute_set', $qb->createNamedParameter($set, Connection::PARAM_INT)))
            ->orderBy('sorting')->executeQuery()->fetchAllAssociative() as $row) {
            $groups[(int)$row['uid']] = ['uid' => (int)$row['uid'], 'title' => (string)$row['title'], 'attributes' => []];
        }
        if ($groups !== []) {
            $mm = $this->connectionPool->getQueryBuilderForTable(AttributeSetRepository::MM_TABLE);
            foreach ($mm->select('uid_local', 'uid_foreign')->from(AttributeSetRepository::MM_TABLE)
                ->where($mm->expr()->in('uid_local', $mm->createNamedParameter(array_keys($groups), ArrayParameterType::INTEGER)))
                ->orderBy('sorting')->executeQuery()->fetchAllAssociative() as $row) {
                $groups[(int)$row['uid_local']]['attributes'][] = (int)$row['uid_foreign'];
            }
        }
        return array_values($groups);
    }

    /** @return list<string> */
    private function process(array $data, array $commands): array
    {
        return array_values($this->dataHandler($data, $commands)->errorLog);
    }

    private function dataHandler(array $data, array $commands): DataHandler
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start($data, $commands);
        $dataHandler->process_datamap();
        $dataHandler->process_cmdmap();
        return $dataHandler;
    }

    private function qb(string $table): \TYPO3\CMS\Core\Database\Query\QueryBuilder
    {
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        return $qb;
    }
}
