<?php

declare(strict_types=1);

namespace Logingrupa\StoreExtender\Classes\Event\AgentCommerce;

use Logingrupa\StoreExtender\Classes\Helper\SiblingShopSitemap;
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
    /** @var array<string, string> */
    private const REGIONAL_STORE_LABELS = [
        'https://nailscosmetics.lv' => 'Latvia / EU (EUR)',
        'https://nailscosmetics.lt' => 'Lithuania (EUR)',
        'https://nailscosmetics.no' => 'Norway (NOK)',
    ];

    /**
     * @param  mixed  $obEvent  untyped: October passes PriorityDispatcher
     */
    public function subscribe($obEvent): void
    {
        $obEvent->listen('agentcommerce.handoff.resolveCheckoutUrl', function ($obSite, $iSiteId = null): ?string {
            return $this->resolvePageUrl($obSite, $iSiteId, 'checkout');
        });

        $obEvent->listen('agentcommerce.handoff.resolveCartUrl', function ($obSite, $iSiteId = null): ?string {
            return $this->resolvePageUrl($obSite, $iSiteId, 'cart');
        });

        $obEvent->listen('agentcommerce.llms_txt.extend', function ($obSite = null, $obConfig = null, $sRootOrigin = '', $sBaseUrl = ''): array {
            return $this->buildLlmsOverrides(
                $obSite instanceof SiteDefinition ? $obSite : null,
                is_string($sRootOrigin) ? $sRootOrigin : '',
                is_string($sBaseUrl) ? $sBaseUrl : ''
            );
        });
    }

    private function resolvePageUrl(mixed $obSite, mixed $iSiteId, string $sPage): ?string
    {
        $obTarget = $obSite instanceof SiteDefinition
            ? $obSite
            : (is_numeric($iSiteId) ? Site::getSiteFromId((int) $iSiteId) : null);

        if (! $obTarget instanceof SiteDefinition) {
            return null;
        }

        try {
            return SitePageUrl::make($obTarget, $sPage, []);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * NAILS Cosmetics overrides merged by AgentCommerce v1.6.0+ LlmsTxtBuilder.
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

        $sRegionalSection = trim(implode("\n", self::regionalStoreLines($sOrigin)));

        return [
            'title' => 'NAILS Cosmetics',
            'summary' => 'Professional nail care, gel polishes, builder gels, and salon supplies.',
            'overview_lines' => [],
            'ordering_lines' => [
                '- Automatic cart-level campaigns and free-gift promotions apply automatically when the shopper opens the pre-filled cart preview on the store.',
            ],
            'endpoint_notes' => [
                'search' => 'product-name keywords; use Offer Lookup for colors, shades, collections, or sales',
                'product' => 'product-level description, how_to usage guide, video_urls; bounded variants via ?variants_limit=0..50, use 0 for guide/videos only',
            ],
            'sections' => $sRegionalSection !== '' ? [$sRegionalSection] : [],
        ];
    }

    /**
     * @return list<string>
     */
    public static function regionalStoreLines(string $sActiveOrigin): array
    {
        $sActiveHost = strtolower((string) parse_url($sActiveOrigin, PHP_URL_HOST));
        $arLines = [
            '',
            '## Regional Stores',
            '- Choose the store matching the shopper shipping country; each regional store has its own `/llms.txt`, stock, currency, shipping, payment methods, and enabled AI endpoints:',
        ];

        foreach (SiblingShopSitemap::CROSS_DOMAIN_LIST as $sOrigin) {
            $sNormalizedOrigin = rtrim($sOrigin, '/');
            $sHost = strtolower((string) parse_url($sNormalizedOrigin, PHP_URL_HOST));
            $sLabel = self::REGIONAL_STORE_LABELS[$sNormalizedOrigin] ?? $sHost;
            $sCurrent = $sActiveHost !== '' && $sHost === $sActiveHost ? ' (current store)' : '';
            $arLines[] = sprintf('- %s: %s (%s/llms.txt)%s', $sLabel, $sNormalizedOrigin, $sNormalizedOrigin, $sCurrent);
        }

        return $arLines;
    }

    private static function extractOrigin(string $sUrl): string
    {
        $arParts = parse_url($sUrl);
        if (! is_array($arParts) || empty($arParts['scheme']) || empty($arParts['host'])) {
            return rtrim($sUrl, '/');
        }

        $sPort = isset($arParts['port']) ? ':'.$arParts['port'] : '';

        return $arParts['scheme'].'://'.$arParts['host'].$sPort;
    }
}
