<?php

use PHPUnit\Framework\TestCase;
use Logingrupa\StoreExtender\Classes\Event\Offer\OfferSortingProvider;
use Lovata\Shopaholic\Classes\Store\ProductListStore;

/**
 * The provider replaced a class that answered EVERY custom offer sort key with one
 * name-ordered list. That was invisible until something asked for another key, and then
 * it answered the wrong order - cached forever, because Shopaholic stores the first
 * non-empty array answer and breaks out of the listener loop.
 *
 * So the contract under test is the refusal: an unrecognised key must come back null,
 * which Shopaholic drops, leaving the key to any other plugin that does own it. Returning
 * false instead would stop later listeners from being asked at all.
 */
class OfferSortingProviderTest extends TestCase
{
    public function testAnUnrecognisedSortKeyIsRefusedSoOtherListenersStillAnswer()
    {
        $obProvider = new OfferSortingProvider();

        $this->assertNull($obProvider->getSortingList('rating|desc'));
        $this->assertNull($obProvider->getSortingList('price|asc'));
        $this->assertNull($obProvider->getSortingList('new'));
        $this->assertNull($obProvider->getSortingList(''));
        $this->assertNull($obProvider->getSortingList(null));
    }

    /**
     * One dropdown has to stay valid for products and offers alike, so the offer key is
     * the same string Shopaholic already uses for products.
     */
    public function testThePopularityKeyMatchesTheProductStoreKey()
    {
        $this->assertSame(ProductListStore::SORT_POPULARITY_DESC, OfferSortingProvider::SORT_POPULARITY_DESC);
    }

    /**
     * /pr/:slug/:offer? asks for this key by name; if the provider ever stops answering
     * it, getCustomSortingList() returns [] and applySorting([]) empties the collection,
     * so that page's colour table renders blank.
     */
    public function testTheNameKeyIsStillOwned()
    {
        $this->assertSame('name|asc', OfferSortingProvider::SORT_NAME_ASC);
    }
}
