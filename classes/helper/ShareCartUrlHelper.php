<?php

declare(strict_types=1);

namespace Logingrupa\StoreExtender\Classes\Helper;

use Illuminate\Support\Facades\Route;
use System\Models\SiteDefinition;
use Throwable;

/**
 * Soft-dependency resolver for the absolute /cart/share base URL exposed to cart partials.
 * Fails closed to null when AgentCommerce is absent, older than v1.7.0, or has sharing disabled.
 */
final class ShareCartUrlHelper
{
    private const DISCOVERY_HELPER_CLASS = 'Logingrupa\\AgentCommerce\\Classes\\Helper\\SiteDiscoveryUrl';
    private const SHARE_ROUTE_NAME = 'agentcommerce.cart_share.show';

    public static function resolveForActiveSite(?SiteDefinition $obSite = null): ?string
    {
        return self::resolveFromCallable(
            [self::DISCOVERY_HELPER_CLASS, 'sharedCartUrl'],
            $obSite
        );
    }

    /**
     * @param  array{0: class-string|string, 1: string}  $arCallable
     */
    public static function resolveFromCallable(array $arCallable, ?SiteDefinition $obSite = null): ?string
    {
        if (!Route::has(self::SHARE_ROUTE_NAME) || !is_callable($arCallable)) {
            return null;
        }

        try {
            $mUrl = $arCallable($obSite);

            return is_string($mUrl) && trim($mUrl) !== '' ? trim($mUrl) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
