<?php

declare(strict_types=1);

require_once __DIR__ . '/../StoreExtenderPluginTestCase.php';
require_once __DIR__ . '/../doubles/ShopItemDoubles.php';
require_once __DIR__ . '/../doubles/ShopLayoutDoubles.php';

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Logingrupa\StoreExtender\Classes\Color\CollectionSummaryReader;
use Logingrupa\StoreExtender\Classes\Event\AgentCommerce\CheckoutUrlBridge;
use Logingrupa\StoreExtender\Classes\Event\AgentCommerce\CollectionCatalogBridge;
use Logingrupa\StoreExtender\Classes\Helper\ActivePriceHelper;
use Logingrupa\StoreExtender\Classes\Helper\ItemCacheResetter;
use Logingrupa\StoreExtender\Classes\Helper\OfferImageHelper;
use Logingrupa\StoreExtender\Classes\Helper\PromoFallbackResolver;
use Logingrupa\StoreExtender\Components\OfferSheet;
use Logingrupa\StoreExtender\Models\ColorFamilyMeta;
use Lovata\Shopaholic\Classes\Helper\PriceTypeHelper;
use Lovata\Shopaholic\Classes\Item\OfferItem;
use Lovata\Shopaholic\Models\PromoBlock;
use Lovata\Toolbox\Classes\Item\ItemStorage;

/**
 * Covers Phase 1 discovery helpers: /llms.txt builder, OfferSheet selected-offer primary color
 * resolution, non-resizing swatchIfWarm, and ActivePriceHelper guest retail reset with 2-arg ItemStorage clear.
 */
class AgentDiscoveryPhase1Test extends StoreExtenderPluginTestCase
{
    use ShopItemDoubles;
    use ShopLayoutStubTables;

    protected $autoMigrate = false;

    public function setUp(): void
    {
        parent::setUp();

        $this->createShopLayoutStubTables();
        PriceTypeHelper::forgetInstance();
        ActivePriceHelper::forgetInstance();
    }

    public function tearDown(): void
    {
        ActivePriceHelper::forgetInstance();
        PriceTypeHelper::forgetInstance();
        Cache::flush();

        parent::tearDown();
    }

    public function testStoreExtenderDoesNotRegisterLegacyLlmsTxtRoute(): void
    {
        $sRoutesPhp = (string) file_get_contents(__DIR__ . '/../../routes.php');
        $this->assertStringNotContainsString('/llms.txt', $sRoutesPhp);
        $this->assertFalse(class_exists('Logingrupa\\StoreExtender\\Classes\\Helper\\LlmsTxtBuilder'));
    }

    public function testCheckoutUrlBridgeSuppliesCleanNailsLlmsOverrides(): void
    {
        $obBridge = new CheckoutUrlBridge();
        $arOverrides = $obBridge->buildLlmsOverrides(null, 'https://nailscosmetics.lv', 'https://nailscosmetics.lv/lv');

        $this->assertSame('NAILS Cosmetics', $arOverrides['title']);
        $this->assertStringContainsString('gel polishes', $arOverrides['summary']);
        $this->assertSame([], $arOverrides['overview_lines']);
        $this->assertStringNotContainsString('Paysera / Vipps', implode("\n", $arOverrides['ordering_lines']));
        $this->assertStringNotContainsString('SKU-{product_id}-{offer_id}', implode("\n", $arOverrides['ordering_lines']));
        $this->assertStringContainsString('Automatic cart-level campaigns', implode("\n", $arOverrides['ordering_lines']));
        $this->assertStringContainsString('how_to usage guide, video_urls', $arOverrides['endpoint_notes']['product']);
        $this->assertStringContainsString('## Regional Stores', $arOverrides['sections'][0]);
        $this->assertStringContainsString('(current store)', $arOverrides['sections'][0]);
    }

    public function testRegionalStoresTagsActiveProdOriginOnly(): void
    {
        $sLvLines = implode("\n", CheckoutUrlBridge::regionalStoreLines('https://nailscosmetics.lv'));
        $this->assertStringContainsString('Latvia / EU (EUR): https://nailscosmetics.lv (https://nailscosmetics.lv/llms.txt) (current store)', $sLvLines);
        $this->assertStringContainsString('Lithuania (EUR): https://nailscosmetics.lt (https://nailscosmetics.lt/llms.txt)', $sLvLines);
        $this->assertStringNotContainsString('nailscosmetics.lt/llms.txt) (current store)', $sLvLines);
        $this->assertStringContainsString('Norway (NOK): https://nailscosmetics.no (https://nailscosmetics.no/llms.txt)', $sLvLines);

        // Non-production hosts (e.g. nc.test) must never false-tag any regional store as current.
        $sDevLines = implode("\n", CheckoutUrlBridge::regionalStoreLines('https://nc.test'));
        $this->assertStringNotContainsString('(current store)', $sDevLines);
    }

    public function testCollectionSummaryAssemblerOrdersCollectionsFirstAndDropsZeroEligible(): void
    {
        $arFamilyMap = [
            'red' => ['name' => 'Red', 'kind' => ColorFamilyMeta::KIND_COLOR, 'hex' => '#D00000'],
            'disco' => ['name' => 'Disco', 'kind' => ColorFamilyMeta::KIND_COLLECTION, 'hex' => '#C0C0C0'],
            'empty' => ['name' => 'Empty', 'kind' => ColorFamilyMeta::KIND_COLLECTION, 'hex' => null],
        ];
        $arRawBySlug = [
            'red' => [10, 11, 12],
            'disco' => [20, 21],
            'empty' => [30],
        ];
        // Offer 12 (inactive/out-of-stock/soft-deleted) and offer 30 are excluded from eligible set.
        $arEligibleSet = [10 => true, 11 => true, 20 => true];

        $arSummaries = CollectionSummaryReader::assembleSummaries($arFamilyMap, $arRawBySlug, $arEligibleSet);

        $this->assertCount(2, $arSummaries);
        $this->assertSame('disco', $arSummaries[0]['slug']);
        $this->assertSame('collection', $arSummaries[0]['group']);
        $this->assertSame(1, $arSummaries[0]['offer_count']);
        $this->assertSame('red', $arSummaries[1]['slug']);
        $this->assertSame('color', $arSummaries[1]['group']);
        $this->assertSame(2, $arSummaries[1]['offer_count']);
    }

    public function testCollectionCatalogBridgeAndPromoFallbackResolver(): void
    {
        $obDispatcher = new \October\Rain\Events\Dispatcher();
        (new CollectionCatalogBridge())->subscribe($obDispatcher);

        $arAllowed = $obDispatcher->dispatch('agentcommerce.lookup.allowedKeys');
        $arFlatKeys = [];
        foreach ($arAllowed as $arChunk) {
            if (is_array($arChunk)) {
                $arFlatKeys = array_merge($arFlatKeys, array_keys($arChunk));
            }
        }
        $this->assertContains('collection_slug', $arFlatKeys);

        // Unknown collection_slug returns handled:true with empty offer_ids (never null / unfiltered catalog).
        $arExtendResponses = $obDispatcher->dispatch('agentcommerce.lookup.extendFilters', [['collection_slug' => 'definitely-nonexistent-slug']]);
        $arMatched = null;
        foreach ($arExtendResponses as $mResp) {
            if (is_array($mResp) && ! empty($mResp['handled'])) {
                $arMatched = $mResp;
                break;
            }
        }
        $this->assertSame(['handled' => true, 'offer_ids' => []], $arMatched);

        // PromoFallbackResolver handles sale and new codes cleanly.
        $obResolver = new PromoFallbackResolver();
        $obSalePromo = new PromoBlock();
        $obSalePromo->code = 'sale';
        $this->assertSame(['handled' => true, 'on_sale_only' => true], $obResolver->resolve($obSalePromo));

        $obOtherPromo = new PromoBlock();
        $obOtherPromo->code = 'outlet';
        $this->assertNull($obResolver->resolve($obOtherPromo));
    }

    public function testOfferSheetResolvesPrimaryColorFamilyOverCollectionGroup(): void
    {
        $obSheet = new OfferSheet();
        $obMethod = new ReflectionMethod(OfferSheet::class, 'resolveSelectedOfferFamily');
        $obMethod->setAccessible(true);

        $arGroupedList = [
            ['iOfferId' => 101, 'sFamily' => 'disco', 'bPrimary' => false],
            ['iOfferId' => 101, 'sFamily' => 'red', 'bPrimary' => true],
            ['iOfferId' => 102, 'sFamily' => 'pink', 'bPrimary' => true],
        ];

        $this->assertSame('red', $obMethod->invoke($obSheet, $arGroupedList, 101, true));
        $this->assertNull($obMethod->invoke($obSheet, $arGroupedList, 101, false));
        $this->assertNull($obMethod->invoke($obSheet, $arGroupedList, 999, true));
    }

    public function testSwatchIfWarmReturnsEmptyStringForNullImage(): void
    {
        $this->assertSame('', OfferImageHelper::swatchIfWarm(null));
    }

    public function testActivePriceHelperResetsGuestToRetailAndClearsCachedOfferItemsOnTierChange(): void
    {
        $iIzplId = (int) DB::table('lovata_shopaholic_price_types')->insertGetId([
            'active' => 1,
            'name' => 'izpl',
            'code' => 'izpl',
        ]);
        PriceTypeHelper::forgetInstance();
        PriceTypeHelper::instance()->switchActive('izpl');
        $this->assertSame($iIzplId, PriceTypeHelper::instance()->getActivePriceTypeID());

        // Seed the offer while izpl tier is active in the same process.
        $obOffer = $this->makeOffer(['id' => 777, 'product_id' => 55, 'name' => 'Shade 777', 'quantity' => 5], 12.9, 'EUR');
        ItemStorage::set(OfferItem::class, 777, $obOffer);

        // Running setActivePriceType() as a guest must reset active tier to null and evict OfferItem 777.
        ActivePriceHelper::instance()->setActivePriceType();

        $this->assertNull(PriceTypeHelper::instance()->getActivePriceTypeID());
        $this->assertNull(ItemStorage::get(OfferItem::class, 777));

        // Explicit 2-arg clearOffers handles empty/invalid entries cleanly without throwing.
        ItemCacheResetter::clearOffers([0, -1, 'bad', 777]);
    }
}
