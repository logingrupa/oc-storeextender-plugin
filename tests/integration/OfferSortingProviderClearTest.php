<?php

require_once __DIR__ . '/../StoreExtenderPluginTestCase.php';

use Logingrupa\StoreExtender\Classes\Event\Offer\OfferSortingProvider;
use Lovata\Shopaholic\Models\Offer;

/**
 * Both sort lists are stored with CCache::forever, so a key that is never cleared is
 * never corrected either. Until this was added, the provider only cleared on create,
 * delete and restore, which left a RENAMED offer sitting in its old position in the
 * /pr/:slug/:offer? colour table (pages/product-info.htm asks for name|asc by name)
 * until some unrelated offer happened to be created or deleted.
 *
 * What is asserted is which key a save invalidates, not the cache write itself.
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
     * created already drops both keys. Repeating it here would be a second rebuild, and
     * wasChanged() cannot be trusted on insert anyway: an untouched default like
     * popularity is absent from the change set, so a new offer would miss that list.
     */
    public function testANewOfferIsLeftToTheCreatedListener()
    {
        $obOffer = $this->makeSavedOffer(['name' => 'Ruby Red']);
        $obOffer->wasRecentlyCreated = true;

        $this->assertSame([], (new OfferSortingProvider())->resolveChangedSortingList($obOffer));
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
