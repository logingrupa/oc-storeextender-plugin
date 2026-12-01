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
 * Rows are addressed in ascending id order to match the order OrderStockLockHandler
 * takes its FOR UPDATE locks in, which is what keeps the two from deadlocking.
 *
 * The write goes through the base query builder: Eloquent's increment() would stamp
 * updated_at on every scored offer.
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
