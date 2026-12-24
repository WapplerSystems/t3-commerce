<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Api;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * "Authorization: Bearer <secret>" → the key (only its sha256 is stored; compared in constant time by the hash
 * lookup). Disabled, expired keys and requests from an address outside allowed_ips are refused with 401 – the
 * answer does not tell which of these it was.
 */
final readonly class ApiAuthenticator
{
    public const TABLE = 'tx_wscommerce_apikey';

    public function __construct(private ConnectionPool $connectionPool) {}

    /** @throws ApiException 401 */
    public function authenticate(ServerRequestInterface $request, int $now): ApiKey
    {
        $header = $request->getHeaderLine('Authorization');
        if (preg_match('/^Bearer\s+(\S{20,200})$/', $header, $m) !== 1) {
            throw new ApiException(401, 'Unauthorized', 'Send the API key as "Authorization: Bearer <key>".');
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb->getRestrictions()->removeAll();
        $row = $qb->select('*')->from(self::TABLE)
            ->where($qb->expr()->eq('token_hash', $qb->createNamedParameter(hash('sha256', $m[1]))), $qb->expr()->eq('deleted', 0))
            ->executeQuery()->fetchAssociative();
        $ip = ($request->getAttribute('normalizedParams') ?? NormalizedParams::createFromRequest($request))->getRemoteAddress();
        if ($row === false
            || (int)$row['hidden'] === 1
            || ((int)$row['expires'] > 0 && (int)$row['expires'] <= $now)
            || (trim((string)$row['allowed_ips']) !== '' && !GeneralUtility::cmpIP($ip, self::ipList((string)$row['allowed_ips'])))
        ) {
            throw new ApiException(401, 'Unauthorized', 'Unknown, disabled or expired key, or not allowed from this address.');
        }
        // last use, at most once a minute (no write per request)
        if ((int)$row['last_used'] < $now - 60) {
            $this->connectionPool->getConnectionForTable(self::TABLE)->update(self::TABLE, ['last_used' => $now], ['uid' => (int)$row['uid']]);
        }
        return new ApiKey(
            (int)$row['uid'],
            (string)$row['title'],
            array_values(array_intersect(ApiKey::knownScopes(), GeneralUtility::trimExplode(',', (string)$row['scopes'], true))),
            GeneralUtility::trimExplode(',', (string)$row['stores'], true),
            (int)($row['be_user'] ?? 0),
            (int)($row['product_folder'] ?? 0),
        );
    }

    /** lines / commas → the comma list cmpIP() expects */
    private static function ipList(string $text): string
    {
        return implode(',', array_filter(array_map('trim', preg_split('/[\s,]+/', $text) ?: [])));
    }
}
