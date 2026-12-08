<?php

declare(strict_types=1);

namespace Logingrupa\StoreExtender\Classes\Helper;

use Illuminate\Support\Facades\Route;
use System\Models\SiteDefinition;
use Throwable;

/**
 * Soft-dependency resolver for canonical AgentCommerce URLs exposed to theme partials and robots.txt.
 * Fails closed to null when AgentCommerce is absent, outdated, or has the target switch disabled.
 */
final class AgentCommerceUrlHelper
{
    private const DISCOVERY_HELPER_CLASS = 'Logingrupa\\AgentCommerce\\Classes\\Helper\\SiteDiscoveryUrl';
    private const LLMS_TXT_ROUTE_NAME = 'agentcommerce.llms_txt';
    private const MCP_SERVER_CARD_ROUTE_NAME = 'agentcommerce.mcp.server_card';

    public static function llmsTxtUrl(?SiteDefinition $obSite = null): ?string
    {
        return self::resolveFromCallable(
            self::LLMS_TXT_ROUTE_NAME,
            [self::DISCOVERY_HELPER_CLASS, 'llmsTxtUrl'],
            $obSite
        );
    }

    public static function mcpServerCardUrl(?SiteDefinition $obSite = null): ?string
    {
        return self::resolveFromCallable(
            self::MCP_SERVER_CARD_ROUTE_NAME,
            [self::DISCOVERY_HELPER_CLASS, 'mcpServerCardUrl'],
            $obSite
        );
    }

    /**
     * @param  array{0: class-string|string, 1: string}  $arCallable
     */
    public static function resolveFromCallable(string $sRouteName, array $arCallable, ?SiteDefinition $obSite = null): ?string
    {
        if (!Route::has($sRouteName) || !is_callable($arCallable)) {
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
