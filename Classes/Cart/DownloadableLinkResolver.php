<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Cart;

use WapplerSystems\Commerce\Cart\Exception\CartException;
use WapplerSystems\Commerce\Pricing\Amount;
use WapplerSystems\Commerce\Product\DownloadableLinkRepository;

/**
 * Which download links a cart line of a downloadable product contains: every link without price, plus the optional
 * (priced) links the customer ticked. Stored on the line as options "_links" (sorted uids of ALL bought links, so the
 * line key changes with the choice). A product with only optional links needs at least one of them.
 */
final class DownloadableLinkResolver
{
    public const OPTION_KEY = '_links';

    public function __construct(private readonly DownloadableLinkRepository $links) {}

    /**
     * @param array<int|string, mixed> $chosen uids of ticked optional links
     * @return list<int> all bought links; empty for products without links
     * @throws CartException
     */
    public function normalize(int $product, array $chosen): array
    {
        $chosen = array_map(intval(...), array_filter($chosen, is_scalar(...)));
        $result = [];
        $optional = [];
        foreach ($this->links->findForProduct($product) as $link) {
            $uid = (int)$link['uid'];
            if (!$link['optional']) {
                $result[] = $uid;
            } else {
                $optional[] = $uid;
                if (in_array($uid, $chosen, true)) {
                    $result[] = $uid;
                }
            }
        }
        // a link of another product (or none at all); links without price may be sent along, they are included anyway
        if (array_diff($chosen, $optional, $result) !== []) {
            throw new CartException('links_invalid');
        }
        if ($result === [] && $optional !== []) {
            throw new CartException('links_required');
        }
        sort($result);
        return $result;
    }

    /** @param list<int> $bought */
    public function surcharge(int $product, array $bought): Amount
    {
        $total = Amount::zero();
        foreach ($this->links->findForProduct($product) as $link) {
            if ($link['optional'] && in_array((int)$link['uid'], $bought, true)) {
                $total = $total->add(new Amount((string)$link['price']));
            }
        }
        return $total;
    }

    /**
     * @param list<int> $bought
     * @return list<string> titles of the bought links
     */
    public function titles(int $product, array $bought): array
    {
        $titles = [];
        foreach ($this->links->findForProduct($product) as $link) {
            if (in_array((int)$link['uid'], $bought, true)) {
                $titles[] = (string)$link['title'];
            }
        }
        return $titles;
    }
}
