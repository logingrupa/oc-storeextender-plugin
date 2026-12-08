<?php

require_once __DIR__.'/../StoreExtenderPluginTestCase.php';

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use October\Rain\Database\Schema\Blueprint;
use System\Classes\UpdateManager;
use Logingrupa\StoreExtender\Classes\Helper\ColorFamilyHelper;

/**
 * Confidence ordering for many families on one read.
 *
 * The collections hub ranks every family on one page, so the ranking read has to stay
 * at one query however many families the page carries. These tests pin the two
 * properties a plain output comparison cannot see: that the batch spends exactly one
 * query, and that each family's tie order is positioned against itself rather than
 * against the union.
 *
 * Selective migration (FamilyPropertySyncTest pattern): the full Lovata.Shopaholic
 * chain is SQLite-incompatible, so only the offer colors table and an offers stub are
 * built. The confidence read touches nothing else.
 */
class OfferConfidenceBatchTest extends StoreExtenderPluginTestCase
{
    protected $autoMigrate = false;

    /** Cache key hasOfferColorColumn() memoizes the schema check under */
    const COLUMN_CACHE_KEY = ColorFamilyHelper::CACHE_KEY_COLUMN_PREFIX.'confidence_column';

    public function setUp(): void
    {
        parent::setUp();

        UpdateManager::instance()->migratePlugin('Lovata.Toolbox');

        require_once __DIR__.'/../../updates/create_table_offer_colors.php';
        require_once __DIR__.'/../../updates/update_table_offer_colors_add_confidence.php';
        (new \Logingrupa\StoreExtender\Updates\CreateTableOfferColors())->up();
        (new \Logingrupa\StoreExtender\Updates\UpdateTableOfferColorsAddConfidence())->up();

        $this->createStubTable('lovata_shopaholic_offers', function (Blueprint $obTable) {
            $obTable->increments('id');
            $obTable->integer('product_id')->nullable();
            $obTable->boolean('active')->default(true);
            $obTable->string('name')->nullable();
            $obTable->string('external_id')->nullable();
            // the Offer model's Sortable global scope orders every query by it
            $obTable->integer('sort_order')->nullable();
            $obTable->timestamp('deleted_at')->nullable();
            $obTable->timestamps();
        });

        $this->forgetColumnMemo();
    }

    public function tearDown(): void
    {
        $this->forgetColumnMemo();

        parent::tearDown();
    }

    /**
     * Confidence 2 > 4 > 3 > 1, so each family is asserted against that order directly.
     * The per-family entry point delegates here, so it is not a second implementation to
     * compare against.
     */
    public function testEveryFamilyIsOrderedOnOneQuery()
    {
        $this->makeOffer(1, 0.10);
        $this->makeOffer(2, 0.90);
        $this->makeOffer(3, 0.50);
        $this->makeOffer(4, 0.70);

        $arActual = $this->captureQueries(function () {
            return ColorFamilyHelper::orderOfferIdsByConfidenceBatch([
                'red'  => [1, 2, 3],
                'blue' => [3, 4],
                'gold' => [2, 4, 1],
            ]);
        }, $arQueryLog);

        $this->assertSame(
            ['red' => [2, 3, 1], 'blue' => [4, 3], 'gold' => [2, 4, 1]],
            $arActual,
            'every family keeps its key, its position in the map, and its own order'
        );
        $this->assertCount(1, $arQueryLog, 'three families must cost one confidence read, not three');
    }

    /**
     * The single-family entry point is a wrapper, so what is pinned is that unwrapping
     * the one key does not lose the ordering.
     */
    public function testTheSingleFamilyEntryPointUnwrapsTheBatch()
    {
        $this->makeOffer(1, 0.10);
        $this->makeOffer(2, 0.90);
        $this->makeOffer(3, 0.50);

        $this->assertSame([2, 3, 1], ColorFamilyHelper::orderOfferIdsByConfidence([1, 2, 3]));
        $this->assertSame([], ColorFamilyHelper::orderOfferIdsByConfidence([]));
        $this->assertSame([7], ColorFamilyHelper::orderOfferIdsByConfidence([7]));
    }

    /**
     * assertSame compares keys, and a list that already starts at 0 cannot tell a
     * reindexing apart from a passthrough, so the inputs here carry non-zero keys.
     */
    public function testASparseKeyedListComesBackAsAList()
    {
        $this->makeOffer(1, 0.10);
        $this->makeOffer(2, 0.90);
        $this->makeOffer(3, 0.50);

        $this->assertSame([2, 3, 1], ColorFamilyHelper::orderOfferIdsByConfidence([5 => 1, 9 => 2, 12 => 3]));
        $this->assertSame([7], ColorFamilyHelper::orderOfferIdsByConfidence([3 => 7]));
        $this->assertSame(
            ['red' => [2, 1]],
            ColorFamilyHelper::orderOfferIdsByConfidenceBatch(['red' => [4 => 1, 8 => 2]])
        );
    }

    /**
     * The tie-break is the incoming position, so it has to be read per family. Scored
     * against the union instead, a family whose own order differs from the union's
     * would silently reorder.
     */
    public function testATieKeepsEachFamilysOwnIncomingOrder()
    {
        $this->makeOffer(1, 0.50);
        $this->makeOffer(2, 0.50);
        $this->makeOffer(3, 0.90);

        $arActual = ColorFamilyHelper::orderOfferIdsByConfidenceBatch([
            'red'  => [1, 2, 3],
            'blue' => [2, 1, 3],
        ]);

        $this->assertSame([3, 1, 2], $arActual['red'], 'red keeps 1 before 2');
        $this->assertSame([3, 2, 1], $arActual['blue'], 'blue keeps 2 before 1 on the same tie');
    }

    public function testAFamilyUnderTwoOffersIsLeftAloneAndCostsNoQuery()
    {
        $this->makeOffer(1, 0.50);

        $arActual = $this->captureQueries(function () {
            return ColorFamilyHelper::orderOfferIdsByConfidenceBatch(['red' => [1], 'blue' => []]);
        }, $arQueryLog, $arFullLog);

        $this->assertSame(['red' => [1], 'blue' => []], $arActual);
        $this->assertSame(
            [],
            array_column($arFullLog, 'query'),
            'nothing to rank must not reach the database at all, schema check included'
        );
    }

    public function testTheConfidenceReadCarriesNoSortOrderAndBindsNothing()
    {
        $this->makeOffer(1, 0.10);
        $this->makeOffer(2, 0.90);

        $this->captureQueries(function () {
            return ColorFamilyHelper::orderOfferIdsByConfidenceBatch(['red' => [1, 2]]);
        }, $arQueryLog);

        $this->assertCount(1, $arQueryLog);
        $sSql = $arQueryLog[0]['query'];

        $this->assertStringNotContainsStringIgnoringCase('order by', $sSql, 'Sortable order by is dead weight here, pluck() discards it');
        $this->assertStringContainsString('deleted_at', $sSql, 'the soft delete scope must survive reorder()');
        $this->assertSame([], $arQueryLog[0]['bindings'], 'whereIntegerInRaw must inline the ids');
    }

    public function testASoftDeletedOfferIsLeftOut()
    {
        $this->makeOffer(1, 0.10);
        $this->makeOffer(2, 0.90);
        DB::table('lovata_shopaholic_offers')->where('id', 2)->update(['deleted_at' => '2026-01-01 00:00:00']);

        $arActual = ColorFamilyHelper::orderOfferIdsByConfidenceBatch(['red' => [1, 2]]);

        $this->assertSame([1, 2], $arActual['red'], 'with only offer 1 scored the list keeps its incoming order');
    }

    /**
     * Fail-safe shared with the per-family path: an undeployed confidence migration
     * must leave the order untouched rather than throw.
     */
    public function testAMissingConfidenceColumnKeepsTheIncomingOrder()
    {
        $this->makeOffer(1, 0.10);
        $this->makeOffer(2, 0.90);

        Schema::table('logingrupa_storeextender_offer_colors', function (Blueprint $obTable) {
            $obTable->dropColumn('confidence');
        });
        $this->forgetColumnMemo();

        try {
            $arActual = ColorFamilyHelper::orderOfferIdsByConfidenceBatch(['red' => [2, 1]]);
            $this->assertSame([2, 1], $arActual['red'], 'no column means no reordering');
        }
        finally {
            $this->forgetColumnMemo();
        }
    }

    /**
     * hasOfferColorColumn() memoizes in a static property and in the cache, and
     * phpunit.xml sets backupStaticProperties="false", so a stale false would leak
     * into every later test in this process.
     */
    protected function forgetColumnMemo(): void
    {
        $obProperty = new \ReflectionProperty(ColorFamilyHelper::class, 'arHasColumnMemo');
        $obProperty->setAccessible(true);
        $obProperty->setValue(null, []);

        Cache::forget(self::COLUMN_CACHE_KEY);
    }

    /**
     * The confidence read is the only query that joins the colors table, so the join is
     * what separates it from hasOfferColorColumn()'s schema check on the same table.
     *
     * @param callable   $cbRun
     * @param array      $arQueryLog only the confidence reads, by reference
     * @param array|null $arFullLog  every query, by reference, for the no-query assertions
     * @return mixed whatever $cbRun returns
     */
    protected function captureQueries($cbRun, &$arQueryLog, &$arFullLog = null)
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $mResult = $cbRun();
        }
        finally {
            $arFullLog = DB::getQueryLog();
            $arQueryLog = array_values(array_filter(
                $arFullLog,
                static fn (array $arQuery): bool => stripos($arQuery['query'], 'offer_colors') !== false
                    && stripos($arQuery['query'], 'join') !== false
            ));
            DB::disableQueryLog();
        }

        return $mResult;
    }

    protected function makeOffer(int $iOfferId, float $fConfidence): void
    {
        $sUuid = 'uuid-'.$iOfferId;

        DB::table('lovata_shopaholic_offers')->insert([
            'id'          => $iOfferId,
            'product_id'  => 1,
            'active'      => 1,
            'name'        => 'Shade '.$iOfferId,
            'external_id' => $sUuid,
            'sort_order'  => 100 - $iOfferId,
        ]);

        DB::table('logingrupa_storeextender_offer_colors')->insert([
            'offer_uuid' => $sUuid,
            'family'     => 'red',
            'confidence' => $fConfidence,
        ]);
    }

    protected function createStubTable($sTableName, $cbDefineTable)
    {
        if (Schema::hasTable($sTableName)) {
            return;
        }
        Schema::create($sTableName, $cbDefineTable);
    }
}
