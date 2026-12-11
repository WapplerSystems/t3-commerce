<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Backend\Form;

use Doctrine\DBAL\ArrayParameterType;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use WapplerSystems\Commerce\Attribute\AttributeDefinitionRepository;

/** Labels, units, flags and option labels of attributes (default language) for the backend product form. */
final class AttributeFormData
{
    /** @var array<int, array{uid: int, code: string, label: string, unit: string, input: string, required: bool, translatable: bool, siteScoped: bool, variantAxis: bool, options: array<int, string>}> */
    private array $cache = [];

    public function __construct(private readonly ConnectionPool $connectionPool) {}

    /**
     * @param list<int> $uids
     * @return array<int, array{uid: int, code: string, label: string, unit: string, input: string, required: bool, translatable: bool, siteScoped: bool, variantAxis: bool, options: array<int, string>}>
     */
    public function get(array $uids): array
    {
        $missing = array_values(array_diff($uids, array_keys($this->cache)));
        if ($missing !== []) {
            $qb = $this->connectionPool->getQueryBuilderForTable(AttributeDefinitionRepository::TABLE);
            $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
            $rows = $qb->select('uid', 'code', 'label', 'unit', 'frontend_input', 'is_required', 'is_translatable', 'is_site_scoped', 'is_variant_axis')
                ->from(AttributeDefinitionRepository::TABLE)
                ->where($qb->expr()->in('uid', $qb->createNamedParameter($missing, ArrayParameterType::INTEGER)))
                ->executeQuery()->fetchAllAssociative();
            $qb = $this->connectionPool->getQueryBuilderForTable(AttributeDefinitionRepository::OPTION_TABLE);
            $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
            $options = [];
            foreach ($qb->select('uid', 'attribute', 'label')->from(AttributeDefinitionRepository::OPTION_TABLE)
                ->where(
                    $qb->expr()->in('attribute', $qb->createNamedParameter($missing, ArrayParameterType::INTEGER)),
                    $qb->expr()->in('sys_language_uid', [0, -1]),
                )
                ->orderBy('sorting')->executeQuery()->fetchAllAssociative() as $option) {
                $options[(int)$option['attribute']][(int)$option['uid']] = (string)$option['label'];
            }
            foreach ($rows as $row) {
                $uid = (int)$row['uid'];
                $this->cache[$uid] = [
                    'uid' => $uid,
                    'code' => (string)$row['code'],
                    'label' => (string)$row['label'],
                    'unit' => (string)$row['unit'],
                    'input' => (string)$row['frontend_input'],
                    'required' => (bool)$row['is_required'],
                    'translatable' => (bool)$row['is_translatable'],
                    'siteScoped' => (bool)$row['is_site_scoped'],
                    'variantAxis' => (bool)$row['is_variant_axis'],
                    'options' => $options[$uid] ?? [],
                ];
            }
        }
        return array_intersect_key($this->cache, array_flip($uids));
    }
}
