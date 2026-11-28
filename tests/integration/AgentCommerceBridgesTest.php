<?php

declare(strict_types=1);

require_once __DIR__ . '/../StoreExtenderPluginTestCase.php';

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Logingrupa\StoreExtender\Classes\Color\ColorMapRepository;
use Logingrupa\StoreExtender\Classes\Event\AgentCommerce\ColorLookupBridge;
use Logingrupa\StoreExtender\Classes\Event\AgentCommerce\ShippingBridge;
use Logingrupa\StoreExtender\Classes\Pickup\PickupPointRepository;
use Lovata\Shopaholic\Classes\Store\OfferListStore;
use October\Rain\Database\Schema\Blueprint;

/**
 * Covers StoreExtender's zero-coupling AgentCommerce string-event bridges:
 * - ColorLookupBridge CIELAB CIE76 Delta-E ranking, tie-breaking, and color_family[] batching
 * - ShippingBridge disk-only PickupPointRepository::readStored() filtering
 */
class AgentCommerceBridgesTest extends StoreExtenderPluginTestCase
{
    protected $autoMigrate = false;

    public function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Storage::fake(PickupPointRepository::DISK);

        if (! Schema::hasTable('lovata_shopaholic_offers')) {
            Schema::create('lovata_shopaholic_offers', static function (Blueprint $obTable): void {
                $obTable->increments('id');
                $obTable->boolean('active')->default(true);
                $obTable->unsignedInteger('product_id')->default(1);
                $obTable->string('name')->default('');
                $obTable->string('external_id')->nullable();
                $obTable->integer('quantity')->default(5);
                $obTable->integer('sort_order')->default(0);
                $obTable->softDeletes();
                $obTable->timestamps();
            });
        }

        if (! Schema::hasTable('logingrupa_storeextender_offer_colors')) {
            Schema::create('logingrupa_storeextender_offer_colors', static function (Blueprint $obTable): void {
                $obTable->increments('id');
                $obTable->string('offer_uuid')->unique();
                $obTable->string('family')->default('');
                $obTable->text('families')->nullable();
                $obTable->string('shade_code')->nullable();
                $obTable->string('hex')->nullable();
                $obTable->float('hue')->default(0);
                $obTable->float('lightness')->default(0);
                $obTable->timestamps();
            });
        }
    }

    public function tearDown(): void
    {
        Cache::flush();
        OfferListStore::instance()->active->clear();
        \Lovata\Shopaholic\Classes\Helper\CurrencyHelper::forgetInstance();
        \Logingrupa\StoreExtender\Classes\Helper\RoundedCurrencyHelper::forgetInstance();
        \Lovata\Toolbox\Classes\Helper\PriceHelper::forgetInstance();

        parent::tearDown();
    }

    public function testColorLookupBridgeRanksHexMatchesByCie76DeltaEAndBatchesFamilies(): void
    {
        $iRedId = (int) DB::table('lovata_shopaholic_offers')->insertGetId([
            'active' => 1,
            'product_id' => 10,
            'name' => 'Pure Red',
            'external_id' => 'prod#uuid-red',
        ]);
        $iCoralId = (int) DB::table('lovata_shopaholic_offers')->insertGetId([
            'active' => 1,
            'product_id' => 10,
            'name' => 'Warm Coral',
            'external_id' => 'prod#uuid-coral',
        ]);
        $iBlueId = (int) DB::table('lovata_shopaholic_offers')->insertGetId([
            'active' => 1,
            'product_id' => 10,
            'name' => 'Deep Blue',
            'external_id' => 'prod#uuid-blue',
        ]);

        DB::table('logingrupa_storeextender_offer_colors')->insert([
            [
                'offer_uuid' => 'uuid-red',
                'family' => 'red',
                'families' => json_encode(['red', 'disco']),
                'shade_code' => '001',
                'hex' => '#D00000',
            ],
            [
                'offer_uuid' => 'uuid-coral',
                'family' => 'coral',
                'families' => json_encode(['coral']),
                'shade_code' => '002',
                'hex' => '#E85D4A',
            ],
            [
                'offer_uuid' => 'uuid-blue',
                'family' => 'blue',
                'families' => json_encode(['blue']),
                'shade_code' => '003',
                'hex' => '#0022CC',
            ],
        ]);
        OfferListStore::instance()->active->clear();
        Cache::forget(ColorMapRepository::CACHE_KEY_MAP);

        $obBridge = new ColorLookupBridge();

        // Hex query near #D00000 ranks Pure Red first, Warm Coral second, and excludes Deep Blue.
        $arHexResult = $obBridge->handleLookupFilters([
            'hex' => '#CC0000',
            'max_color_distance' => 45,
        ]);
        $this->assertNotNull($arHexResult);
        $this->assertTrue($arHexResult['handled']);
        $this->assertSame([$iRedId, $iCoralId], $arHexResult['offer_ids']);
        $this->assertLessThan(
            $arHexResult['meta'][$iCoralId]['color_distance'],
            $arHexResult['meta'][$iRedId]['color_distance']
        );

        // Batched color_family[] query returns both red and blue in one pass.
        $arFamilyResult = $obBridge->handleLookupFilters([
            'color_family' => ['red', 'blue'],
        ]);
        $this->assertNotNull($arFamilyResult);
        $this->assertSame([$iRedId, $iBlueId], $arFamilyResult['offer_ids']);

        // Shade code query matches exact shade_code.
        $arShadeResult = $obBridge->handleLookupFilters(['shade_code' => '002']);
        $this->assertNotNull($arShadeResult);
        $this->assertSame([$iCoralId], $arShadeResult['offer_ids']);
    }

    public function testShippingBridgeReadsStoredPickupPointsFromDiskOnly(): void
    {
        Storage::disk(PickupPointRepository::DISK)->put(
            PickupPointRepository::DIRECTORY . '/omniva.json',
            json_encode([
                'carrier' => 'omniva',
                'fetched_at' => 1, // Deliberately expired: readStored() must NEVER trigger HTTP refresh.
                'points' => [
                    ['id' => 'LV1', 'name' => 'Riga Alfa', 'country' => 'LV'],
                    ['id' => 'LT1', 'name' => 'Vilnius Akropolis', 'country' => 'LT'],
                ],
            ])
        );

        $obBridge = new ShippingBridge();
        $arExtended = $obBridge->attachStoredPickupPoints([
            ['id' => 1, 'code' => 'omniva_lv', 'name' => 'Omniva', 'price' => 3.0, 'pickup_points' => []],
        ], ['country' => 'LV']);

        $this->assertCount(1, $arExtended[0]['pickup_points']);
        $this->assertSame('LV1', $arExtended[0]['pickup_points'][0]['id']);
    }

    public function testNonCmsCurrencySwapIgnoresIncomingCookieAndSwapsToRoundedHelper(): void
    {
        if (! Schema::hasTable('lovata_shopaholic_currency')) {
            Schema::create('lovata_shopaholic_currency', static function (Blueprint $obTable): void {
                $obTable->increments('id');
                $obTable->boolean('active')->default(true);
                $obTable->boolean('is_default')->default(false);
                $obTable->string('name')->default('');
                $obTable->string('code')->default('');
                $obTable->string('symbol')->default('');
                $obTable->string('rate')->default('1');
                $obTable->integer('sort_order')->default(0);
                $obTable->softDeletes();
                $obTable->timestamps();
            });
        }
        DB::table('lovata_shopaholic_currency')->delete();
        DB::table('lovata_shopaholic_currency')->insert([
            ['active' => 1, 'is_default' => 1, 'name' => 'Euro', 'code' => 'EUR', 'symbol' => '€', 'rate' => '1', 'sort_order' => 1],
            ['active' => 1, 'is_default' => 0, 'name' => 'Norwegian Krone', 'code' => 'NOK', 'symbol' => 'kr', 'rate' => '0.085', 'sort_order' => 2],
        ]);

        request()->cookies->set('active_currency_code', 'NOK');
        \Illuminate\Support\Facades\Cookie::flushQueuedCookies();

        \Logingrupa\StoreExtender\Classes\Event\Currency\ExtendCurrencyConversion::ensureSwappedForNonCms();

        $obHelper = \Lovata\Shopaholic\Classes\Helper\CurrencyHelper::instance();
        $this->assertInstanceOf(\Logingrupa\StoreExtender\Classes\Helper\RoundedCurrencyHelper::class, $obHelper);
        $this->assertSame('EUR', $obHelper->getActiveCurrencyCode());
        $this->assertNull(request()->cookies->get('active_currency_code'));
        $this->assertSame([], \Illuminate\Support\Facades\Cookie::getQueuedCookies());
    }

    public function testHandoffBrandingBridgeSuppliesNaisTokensAndStorefrontPriceFormatting(): void
    {
        \Lovata\Toolbox\Models\Settings::set('decimals', '2');
        \Lovata\Toolbox\Classes\Helper\PriceHelper::forgetInstance();

        $obBridge = new \Logingrupa\StoreExtender\Classes\Event\AgentCommerce\HandoffBrandingBridge();
        $arConfig = $obBridge->buildBrandConfig(null);

        $this->assertSame('NAILS Cosmetics', $arConfig['brand_name']);
        $this->assertSame('/themes/logingrupa-naisstore/assets/images/logo.webp', $arConfig['logo_url']);
        $this->assertSame('/themes/logingrupa-naisstore/assets/images/favicon.svg', $arConfig['favicon_url']);
        $this->assertSame('#101410', $arConfig['ink']);
        $this->assertSame('#96ca4f', $arConfig['accent']);
        $this->assertSame('0px', $arConfig['radius']);
        $this->assertTrue($arConfig['cta_uppercase']);

        $fnFormat = $arConfig['format_price'];
        $this->assertSame('€11.50', $fnFormat(11.5, 'EUR'));
        $this->assertSame('kr225,-', $fnFormat(224.6, 'NOK'));
        $this->assertSame('kr1 225,-', $fnFormat(1225.0, 'NOK'));
    }

    public function testFeedRetailSerializerMatchesOfferItemWithRoundedNokCurrency(): void
    {
        if (! class_exists(\Logingrupa\AgentCommerce\Classes\Adapter\Shopaholic\ShopaholicOfferSerializer::class)) {
            $this->markTestSkipped('AgentCommerce plugin not installed.');
        }

        if (! Schema::hasTable('lovata_shopaholic_currency')) {
            Schema::create('lovata_shopaholic_currency', static function (Blueprint $obTable): void {
                $obTable->increments('id');
                $obTable->boolean('active')->default(true);
                $obTable->boolean('is_default')->default(false);
                $obTable->string('name')->default('');
                $obTable->string('code')->default('');
                $obTable->string('symbol')->default('');
                $obTable->string('rate')->default('1');
                $obTable->integer('sort_order')->default(0);
                $obTable->softDeletes();
                $obTable->timestamps();
            });
        }
        if (! Schema::hasTable('lovata_shopaholic_products')) {
            Schema::create('lovata_shopaholic_products', static function (Blueprint $obTable): void {
                $obTable->increments('id');
                $obTable->boolean('active')->default(true);
                $obTable->string('name')->default('');
                $obTable->string('slug')->default('');
                $obTable->string('code')->nullable();
                $obTable->string('external_id')->nullable();
                $obTable->softDeletes();
                $obTable->timestamps();
            });
        }
        if (! Schema::hasTable('lovata_shopaholic_prices')) {
            Schema::create('lovata_shopaholic_prices', static function (Blueprint $obTable): void {
                $obTable->increments('id');
                $obTable->unsignedInteger('item_id');
                $obTable->string('item_type');
                $obTable->unsignedInteger('price_type_id')->nullable();
                $obTable->decimal('price', 15, 2)->default(0);
                $obTable->decimal('old_price', 15, 2)->default(0);
                $obTable->timestamps();
            });
        }
        if (! Schema::hasTable('lovata_shopaholic_price_types')) {
            Schema::create('lovata_shopaholic_price_types', static function (Blueprint $obTable): void {
                $obTable->increments('id');
                $obTable->boolean('active')->default(true);
                $obTable->string('name')->default('');
                $obTable->string('code')->default('');
                $obTable->integer('sort_order')->default(0);
                $obTable->softDeletes();
                $obTable->timestamps();
            });
        }

        DB::table('lovata_shopaholic_currency')->delete();
        DB::table('lovata_shopaholic_currency')->insert([
            ['active' => 1, 'is_default' => 1, 'name' => 'Euro', 'code' => 'EUR', 'symbol' => '€', 'rate' => '1', 'sort_order' => 1],
            ['active' => 1, 'is_default' => 0, 'name' => 'Norwegian Krone', 'code' => 'NOK', 'symbol' => 'kr', 'rate' => '0.085', 'sort_order' => 2],
        ]);

        \Logingrupa\StoreExtender\Classes\Event\Currency\ExtendCurrencyConversion::ensureSwappedForNonCms();
        \Lovata\Shopaholic\Classes\Helper\CurrencyHelper::instance()->switchActive('NOK');

        $iProductId = (int) DB::table('lovata_shopaholic_products')->insertGetId([
            'active' => 1,
            'name' => 'NOK Gel',
            'slug' => 'nok-gel',
        ]);
        $iOfferRounded = (int) DB::table('lovata_shopaholic_offers')->insertGetId([
            'active' => 1,
            'product_id' => $iProductId,
            'name' => 'NOK Shade',
            'quantity' => 5,
        ]);
        $iOfferEqualRounded = (int) DB::table('lovata_shopaholic_offers')->insertGetId([
            'active' => 1,
            'product_id' => $iProductId,
            'name' => 'NOK Equal Rounded Old',
            'quantity' => 5,
        ]);

        // 19.10 / 0.085 = 224.71 -> rounds to 225 kr; 22.00 / 0.085 = 258.82 -> rounds to 259 kr.
        // 19.10 vs 19.12: 19.10/0.085=224.71->225, 19.12/0.085=224.94->225 (old_price rounds equal -> null).
        DB::table('lovata_shopaholic_prices')->insert([
            ['item_id' => $iOfferRounded, 'item_type' => \Lovata\Shopaholic\Models\Offer::class, 'price_type_id' => null, 'price' => 19.10, 'old_price' => 22.00],
            ['item_id' => $iOfferEqualRounded, 'item_type' => \Lovata\Shopaholic\Models\Offer::class, 'price_type_id' => null, 'price' => 19.10, 'old_price' => 19.12],
        ]);

        $obSerializer = new \Logingrupa\AgentCommerce\Classes\Adapter\Shopaholic\ShopaholicOfferSerializer();
        $obPrincipal = \Logingrupa\AgentCommerce\Classes\Security\AgentPrincipal::publicGuest(1, 'shopaholic', 'nok-feed');
        $obPricing = \Logingrupa\AgentCommerce\Classes\Dto\PricingContext::publicRetail('NOK');

        $obProduct = \Lovata\Shopaholic\Models\Product::query()->with(['preview_image'])->findOrFail($iProductId);
        foreach ([$iOfferRounded => [225.0, 259.0], $iOfferEqualRounded => [225.0, null]] as $iOfferId => [$fExpectedPrice, $mExpectedOld]) {
            $obOffer = \Lovata\Shopaholic\Models\Offer::query()->with(['preview_image', 'main_price'])->findOrFail($iOfferId);
            $arFeedRow = $obSerializer->serializeOfferForFeed($obOffer, $obProduct, $obPrincipal, $obPricing);
            $arItemRow = $obSerializer->serializeOffer($obOffer, $obProduct, $obPrincipal, $obPricing);
            $this->assertSame($arItemRow, $arFeedRow);
            $this->assertSame($fExpectedPrice, $arFeedRow['price']);
            $this->assertSame($mExpectedOld, $arFeedRow['old_price']);
        }
    }
}
