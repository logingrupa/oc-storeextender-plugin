<?php

declare(strict_types=1);

namespace Logingrupa\StoreExtender\Classes\Event\AgentCommerce;

use Logingrupa\StoreExtender\Classes\Color\ColorFamilyHubReader;
use Logingrupa\StoreExtender\Classes\Color\CollectionSummaryReader;
use Logingrupa\StoreExtender\Classes\Helper\PromoFallbackResolver;
use System\Models\SiteDefinition;
use Throwable;

/**
 * String-event bridge wiring StoreExtender's color-family taxonomy, collection_slug filter,
 * and empty-pivot PromoBlock fallbacks into AgentCommerce v1.6.0+.
 */
class CollectionCatalogBridge
{
    /**
     * @param  mixed  $obEvent  untyped: October passes PriorityDispatcher
     */
    public function subscribe($obEvent): void
    {
        $obEvent->listen('agentcommerce.collections.list', function ($obSite = null): array {
            return (new CollectionSummaryReader())->listForSite($obSite instanceof SiteDefinition ? $obSite : null);
        });

        $obEvent->listen('agentcommerce.lookup.allowedKeys', static fn (): array => [
            'collection_slug' => ['type' => 'string'],
        ]);

        $obEvent->listen('agentcommerce.lookup.extendFilters', function ($arCriteria = []): ?array {
            if (! is_array($arCriteria) || ! isset($arCriteria['collection_slug']) || ! is_string($arCriteria['collection_slug'])) {
                return null;
            }

            $sSlug = trim($arCriteria['collection_slug']);
            if ($sSlug === '') {
                return null;
            }

            try {
                $arRawIds = (new ColorFamilyHubReader())->offerIdList($sSlug);
            } catch (Throwable) {
                $arRawIds = [];
            }

            $arOfferIds = array_values(array_unique(array_filter(
                array_map('intval', $arRawIds),
                static fn (int $iOfferId): bool => $iOfferId > 0
            )));

            return [
                'handled' => true,
                'offer_ids' => $arOfferIds,
            ];
        });

        $obEvent->listen('agentcommerce.promo.resolveFilter', function ($obPromo = null): ?array {
            return (new PromoFallbackResolver())->resolve($obPromo);
        });
    }
}
