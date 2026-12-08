<?php

declare(strict_types=1);

require_once __DIR__ . '/../StoreExtenderPluginTestCase.php';

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Logingrupa\StoreExtender\Classes\Event\AgentCommerce\OfferPopularityBridge;
use Logingrupa\StoreExtender\Classes\Helper\AgentCommerceUrlHelper;
use Logingrupa\StoreExtender\Classes\Helper\ShareCartUrlHelper;
use October\Rain\Database\Schema\Blueprint;

class OfferPopularityAndDiscoveryTest extends StoreExtenderPluginTestCase
{
    protected $autoMigrate = false;

    public function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        if (! Schema::hasTable('lovata_shopaholic_offers')) {
            Schema::create('lovata_shopaholic_offers', static function (Blueprint $obTable): void {
                $obTable->increments('id');
                $obTable->boolean('active')->default(true);
                $obTable->unsignedInteger('product_id')->default(1);
                $obTable->string('name')->default('');
                $obTable->integer('quantity')->default(5);
                $obTable->integer('sort_order')->default(0);
                $obTable->unsignedInteger('popularity')->default(0);
                $obTable->softDeletes();
                $obTable->timestamps();
            });
        } elseif (! Schema::hasColumn('lovata_shopaholic_offers', 'popularity')) {
            Schema::table('lovata_shopaholic_offers', static function (Blueprint $obTable): void {
                $obTable->unsignedInteger('popularity')->default(0);
            });
        }
    }

    public function tearDown(): void
    {
        OfferPopularityBridge::clearCache();
        Cache::flush();
        parent::tearDown();
    }

    public function testOfferPopularityBridgeRegistersSortOptionAndReturnsScoredOffersSortedDesc(): void
    {
        $iUnscored = (int) DB::table('lovata_shopaholic_offers')->insertGetId([
            'active' => 1,
            'product_id' => 1,
            'name' => 'Unscored',
            'popularity' => 0,
        ]);
        $iLow = (int) DB::table('lovata_shopaholic_offers')->insertGetId([
            'active' => 1,
            'product_id' => 1,
            'name' => 'Low',
            'popularity' => 4,
        ]);
        $iHigh = (int) DB::table('lovata_shopaholic_offers')->insertGetId([
            'active' => 1,
            'product_id' => 1,
            'name' => 'High',
            'popularity' => 25,
        ]);
        $iDeleted = (int) DB::table('lovata_shopaholic_offers')->insertGetId([
            'active' => 1,
            'product_id' => 1,
            'name' => 'Deleted',
            'popularity' => 99,
            'deleted_at' => now(),
        ]);

        $arOptionResponses = Event::dispatch('agentcommerce.lookup.sortOptions');
        $arMerged = [];
        foreach ((array) $arOptionResponses as $mResp) {
            if (is_array($mResp)) {
                $arMerged = array_merge($arMerged, $mResp);
            }
        }
        $this->assertArrayHasKey('popularity', $arMerged);

        // Unknown sort key returns null from bridge.
        $arUnknownResponses = array_filter((array) Event::dispatch('agentcommerce.lookup.resolveSort', ['unknown', [], null]));
        $this->assertSame([], $arUnknownResponses);

        // Popularity returns only positive non-deleted offers in score DESC order.
        $arResolved = null;
        foreach ((array) Event::dispatch('agentcommerce.lookup.resolveSort', ['popularity', [], null]) as $mResp) {
            if (is_array($mResp) && !empty($mResp['handled'])) {
                $arResolved = $mResp;
                break;
            }
        }

        $this->assertNotNull($arResolved);
        $this->assertSame([$iHigh => 25, $iLow => 4], $arResolved['scores']);
        $this->assertArrayNotHasKey($iUnscored, $arResolved['scores']);
        $this->assertArrayNotHasKey($iDeleted, $arResolved['scores']);

        // Second read hits cache; clearing cache reflects DB changes.
        DB::table('lovata_shopaholic_offers')->where('id', $iLow)->update(['popularity' => 50]);
        $obBridge = new OfferPopularityBridge();
        $this->assertSame([$iHigh => 25, $iLow => 4], $obBridge->loadPopularityScores());

        OfferPopularityBridge::clearCache();
        $this->assertSame([$iLow => 50, $iHigh => 25], $obBridge->loadPopularityScores());
    }

    public function testOfferPopularityBridgeCacheKeyIsolatesHostsWithSameConnectionAndDatabaseName(): void
    {
        $sHostA = OfferPopularityBridge::buildCacheKey('mysql', '10.0.0.1', '3306', 'nc_prod', 'https://nailscosmetics.lv');
        $sHostB = OfferPopularityBridge::buildCacheKey('mysql', '10.0.0.2', '3306', 'nc_prod', 'https://nailscosmetics.lv');
        $sShopLt = OfferPopularityBridge::buildCacheKey('mysql', '10.0.0.1', '3306', 'nc_prod', 'https://nailscosmetics.lt');

        $this->assertNotSame($sHostA, $sHostB);
        $this->assertNotSame($sHostA, $sShopLt);
        $this->assertSame(
            $sHostA,
            OfferPopularityBridge::buildCacheKey('mysql', '10.0.0.1', '3306', 'nc_prod', 'https://NAILSCOSMETICS.LV/')
        );
    }

    public function testOfferPopularityBridgeFailsOpenWithoutCachingEmptyOnDbError(): void
    {
        OfferPopularityBridge::clearCache();
        Schema::dropIfExists('lovata_shopaholic_offers');

        $obBridge = new OfferPopularityBridge();
        $this->assertSame([], $obBridge->loadPopularityScores());
        $this->assertFalse(Cache::has(OfferPopularityBridge::cacheKey()));
    }

    public function testAgentCommerceUrlHelperFailsClosedAndDelegatesFromShareCartUrlHelper(): void
    {
        $this->assertNull(AgentCommerceUrlHelper::resolveFromCallable('agentcommerce.llms_txt', [self::class, 'missingMethod']));
        $this->assertNull(AgentCommerceUrlHelper::resolveFromCallable('agentcommerce.llms_txt', [self::class, 'throwingStub']));
        $this->assertNull(AgentCommerceUrlHelper::resolveFromCallable('nonexistent.route.name', [self::class, 'validUrlStub']));

        if (Route::has('agentcommerce.llms_txt')) {
            $this->assertSame(
                'https://nailscosmetics.lv/llms.txt',
                AgentCommerceUrlHelper::resolveFromCallable('agentcommerce.llms_txt', [self::class, 'validUrlStub'])
            );
        }

        if (Route::has('agentcommerce.cart_share.show')) {
            $this->assertSame(
                'https://nailscosmetics.lv/llms.txt',
                ShareCartUrlHelper::resolveFromCallable([self::class, 'validUrlStub'])
            );
        }

        // Real AgentCommerce resolution returns valid canonical URLs when enabled.
        Config::set('app.url', 'https://nailscosmetics.lv');
        if (Route::has('agentcommerce.llms_txt')) {
            $sLlmsUrl = AgentCommerceUrlHelper::llmsTxtUrl();
            $this->assertTrue($sLlmsUrl === null || str_contains($sLlmsUrl, '/llms.txt'));
        }
        if (Route::has('agentcommerce.mcp.server_card')) {
            $sCardUrl = AgentCommerceUrlHelper::mcpServerCardUrl();
            $this->assertTrue($sCardUrl === null || str_contains($sCardUrl, '/mcp/server-card'));
        }
    }

    public static function throwingStub(): string
    {
        throw new \RuntimeException('simulated discovery error');
    }

    public static function validUrlStub(): string
    {
        return '  https://nailscosmetics.lv/llms.txt  ';
    }
}
