<?php

declare(strict_types=1);

namespace Logingrupa\StoreExtender\Classes\Event\AgentCommerce;

use Logingrupa\StoreExtender\Classes\Event\Currency\WholeNumberPriceFormatter;
use Logingrupa\StoreExtender\Classes\Helper\SitePageUrl;
use Logingrupa\StoreExtender\Classes\Helper\WholeNumberCurrencyConfig;
use Lovata\Shopaholic\Classes\Helper\CurrencyHelper;
use System\Models\SiteDefinition;
use Throwable;

/**
 * String-event bridge branding AgentCommerce Checkout Handoff pages in the
 * NAI_S 0px square editorial funnel design system (matching Cart & Checkout).
 */
class HandoffBrandingBridge
{
    public const BRAND_NAME = 'NAILS Cosmetics';
    public const LOGO_URL = '/themes/logingrupa-naisstore/assets/images/logo.webp';
    public const FAVICON_URL = '/themes/logingrupa-naisstore/assets/images/favicon.svg';

    /** @var array<string, string> */
    private const CURRENCY_SYMBOL_FALLBACK = [
        'EUR' => '€',
        'NOK' => 'kr',
        'SEK' => 'kr',
        'DKK' => 'kr',
    ];

    /**
     * @param  mixed  $obEvent  untyped: October passes PriorityDispatcher
     */
    public function subscribe($obEvent): void
    {
        $obEvent->listen('agentcommerce.handoff.extendView', function ($obSite = null): array {
            return $this->buildBrandConfig($obSite instanceof SiteDefinition ? $obSite : null);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function buildBrandConfig(?SiteDefinition $obSite): array
    {
        $sHomeUrl = $obSite !== null ? rtrim((string) $obSite->base_url, '/') : '/';
        $sSigninUrl = $this->resolveSigninUrl($obSite);

        return [
            'brand_name' => self::BRAND_NAME,
            'logo_url' => self::LOGO_URL,
            'logo_width' => 216,
            'logo_height' => 50,
            'logo_alt' => self::BRAND_NAME,
            'favicon_url' => self::FAVICON_URL,
            'home_url' => $sHomeUrl !== '' ? $sHomeUrl : '/',
            'signin_url' => $sSigninUrl,
            'ink' => '#101410',
            'muted' => '#5d6355',
            'border_control' => '#8a9186',
            'hairline' => '#e3e6df',
            'surface' => '#f6f8f3',
            'selected_bg' => '#f8fbf3',
            'accent' => '#96ca4f',
            'accent_ink' => '#101410',
            'accent_border' => '#333333',
            'danger' => '#b3213a',
            'danger_bg' => '#fdf3f5',
            'radius' => '0px',
            'cta_uppercase' => true,
            'format_price' => static fn (float $fAmount, string $sCurrency): string => self::formatStorefrontPrice($fAmount, $sCurrency),
        ];
    }

    public static function formatStorefrontPrice(float $fAmount, string $sCurrency): string
    {
        $sCode = strtoupper(trim($sCurrency));
        if ($sCode === '') {
            $sCode = 'EUR';
        }

        $sFormatted = WholeNumberPriceFormatter::formatForCurrency($fAmount, $sCode);
        $sSymbol = self::resolveCurrencySymbol($sCode);

        if (WholeNumberCurrencyConfig::isWholeNumberCurrency($sCode)) {
            return $sSymbol . $sFormatted;
        }

        return $sSymbol !== '' ? $sSymbol . $sFormatted : $sFormatted . ' ' . $sCode;
    }

    private static function resolveCurrencySymbol(string $sCurrencyCode): string
    {
        if (class_exists(CurrencyHelper::class)) {
            try {
                $sSymbol = CurrencyHelper::instance()->getCurrencySymbol($sCurrencyCode);
                if (is_string($sSymbol) && trim($sSymbol) !== '') {
                    return trim($sSymbol);
                }
            } catch (Throwable) {
                // Fall back to static map when CurrencyHelper is unavailable in isolated tests.
            }
        }

        return self::CURRENCY_SYMBOL_FALLBACK[$sCurrencyCode] ?? '';
    }

    private function resolveSigninUrl(?SiteDefinition $obSite): ?string
    {
        if ($obSite === null) {
            return null;
        }

        try {
            $sUrl = SitePageUrl::make($obSite, 'auth/login', []);

            return $sUrl !== '' ? $sUrl : null;
        } catch (Throwable) {
            return null;
        }
    }
}
