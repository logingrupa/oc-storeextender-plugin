<?php

declare(strict_types=1);

require_once __DIR__ . '/../StoreExtenderPluginTestCase.php';
require_once __DIR__ . '/../doubles/ShopItemDoubles.php';
require_once __DIR__ . '/../doubles/ShopLayoutDoubles.php';

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Logingrupa\StoreExtender\Classes\Event\AgentCommerce\CheckoutUrlBridge;
use Logingrupa\StoreExtender\Classes\Helper\ActivePriceHelper;
use Logingrupa\StoreExtender\Classes\Helper\ItemCacheResetter;
use Logingrupa\StoreExtender\Classes\Helper\LlmsTxtBuilder;
use Logingrupa\StoreExtender\Classes\Helper\OfferImageHelper;
use Logingrupa\StoreExtender\Components\OfferSheet;
use Lovata\Shopaholic\Classes\Helper\PriceTypeHelper;
use Lovata\Shopaholic\Classes\Item\OfferItem;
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

    public function testLlmsTxtRouteReturnsPlainTextWithCacheControlAndNoRedirect(): void
    {
        $obResponse = $this->get('/llms.txt');

        $obResponse->assertStatus(200);
        $this->assertStringStartsWith('text/plain', (string) $obResponse->headers->get('Content-Type'));
        $sCacheControl = (string) $obResponse->headers->get('Cache-Control');
        $this->assertStringContainsString('public', $sCacheControl);
        $this->assertStringContainsString('max-age=900', $sCacheControl);
        $sBody = (string) $obResponse->getContent();
        $this->assertStringContainsString('# NAILS Cosmetics', $sBody);
        $this->assertStringContainsString('## Regional Stores', $sBody);
        if ((string) $obResponse->headers->get('Vary') === 'X-Site-Locale') {
            $this->assertStringContainsString('ALWAYS display the full offer `name`', $sBody);
            $this->assertStringContainsString('/mcp/server-card', $sBody);
            $this->assertStringContainsString('shade_code', $sBody);
            $this->assertStringContainsString('color_family', $sBody);
        } else {
            $this->assertStringContainsString('ALWAYS include the full product name', $sBody);
        }
    }

    public function testCheckoutUrlBridgeSuppliesNailsLlmsOverrides(): void
    {
        $obBridge = new CheckoutUrlBridge();
        $arOverrides = $obBridge->buildLlmsOverrides(null, 'https://nailscosmetics.lv', 'https://nailscosmetics.lv/lv');

        $this->assertSame('NAILS Cosmetics', $arOverrides['title']);
        $this->assertStringContainsString('gel polishes', $arOverrides['summary']);
        $this->assertContains('- Color Collections: https://nailscosmetics.lv/lv/collections', $arOverrides['overview_lines']);
        $this->assertContains('- Promotions: https://nailscosmetics.lv/lv/promo', $arOverrides['overview_lines']);
        $this->assertStringContainsString('Paysera / Vipps', implode("\n", $arOverrides['ordering_lines']));
        $this->assertStringContainsString('how_to usage guide, video_urls', $arOverrides['endpoint_notes']['product']);
        $this->assertStringContainsString('## Regional Stores', $arOverrides['sections'][0]);
        $this->assertStringContainsString('(current store)', $arOverrides['sections'][0]);
    }

    public function testLlmsTxtBuilderEmitsDiscoveryMapAndAcceptsExtensionSections(): void
    {
        Event::listen(LlmsTxtBuilder::EVENT_EXTEND_SECTIONS, static fn (): string => "## Agent API\n- MCP: /mcp");

        $sBody = LlmsTxtBuilder::build();

        $this->assertStringContainsString('# NAILS Cosmetics', $sBody);
        $this->assertStringContainsString('Sitemap:', $sBody);
        $this->assertStringContainsString('## Regional Stores', $sBody);
        $this->assertStringContainsString('https://nailscosmetics.lv', $sBody);
        $this->assertStringContainsString('https://nailscosmetics.lt', $sBody);
        $this->assertStringContainsString('https://nailscosmetics.no', $sBody);
        $this->assertStringContainsString('SKU-{product_id}-{offer_id}', $sBody);
        $this->assertStringContainsString('Chat formatting: use clean Markdown', $sBody);
        $this->assertStringContainsString('swatch_image', $sBody);
        $this->assertStringContainsString('## Agent API', $sBody);
        $this->assertStringContainsString('- MCP: /mcp', $sBody);
    }

    public function testLlmsTxtRegionalStoresTagsActiveProdOriginOnly(): void
    {
        $obMethod = new ReflectionMethod(LlmsTxtBuilder::class, 'regionalStoreLines');
        $obMethod->setAccessible(true);

        $sLvLines = implode("\n", $obMethod->invoke(null, 'https://nailscosmetics.lv'));
        $this->assertStringContainsString('Latvia / EU (EUR): https://nailscosmetics.lv (https://nailscosmetics.lv/llms.txt) (current store)', $sLvLines);
        $this->assertStringContainsString('Lithuania (EUR): https://nailscosmetics.lt (https://nailscosmetics.lt/llms.txt)', $sLvLines);
        $this->assertStringNotContainsString('nailscosmetics.lt/llms.txt) (current store)', $sLvLines);
        $this->assertStringContainsString('Norway (NOK): https://nailscosmetics.no (https://nailscosmetics.no/llms.txt)', $sLvLines);

        // Non-production hosts (e.g. nc.test) must never false-tag any regional store as current.
        $sDevLines = implode("\n", $obMethod->invoke(null, 'https://nc.test'));
        $this->assertStringNotContainsString('(current store)', $sDevLines);
    }

    public function testCheckoutUrlBridgeEmitsStatelessMcpNoteAndGatesV13Capabilities(): void
    {
        if (! class_exists(\Logingrupa\AgentCommerce\Models\Settings::class)) {
            $this->markTestSkipped('AgentCommerce plugin not installed.');
        }

        \Logingrupa\AgentCommerce\Models\Settings::set([
            'feed_enabled' => true,
            'catalog_api_enabled' => true,
            'handoff_enabled' => true,
            'mcp_enabled' => true,
        ]);

        $obBridge = new CheckoutUrlBridge();

        $sV131Section = (string) $obBridge->buildLlmsAgentSection(null, 'https://nailscosmetics.lv', true, true);
        $this->assertStringContainsString('how_to usage guide, video_urls', $sV131Section);
        $this->assertStringContainsString('?variants_limit=0..50', $sV131Section);
        $this->assertStringContainsString('Categories API (active category_slug list): https://nailscosmetics.lv/agent/v1/categories', $sV131Section);
        $this->assertStringContainsString('?locale={code} (takes precedence) or header X-Site-Locale: {code}', $sV131Section);
        $this->assertStringNotContainsString('warning', $sV131Section);
        $this->assertStringNotContainsString('ingredients', $sV131Section);
        $this->assertStringContainsString('category_slug', $sV131Section);
        $this->assertStringContainsString('POST https://nailscosmetics.lv/mcp (stateless; tools/call requires no Mcp-Session-Id header)', $sV131Section);

        // Mixed-version v1.3.0 gate: omits v1.3.1 categories pointer & variants_limit copy.
        $sV130Section = (string) $obBridge->buildLlmsAgentSection(null, 'https://nailscosmetics.lv', true, false);
        $this->assertStringContainsString('how_to usage guide, video_urls', $sV130Section);
        $this->assertStringNotContainsString('/agent/v1/categories', $sV130Section);
        $this->assertStringNotContainsString('variants_limit', $sV130Section);

        // Mixed-version v1.2.0 rollback gate: omits both v1.3.0 and v1.3.1 hints.
        $sV12Section = (string) $obBridge->buildLlmsAgentSection(null, 'https://nailscosmetics.lv', false, false);
        $this->assertStringNotContainsString('how_to usage guide', $sV12Section);
        $this->assertStringNotContainsString('category_slug', $sV12Section);
        $this->assertStringNotContainsString('/agent/v1/categories', $sV12Section);
        $this->assertStringContainsString('POST https://nailscosmetics.lv/mcp (stateless; tools/call requires no Mcp-Session-Id header)', $sV12Section);

        // When MCP is disabled, /mcp must not be advertised.
        \Logingrupa\AgentCommerce\Models\Settings::set(['mcp_enabled' => false]);
        $sNoMcpSection = (string) $obBridge->buildLlmsAgentSection(null, 'https://nailscosmetics.lv', true, true);
        $this->assertStringNotContainsString('POST https://nailscosmetics.lv/mcp', $sNoMcpSection);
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
