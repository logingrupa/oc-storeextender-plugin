<?php

declare(strict_types=1);

namespace Logingrupa\StoreExtender\Classes\Event\Offer;

use Illuminate\Support\Facades\DB;
use Lovata\Shopaholic\Classes\Store\OfferListStore;
use Lovata\Shopaholic\Models\Offer;

/**
 * Answers the two offer sort keys this plugin owns, and nothing else.
 *
 * Returning null for an unrecognised key is the contract, not a convenience:
 * Shopaholic takes the first non-empty array answer and breaks, so a catch-all answer
 * latches one order onto every present and future key, while false would stop later
 * listeners from being asked at all.
 *
 * orderBy(), never orderByDesc(): Offer is Sortable, and SortableScope only drops its
 * own sort_order clause for orderBy, reorder and groupBy. Under orderByDesc the
 * ranking query cannot use se_offer_popularity_idx.
 *
 * Both lists carry every non-deleted offer, inactive included, mirroring SORT_NEW -
 * callers intersect with active() themselves, and activating an offer then needs no
 * invalidation.
 */
final class OfferSortingProvider
{
    const SORT_POPULARITY_DESC = 'popularity|desc';
    const SORT_NAME_ASC = 'name|asc';

    /**
     * @param  \Illuminate\Events\Dispatcher  $obEvent
     */
    public function subscribe($obEvent): void
    {
        $obEvent->listen('shopaholic.sorting.offer.get.list', [$this, 'getSortingList']);

        $obEvent->listen('eloquent.created: '.Offer::class, [$this, 'clearCachedLists']);
        $obEvent->listen('eloquent.deleted: '.Offer::class, [$this, 'clearCachedLists']);
        $obEvent->listen('eloquent.restored: '.Offer::class, [$this, 'clearCachedLists']);
        $obEvent->listen('eloquent.updated: '.Offer::class, [$this, 'clearChangedLists']);
    }

    /**
     * @param  mixed  $mSorting
     * @return list<int>|null null leaves the key to other listeners
     */
    public function getSortingList($mSorting): ?array
    {
        if ($mSorting === self::SORT_POPULARITY_DESC) {
            return $this->getByPopularityDESC();
        }

        if ($mSorting === self::SORT_NAME_ASC) {
            return $this->getByNameASC();
        }

        return null;
    }

    /**
     * Creating, deleting or restoring an offer must drop both lists, because
     * applySorting() discards any id the cached list does not carry - a new offer would
     * otherwise stay invisible in every sorted grid until the key expired.
     *
     * After commit, so a concurrent reader cannot refill the key from a transaction that
     * has not landed yet. Outside a transaction this runs immediately.
     */
    public function clearCachedLists(): void
    {
        $this->clearList([self::SORT_POPULARITY_DESC, self::SORT_NAME_ASC]);
    }

    /**
     * The sorted id lists are stored with CCache::forever and never expire on their own, so
     * a rename has to drop name|asc for the order to follow.
     *
     * Only the key whose column moved is dropped: a price or quantity save is the common
     * case and must not cost a 6.7k-id rebuild.
     *
     * Bound to eloquent.updated, not eloquent.saved: syncChanges() runs inside
     * performUpdate() only when the row was dirty, while saved fires either way, so a clean
     * save would re-read the previous save's wasChanged() values. updated cannot fire on an
     * insert, which the created listener already covers.
     *
     * @param  mixed  $obOffer
     */
    public function clearChangedLists($obOffer): void
    {
        $this->clearList($this->resolveChangedSortingList($obOffer));
    }

    /**
     * Separate from the clearing so the decision can be asserted without a cache or a
     * transaction, and so this class stays final.
     *
     * @param  mixed  $obOffer
     * @return list<string> the keys this save invalidated, in key order
     */
    public function resolveChangedSortingList($obOffer): array
    {
        if (!$obOffer instanceof Offer) {
            return [];
        }

        $arSortingList = [];
        if ($obOffer->wasChanged('name')) {
            $arSortingList[] = self::SORT_NAME_ASC;
        }
        if ($obOffer->wasChanged('popularity')) {
            $arSortingList[] = self::SORT_POPULARITY_DESC;
        }

        return $arSortingList;
    }

    /**
     * @param  list<string>  $arSortingList
     */
    protected function clearList(array $arSortingList): void
    {
        if (empty($arSortingList)) {
            return;
        }

        DB::connection()->afterCommit(function () use ($arSortingList) {
            foreach ($arSortingList as $sSorting) {
                OfferListStore::instance()->sorting->clear($sSorting);
            }
        });
    }

    /**
     * @return list<int>
     */
    protected function getByPopularityDESC(): array
    {
        return Offer::orderBy('popularity', 'desc')
            ->orderBy('id', 'desc')
            ->toBase()
            ->pluck('id')
            ->all();
    }

    /**
     * Base column, not the translated one: the /pr/ colour table has always ordered by
     * it, and switching would reorder /en, /ru and the whole .no storefront.
     *
     * @return list<int>
     */
    protected function getByNameASC(): array
    {
        return Offer::orderBy('name', 'asc')
            ->toBase()
            ->pluck('id')
            ->all();
    }
}
