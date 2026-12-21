<?php

// Test cases of typo3-sql.yml (semgrep --test Build/semgrep): "ruleid" lines must be found, "ok" lines must not.
// The first cases are an ORDER BY injection through an Extbase demand object, before and after the fix.

class DemandedRepository
{
    public function vulnerable($demand)
    {
        $uids = '';
        foreach ($demand->getIds() as $id) {
            $uids .= ',' . $id;
        }
        // ruleid: typo3-raw-sql-from-input
        $orderings['FIELD(uid ' . $uids . ')'] = 'ASC';
    }

    public function fixed($demand)
    {
        $uids = array_values(array_filter(array_map('intval', $demand->getIds()), static fn(int $uid): bool => $uid > 0));
        // ok: typo3-raw-sql-from-input
        $orderings['FIELD(uid,' . implode(',', $uids) . ')'] = 'ASC';
    }
}

class QueryParser
{
    public function parseOrderings(array $orderings)
    {
        foreach ($orderings as $propertyName => $order) {
            // ruleid: typo3-raw-sql-from-input
            $this->queryBuilder->getConcreteQueryBuilder()->addOrderBy($propertyName);
        }
    }

    public function parseOrderingsChecked(array $orderings)
    {
        foreach ($orderings as $propertyName => $order) {
            if (preg_match('/^FIELD\(uid\s*((?:,\s*\d+)+)\)$/', $propertyName, $matches) === 1) {
                $uids = array_map('intval', GeneralUtility::intExplode(',', $matches[1], true));
                // ok: typo3-raw-sql-from-input
                $this->queryBuilder->getConcreteQueryBuilder()->addOrderBy('FIELD(uid,' . implode(',', $uids) . ')');
            }
        }
    }
}

class Repository
{
    public function find($request, int $folder, $pids)
    {
        $qb = $this->pool->getQueryBuilderForTable('x');
        $uid = $request->getQueryParams()['uid'];
        // ruleid: typo3-raw-sql-from-input
        $qb->where($qb->expr()->eq('uid', $uid));
        // ok: typo3-raw-sql-from-input
        $qb->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid, Connection::PARAM_INT)));
        // ok: typo3-raw-sql-from-input
        $qb->where($qb->expr()->eq('uid', (int)$uid));
        // ruleid: typo3-raw-sql-from-input
        $qb->andWhere('pid = ' . $request->getParsedBody()['pid']);
        // ok: typo3-raw-sql-from-input
        $qb->andWhere('pid = ' . $folder);
        // ruleid: typo3-raw-sql-from-input
        $qb->andWhere($qb->expr()->in('pid', $pids));
        // ruleid: typo3-raw-sql-from-input
        $this->connection->executeQuery('SELECT * FROM x WHERE title = "' . $request->getArgument('title') . '"');
        // ok: typo3-raw-sql-from-input
        $query->in('uid', $request->getArgument('ids'));
    }
}
