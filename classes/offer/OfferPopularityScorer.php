<?php

declare(strict_types=1);

namespace Logingrupa\StoreExtender\Classes\Offer;

use Illuminate\Support\Facades\DB;
use Lovata\Shopaholic\Models\Offer;

/**
 * Adds popularity points to offers in one bound UPDATE.
 *
 * A repeated id scores once per occurrence, so the same shade on two order lines earns
 * twice: whereIn() would collapse [5, 5] into a single increment, which is why the
 * occurrences are counted and multiplied into a CASE expression instead.
 *
 * Rows are addressed in ascending id order so this write tends to take locks in the same
 * order OrderStockLockHandler does. InnoDB acquires locks in access-path order, not in
 * binding order, so treat this as reducing deadlock odds rather than ruling them out.
 *
 * The write is one raw bound statement rather than Eloquent: increment() would stamp
 * updated_at on every scored offer. It therefore fires no model event, so a score does not
 * invalidate the cached OfferListStore popularity|desc list. No storefront offer sort asks
 * for that key today (every popularity|desc in the theme is a ProductList or
 * ProductCollection), so an offer sort by popularity has to bring its own invalidation.
 *
 * Failures propagate. OfferPopularityHandler owns the fail-open, because it is the
 * boundary that runs inside checkout; a console caller wants the exception.
 */
class OfferPopularityScorer
{
    /**
     * @param  list<int|string>  $arOfferIDList  repeated ids score once each
     */
    public function add(array $arOfferIDList, int $iWeight): void
    {
        if ($iWeight < 1) {
            return;
        }

        $arCountByID = $this->countByID($arOfferIDList);
        if (empty($arCountByID)) {
            return;
        }

        $this->applyIncrement($arCountByID, $iWeight);
    }

    /**
     * @param  list<int|string>  $arOfferIDList
     * @return array<int, int> occurrences keyed by offer id, ascending
     */
    protected function countByID(array $arOfferIDList): array
    {
        $arValidIDList = [];
        foreach ($arOfferIDList as $mOfferID) {
            $iOfferID = (int) $mOfferID;
            if ($iOfferID > 0) {
                $arValidIDList[] = $iOfferID;
            }
        }

        $arCountByID = array_count_values($arValidIDList);
        ksort($arCountByID, SORT_NUMERIC);

        return $arCountByID;
    }

    /**
     * @param  array<int, int>  $arCountByID
     */
    protected function applyIncrement(array $arCountByID, int $iWeight): void
    {
        [$sStatement, $arBindingList] = $this->buildIncrement($arCountByID, $iWeight);

        DB::statement($sStatement, $arBindingList);
    }

    /**
     * @param  array<int, int>  $arCountByID
     * @return array{0: string, 1: list<int>}
     */
    protected function buildIncrement(array $arCountByID, int $iWeight): array
    {
        $sCase = '';
        $arCaseBindingList = [];
        foreach ($arCountByID as $iOfferID => $iCount) {
            $sCase .= ' WHEN ? THEN ?';
            $arCaseBindingList[] = $iOfferID;
            $arCaseBindingList[] = $iCount * $iWeight;
        }

        $arOfferIDList = array_keys($arCountByID);
        $sPlaceholderList = implode(', ', array_fill(0, count($arOfferIDList), '?'));

        $sStatement = 'UPDATE `'.$this->getTable().'`'
            .' SET popularity = popularity + CASE id'.$sCase.' ELSE 0 END'
            .' WHERE deleted_at IS NULL AND id IN ('.$sPlaceholderList.')';

        return [$sStatement, array_merge($arCaseBindingList, $arOfferIDList)];
    }

    protected function getTable(): string
    {
        return (new Offer())->getTable();
    }
}
