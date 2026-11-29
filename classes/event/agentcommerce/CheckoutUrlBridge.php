<?php

declare(strict_types=1);

namespace Logingrupa\StoreExtender\Classes\Event\AgentCommerce;

use Logingrupa\StoreExtender\Classes\Helper\LlmsTxtBuilder;
use Logingrupa\StoreExtender\Classes\Helper\SitePageUrl;
use October\Rain\Support\Facades\Site;
use System\Models\SiteDefinition;
use Throwable;

/**
 * String-event bridge resolving localized checkout URLs via SitePageUrl::make()
 * and contributing NAILS Cosmetics storefront content to AgentCommerce's /llms.txt.
 */
class CheckoutUrlBridge
{
    /**
     * @param  mixed  $obEvent  untyped: October passes PriorityDispatcher
     */
    public function subscribe($obEvent): void
    {
        $obEvent->listen('agentcommerce.handoff.resolveCheckoutUrl', function ($obSite, $iSiteId = null): ?string {
            $obTarget = $obSite instanceof SiteDefinition
                ? $obSite
                : (is_numeric($iSiteId) ? Site::getSiteFromId((int) $iSiteId) : null);

            if (!$obTarget instanceof SiteDefinition) {
                return null;
            }

            try {
                return SitePageUrl::make($obTarget, 'checkout', []);
            } catch (Throwable) {
                return null;
            }
        });

        $obEvent->listen('agentcommerce.llms_txt.extend', function ($obSite = null, $obConfig = null, $sRootOrigin = '', $sBaseUrl = ''): array {
            return $this->buildLlmsOverrides(
                $obSite instanceof SiteDefinition ? $obSite : null,
                is_string($sRootOrigin) ? $sRootOrigin : '',
                is_string($sBaseUrl) ? $sBaseUrl : ''
            );
        });

        // Legacy fallback when AgentCommerce <= v1.3.2 is active and StoreExtender owns /llms.txt.
        $obEvent->listen(LlmsTxtBuilder::EVENT_EXTEND_SECTIONS, function ($obPrimarySite, $sRootOrigin = ''): ?string {
            return $this->buildLlmsAgentSection(
                $obPrimarySite instanceof SiteDefinition ? $obPrimarySite : null,
                is_string($sRootOrigin) ? $sRootOrigin : ''
            );
        });
    }

    /**
     * NAILS Cosmetics overrides merged by AgentCommerce v1.4.0+ LlmsTxtBuilder.
     *
     * @return array{
     *     title: string,
     *     summary: string,
     *     overview_lines: list<string>,
     *     ordering_lines: list<string>,
     *     endpoint_notes: array<string, string>,
     *     sections: list<string>
     * }
     */
    public function buildLlmsOverrides(
        ?SiteDefinition $obSite,
        string $sRootOrigin = '',
        string $sBaseUrl = ''
    ): array {
        $sOrigin = rtrim($sRootOrigin, '/');
        if ($sOrigin === '' && $obSite !== null) {
            $sOrigin = self::extractOrigin((string) $obSite->base_url);
        }

        $sStoreBaseUrl = rtrim($sBaseUrl, '/');
        if ($sStoreBaseUrl === '') {
            $sStoreBaseUrl = $obSite !== null ? rtrim((string) $obSite->base_url, '/') : $sOrigin;
        }

        $arOverviewLines = [];
        if ($sStoreBaseUrl !== '') {
            $arOverviewLines[] = '- Color Collections: ' . $sStoreBaseUrl . '/collections';
            $arOverviewLines[] = '- Promotions: ' . $sStoreBaseUrl . '/promo';
        }

        $sRegionalSection = trim(implode("\n", LlmsTxtBuilder::regionalStoreLines($sOrigin)));

        return [
            'title' => 'NAILS Cosmetics',
            'summary' => 'Professional nail care, gel polishes, builder gels, and salon supplies.',
            'overview_lines' => $arOverviewLines,
            'ordering_lines' => [
                '- Products with multiple shades use distinct purchasable offer IDs (`SKU-{product_id}-{offer_id}`).',
                '- Online payments (Paysera / Vipps) require human confirmation (PSD2/SCA); bank transfer and invoice orders are supported for eligible B2B accounts.',
            ],
            'endpoint_notes' => [
                'search' => 'product-name keywords; use Offer Lookup for colors/shades',
                'product' => 'product-level description, how_to usage guide, video_urls; bounded variants via ?variants_limit=0..50, use 0 for guide/videos only',
            ],
            'sections' => $sRegionalSection !== '' ? [$sRegionalSection] : [],
        ];
    }

    public function buildLlmsAgentSection(
        ?SiteDefinition $obSite,
        string $sRootOrigin = '',
        ?bool $bSupportsV13Capabilities = null,
        ?bool $bSupportsV131Capabilities = null
    ): ?string {
        $sSettingsClass = 'Logingrupa\\AgentCommerce\\Models\\Settings';
        if (
            !\System\Classes\PluginManager::instance()->exists('Logingrupa.AgentCommerce')
            || !class_exists($sSettingsClass)
            || !method_exists($sSettingsClass, 'lookupForSite')
        ) {
            return null;
        }

        $iSiteId = $obSite !== null ? (int) $obSite->id : null;
        $obConfig = $sSettingsClass::lookupForSite($iSiteId);
        $sOrigin = rtrim($sRootOrigin, '/');
        if ($sOrigin === '' && $obSite !== null) {
            $sOrigin = self::extractOrigin((string) $obSite->base_url);
        }

        $bV13 = $bSupportsV13Capabilities
            ?? defined('Logingrupa\\AgentCommerce\\Classes\\Event\\AgentCommerceEvents::PRODUCT_VIEW_DETAIL');
        $bV131 = $bSupportsV131Capabilities
            ?? ($bV13 && method_exists('Logingrupa\\AgentCommerce\\Classes\\Service\\CatalogService', 'listCategories'));

        $arLines = [];
        if (!empty($obConfig->bFeedEnabled)) {
            $arLines[] = '- Public retail catalog feed: ' . $sOrigin . '/agent-catalog.json';
        }
        if (!empty($obConfig->bCatalogApiEnabled)) {
            $arLines[] = '- Catalog Search API (product-name keywords; use Offer Lookup for colors/shades): ' . $sOrigin . '/agent/v1/catalog/search?q={query}';
            if ($bV131) {
                $arLines[] = '- Categories API (active category_slug list): ' . $sOrigin . '/agent/v1/categories';
            }
            $arLines[] = $bV131
                ? '- Product Detail API (product-level description, how_to usage guide, video_urls; bounded variants via ?variants_limit=0..50, use 0 for guide/videos only): ' . $sOrigin . '/agent/v1/products/{slug}'
                : ($bV13
                    ? '- Product Detail API (product-level description, how_to usage guide, video_urls): ' . $sOrigin . '/agent/v1/products/{slug}'
                    : '- Product Detail API: ' . $sOrigin . '/agent/v1/products/{slug}');
            $arLines[] = '- Offer Lookup API (JSON fields: ' . self::resolveLookupFieldList($bV13) . '): POST ' . $sOrigin . '/agent/v1/offers/lookup';
            $arLines[] = '- Shipping Options API: ' . $sOrigin . '/agent/v1/shipping/options';
        }
        if (!empty($obConfig->bHandoffEnabled)) {
            $arLines[] = '- Checkout Handoff API: POST ' . $sOrigin . '/agent/v1/carts';
        }
        if (!empty($obConfig->bMcpEnabled)) {
            $arLines[] = '- Streamable HTTP MCP 2025-11-25 endpoint: POST ' . $sOrigin . '/mcp (stateless; tools/call requires no Mcp-Session-Id header)';
        }

        if ($arLines === []) {
            return null;
        }

        $arLines[] = '- Locale selection: pass ?locale={code} (takes precedence) or header X-Site-Locale: {code} on /agent/v1/*, /agent-catalog.json, or /mcp.';

        return "## AI-Agent Commerce Endpoints\n" . implode("\n", $arLines);
    }

    private static function resolveLookupFieldList(bool $bIncludeCategorySlug): string
    {
        $sCatalogClass = 'Logingrupa\\AgentCommerce\\Classes\\Service\\CatalogService';
        if ($bIncludeCategorySlug && method_exists($sCatalogClass, 'publicLookupFilterFields')) {
            /** @var list<string> $arFields */
            $arFields = $sCatalogClass::publicLookupFilterFields();
            if ($arFields !== []) {
                return implode(', ', $arFields);
            }
        }

        return $bIncludeCategorySlug
            ? 'shade_code, color_family, hex, max_color_distance, category_slug, product_slug, in_stock_only, ids, skus, external_ids, gtins'
            : 'color_family, hex, shade_code, product_slug, in_stock_only, ids, skus, external_ids, gtins';
    }

    private static function extractOrigin(string $sUrl): string
    {
        $arParts = parse_url($sUrl);
        if (!is_array($arParts) || empty($arParts['scheme']) || empty($arParts['host'])) {
            return rtrim($sUrl, '/');
        }

        $sPort = isset($arParts['port']) ? ':' . $arParts['port'] : '';

        return $arParts['scheme'] . '://' . $arParts['host'] . $sPort;
    }
}
