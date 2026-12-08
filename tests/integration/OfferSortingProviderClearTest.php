<?php

require_once __DIR__ . '/../StoreExtenderPluginTestCase.php';

use Illuminate\Events\Dispatcher;
use Kharanenka\Helper\CCache;
use Logingrupa\StoreExtender\Classes\Event\Offer\OfferSortingProvider;
use Lovata\Shopaholic\Classes\Store\Offer\SortingListStore;
use Lovata\Shopaholic\Models\Offer;

/**
 * Both sort lists are stored with CCache::forever, so a key that is never cleared is
 * never corrected either. The /pr/:slug/:offer? colour table asks for name|asc by name
 * (pages/product-info.htm), so the order only follows a rename if that key is dropped.
 *
 * What is asserted is which key an update invalidates, and which event carries it, not
 * the cache write itself.
 */
class OfferSortingProviderClearTest extends StoreExtenderPluginTestCase
{
    /**
     * @var bool Nothing is saved or queried; constructing a Lovata model only needs the
     * core modules, and Shopaholic's schema does not build on SQLite anyway.
     */
    protected $autoMigrate = false;

    public function testARenameInvalidatesOnlyTheNameList()
    {
        $this->assertSame(
            [OfferSortingProvider::SORT_NAME_ASC],
            $this->resolve(['name' => 'Ruby Red'])
        );
    }

    public function testAPopularityEditInvalidatesOnlyThePopularityList()
    {
        $this->assertSame(
            [OfferSortingProvider::SORT_POPULARITY_DESC],
            $this->resolve(['popularity' => 42])
        );
    }

    public function testBothColumnsMovingInvalidatesBothLists()
    {
        $this->assertSame(
            [OfferSortingProvider::SORT_NAME_ASC, OfferSortingProvider::SORT_POPULARITY_DESC],
            $this->resolve(['name' => 'Ruby Red', 'popularity' => 42])
        );
    }

    /**
     * The common save. A price or quantity edit must not cost a 6.7k-id rebuild.
     */
    public function testASaveThatMovesNeitherColumnInvalidatesNothing()
    {
        $this->assertSame([], $this->resolve(['quantity' => 7]));
    }

    /**
     * The guard against this binding: Model::finishSave() fires saved whether or not the
     * row was dirty, while syncChanges() only runs inside performUpdate() when it was. On
     * saved, a clean save therefore re-reads the PREVIOUS save's wasChanged() values and
     * drops a key nothing moved. updated fires only after syncChanges(), and never on an
     * insert, which the created listener already covers.
     */
    public function testTheChangeListenerIsBoundToUpdatedAndNotSaved()
    {
        $obSpy = new class {
            /** @var array<string, mixed> */
            public $arListenerList = [];

            public function listen($sEvent, $mHandler)
            {
                $this->arListenerList[$sEvent] = $mHandler;
            }
        };

        (new OfferSortingProvider())->subscribe($obSpy);

        $this->assertArrayHasKey('eloquent.updated: '.Offer::class, $obSpy->arListenerList);
        $this->assertArrayNotHasKey(
            'eloquent.saved: '.Offer::class,
            $obSpy->arListenerList,
            'saved fires on a clean save with stale changes, so it must not carry this'
        );
    }

    /**
     * No insert special case remains: eloquent.updated cannot fire on one, so the flag is
     * not consulted. Keeping a wasRecentlyCreated guard here would skip a rename made on
     * an instance created earlier in the same request, because the flag stays true.
     */
    public function testARecentlyCreatedInstanceStillResolvesARename()
    {
        $obOffer = $this->makeSavedOffer(['name' => 'Ruby Red']);
        $obOffer->wasRecentlyCreated = true;

        $this->assertSame(
            [OfferSortingProvider::SORT_NAME_ASC],
            (new OfferSortingProvider())->resolveChangedSortingList($obOffer)
        );
    }

    /**
     * The whole chain on one real dispatch: binding, callback, afterCommit and the store
     * clear. The resolver tests and the dispatcher spy both still pass if the callback
     * stops clearing, so this is the test that holds the behaviour.
     */
    public function testTheRealUpdatedEventDropsOnlyTheRenamedKey()
    {
        $this->seedSortingCache(OfferSortingProvider::SORT_NAME_ASC, [9, 8]);
        $this->seedSortingCache(OfferSortingProvider::SORT_POPULARITY_DESC, [7, 6]);

        $obDispatcher = new Dispatcher();
        (new OfferSortingProvider())->subscribe($obDispatcher);

        $obDispatcher->dispatch(
            'eloquent.updated: '.Offer::class,
            [$this->makeSavedOffer(['name' => 'Ruby Red'])]
        );

        $this->assertSame([], $this->readSortingCache(OfferSortingProvider::SORT_NAME_ASC), 'the rename must drop name|asc');
        $this->assertSame([7, 6], $this->readSortingCache(OfferSortingProvider::SORT_POPULARITY_DESC), 'popularity|desc must survive a rename');
    }

    /**
     * A clean save reaching the listener must leave both keys alone. Paired with the
     * binding assertion: that one pins which event carries it, this one pins that an
     * unchanged row costs no rebuild even if the event does arrive.
     */
    public function testTheRealUpdatedEventOnAnUnchangedOfferDropsNothing()
    {
        $this->seedSortingCache(OfferSortingProvider::SORT_NAME_ASC, [9, 8]);
        $this->seedSortingCache(OfferSortingProvider::SORT_POPULARITY_DESC, [7, 6]);

        $obDispatcher = new Dispatcher();
        (new OfferSortingProvider())->subscribe($obDispatcher);

        $obDispatcher->dispatch('eloquent.updated: '.Offer::class, [$this->makeSavedOffer(['quantity' => 7])]);

        $this->assertSame([9, 8], $this->readSortingCache(OfferSortingProvider::SORT_NAME_ASC));
        $this->assertSame([7, 6], $this->readSortingCache(OfferSortingProvider::SORT_POPULARITY_DESC));
    }

    public function testSomethingOtherThanAnOfferInvalidatesNothing()
    {
        $obProvider = new OfferSortingProvider();

        $this->assertSame([], $obProvider->resolveChangedSortingList(null));
        $this->assertSame([], $obProvider->resolveChangedSortingList(new stdClass()));
    }

    /**
     * @param  array<string, mixed>  $arAttributeList
     * @return list<string>
     */
    protected function resolve(array $arAttributeList): array
    {
        return (new OfferSortingProvider())->resolveChangedSortingList($this->makeSavedOffer($arAttributeList));
    }

    /**
     * syncChanges() is what Eloquent itself calls after a successful save, so this is the
     * state a real saved model is in when the listener runs.
     *
     * @param  array<string, mixed>  $arAttributeList
     */
    /**
     * Written with the store's own tags and key so the assertion reads what production
     * reads, without building Shopaholic's SQLite-incompatible schema.
     *
     * @param list<int> $arOfferIdList
     */
    protected function seedSortingCache(string $sSorting, array $arOfferIdList): void
    {
        CCache::forever([SortingListStore::class], $sSorting, $arOfferIdList);
    }

    /**
     * @return array
     */
    protected function readSortingCache(string $sSorting): array
    {
        return (array) CCache::get([SortingListStore::class], $sSorting);
    }

    protected function makeSavedOffer(array $arAttributeList): Offer
    {
        $obOffer = new Offer();
        foreach ($arAttributeList as $sField => $mValue) {
            $obOffer->{$sField} = $mValue;
        }
        $obOffer->syncChanges();

        return $obOffer;
    }
}
