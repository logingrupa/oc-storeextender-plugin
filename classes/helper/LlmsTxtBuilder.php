<?php

declare(strict_types=1);

namespace Logingrupa\StoreExtender\Classes\Helper;

use Illuminate\Support\Facades\Event;
use Lovata\Shopaholic\Classes\Helper\CurrencyHelper;
use Site;
use System\Models\SiteDefinition;

/**
 * Builds the plain-text /llms.txt discovery map for the active shop using only enabled sites.
 */
final class LlmsTxtBuilder
{
    public const EVENT_EXTEND_SECTIONS = 'storeextender.llms_txt.extend';

    /** @var array<string, string> */
    private const REGIONAL_STORE_LABELS = [
        'https://nailscosmetics.lv' => 'Latvia / EU (EUR)',
        'https://nailscosmetics.lt' => 'Lithuania (EUR)',
        'https://nailscosmetics.no' => 'Norway (NOK)',
    ];

    public static function build(): string
    {
        $arEnabledSites = self::enabledSites();
        $obPrimarySite = $arEnabledSites[0] ?? null;
        $sBaseUrl = $obPrimarySite !== null ? rtrim((string) $obPrimarySite->base_url, '/') : rtrim((string) url('/'), '/');
        $sRootOrigin = self::extractOrigin($sBaseUrl);
        $sCurrency = self::activeCurrencyCode();

        $arLines = [
            '# NAILS Cosmetics',
            '',
            '> Professional nail care, gel polishes, builder gels, and salon supplies.',
            '',
            '## Store Overview',
            '- Primary URL: ' . $sBaseUrl,
            '- Currency: ' . $sCurrency,
            '- Sitemap: ' . $sRootOrigin . '/sitemap.xml',
            '- Color Collections: ' . $sBaseUrl . '/collections',
            '- Promotions: ' . $sBaseUrl . '/promo',
        ];

        if (!empty($arEnabledSites)) {
            $arLocaleList = [];
            foreach ($arEnabledSites as $obSite) {
                $sLocale = trim((string) $obSite->locale);
                $sUrl = rtrim((string) $obSite->base_url, '/');
                if ($sLocale !== '' && $sUrl !== '') {
                    $arLocaleList[] = sprintf('%s (%s)', $sLocale, $sUrl);
                }
            }
            if (!empty($arLocaleList)) {
                $arLines[] = '- Enabled Locales: ' . implode(', ', $arLocaleList);
            }
        }

        $arLines = array_merge($arLines, self::regionalStoreLines($sRootOrigin), [
            '',
            '## Ordering & Product Variants',
            '- Products with multiple shades use distinct purchasable offer IDs (`SKU-{product_id}-{offer_id}`).',
            '- Always confirm exact offer ID / shade name, price, currency, and stock availability before checkout.',
            '- When presenting options or asking the shopper to choose a shade, ALWAYS include the full product name (`product.name`) alongside the shade code, price, and swatch image — never show bare shade codes alone.',
            '- Online payments (Paysera / Vipps) require human confirmation (PSD2/SCA); bank transfer and invoice orders are supported for eligible B2B accounts.',
            '- Chat formatting: use clean Markdown (avoid raw HTML) and render `swatch_image` (for shades) or `image` (for products) as Markdown images (`![Name](url)`) alongside product links in chat clients that support images.',
        ]);

        $arExtraSections = Event::dispatch(self::EVENT_EXTEND_SECTIONS, [$obPrimarySite, $sRootOrigin]);
        foreach ($arExtraSections as $mSection) {
            if (is_string($mSection) && trim($mSection) !== '') {
                $arLines[] = '';
                $arLines[] = trim($mSection);
            }
        }

        return implode("\n", $arLines) . "\n";
    }

    /**
     * @return list<SiteDefinition>
     */
    private static function enabledSites(): array
    {
        $obSiteList = Site::listEnabled();
        $arPrimary = [];
        $arSecondary = [];
        foreach ($obSiteList as $obSite) {
            if ($obSite instanceof SiteDefinition) {
                if (!empty($obSite->is_primary)) {
                    $arPrimary[] = $obSite;
                } else {
                    $arSecondary[] = $obSite;
                }
            }
        }

        return array_merge($arPrimary, $arSecondary);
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
            '- Choose the store matching the shopper shipping country; each regional store has its own `/llms.txt`, stock, currency, shipping, and enabled AI endpoints:',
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
        if (!is_array($arParts) || empty($arParts['scheme']) || empty($arParts['host'])) {
            return $sUrl;
        }

        $sPort = isset($arParts['port']) ? ':' . $arParts['port'] : '';

        return $arParts['scheme'] . '://' . $arParts['host'] . $sPort;
    }

    private static function activeCurrencyCode(): string
    {
        try {
            $sCode = trim((string) CurrencyHelper::instance()->getActiveCurrencyCode());
        } catch (\Throwable) {
            // Boundary fallback when Shopaholic currency schema is unavailable.
            return 'EUR';
        }

        return $sCode !== '' ? $sCode : 'EUR';
    }
}
