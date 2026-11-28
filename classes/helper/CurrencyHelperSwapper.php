<?php namespace Logingrupa\StoreExtender\Classes\Helper;

use Cookie;
use Cms\Classes\Theme;
use Lovata\Shopaholic\Classes\Helper\CurrencyHelper;
use Lovata\Toolbox\Classes\Helper\PriceHelper;

/**
 * Class CurrencyHelperSwapper
 *
 * Handles the singleton swap of CurrencyHelper with RoundedCurrencyHelper
 * and adjusts PriceHelper decimal settings for whole-number currencies.
 *
 * If the theme setting `default_currency_code` is configured and the visitor
 * has no active_currency_code cookie, the theme default is applied automatically.
 *
 * Reflection is used intentionally in two places:
 * - CurrencyHelper::$instance: October's Singleton trait binds static::$instance
 *   to the declaring class. RoundedCurrencyHelper::instance() sets its own $instance
 *   but NOT CurrencyHelper::$instance. Reflection is the only way to inject.
 * - PriceHelper::$iDecimal: PriceHelper::init() reads from DB settings. Using
 *   Settings::set('decimals', 0) would persist to DB and affect all currencies
 *   for all users. Reflection avoids this side-effect.
 *
 * @package Logingrupa\StoreExtender\Classes\Helper
 */
class CurrencyHelperSwapper
{
    /**
     * Swap CurrencyHelper singleton with RoundedCurrencyHelper
     * and adjust PriceHelper decimals for whole-number currencies.
     *
     * @return RoundedCurrencyHelper
     */
    public static function swap(bool $bQueueCookie = true, bool $bIgnoreIncomingCookie = false)
    {
        self::applyThemeDefaultCurrency($bQueueCookie, $bIgnoreIncomingCookie);

        CurrencyHelper::forgetInstance();
        RoundedCurrencyHelper::forgetInstance();
        PriceHelper::forgetInstance();

        $obRoundedHelper = RoundedCurrencyHelper::instance();

        $obReflection = new \ReflectionClass(CurrencyHelper::class);
        $obProperty = $obReflection->getProperty('instance');
        $obProperty->setValue(null, $obRoundedHelper);

        $sActiveCurrencyCode = $obRoundedHelper->getActiveCurrencyCode();

        if (WholeNumberCurrencyConfig::isWholeNumberCurrency($sActiveCurrencyCode)) {
            $obPriceHelper = PriceHelper::instance();
            $obReflection = new \ReflectionClass(PriceHelper::class);
            $obDecimalProperty = $obReflection->getProperty('iDecimal');
            $obDecimalProperty->setValue($obPriceHelper, 0);
        }

        return $obRoundedHelper;
    }

    /**
     * Applies the theme's default_currency_code setting so CurrencyHelper picks it up on init().
     * When $bIgnoreIncomingCookie is true (stateless API/MCP/CLI), incoming browser currency cookies
     * are ignored so public responses and multi-site feeds stay deterministic per site.
     */
    protected static function applyThemeDefaultCurrency(bool $bQueueCookie = true, bool $bIgnoreIncomingCookie = false)
    {
        if (!$bIgnoreIncomingCookie) {
            $sExistingCookie = Cookie::get('active_currency_code');
            if (!empty($sExistingCookie)) {
                return;
            }
        }

        $obTheme = Theme::getActiveTheme();
        $sDefaultCurrencyCode = !empty($obTheme)
            ? trim((string) ($obTheme->getCustomData()->default_currency_code ?? ''))
            : '';

        if ($sDefaultCurrencyCode === '') {
            if ($bIgnoreIncomingCookie) {
                request()->cookies->remove('active_currency_code');
            }

            return;
        }

        $sDefaultCurrencyCode = strtoupper($sDefaultCurrencyCode);

        if ($bQueueCookie) {
            Cookie::queue('active_currency_code', $sDefaultCurrencyCode, 1440);
        }

        request()->cookies->set('active_currency_code', $sDefaultCurrencyCode);
    }
}
