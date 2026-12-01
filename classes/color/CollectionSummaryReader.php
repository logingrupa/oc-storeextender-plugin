<?php

declare(strict_types=1);

namespace Logingrupa\StoreExtender\Classes\Color;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Logingrupa\StoreExtender\Classes\Helper\ColorFamilyHelper;
use Logingrupa\StoreExtender\Models\ColorFamilyMeta;
use System\Models\SiteDefinition;

/**
 * Builds collection & color-family discovery summaries for AgentCommerce using one batched SQL
 * eligibility query matching lookup_offers?collection_slug=...&in_stock_only=true 1-to-1.
 */
final class CollectionSummaryReader
{
    private const OFFERS_TABLE = 'lovata_shopaholic_offers';

    private const PRODUCTS_TABLE = 'lovata_shopaholic_products';

    private const OFFER_SITE_TABLE = 'lovata_shopaholic_offer_site_relation';

    private const PRODUCT_SITE_TABLE = 'lovata_shopaholic_product_site_relation';

    /**
     * @return list<array{slug: string, name: string, group: 'collection'|'color', offer_count: int, swatch_hex: ?string}>
     */
    public function listForSite(?SiteDefinition $obSite): array
    {
        $sLocale = $this->resolveLocale($obSite);
        $iSiteId = $obSite instanceof SiteDefinition ? (int) $obSite->id : 0;

        $arFamilyMap = (new ColorFamilyMatcher())->families($sLocale);
        if ($arFamilyMap === []) {
            return [];
        }
        $arFamilyMap = ColorFamilyHelper::applyThemeMessageNames($arFamilyMap, $sLocale);

        $arRawBySlug = [];
        $arUnionIds = [];
        foreach (array_keys($arFamilyMap) as $sSlug) {
            $sSlug = (string) $sSlug;
            $arIds = ColorFamilyHelper::rawOfferIdsForFamily($sSlug);
            $arRawBySlug[$sSlug] = $arIds;
            foreach ($arIds as $iOfferId) {
                $arUnionIds[$iOfferId] = true;
            }
        }

        if ($arUnionIds === []) {
            return [];
        }

        $arEligibleSet = $this->fetchEligibleOfferIdSet(array_keys($arUnionIds), $iSiteId);

        return self::assembleSummaries($arFamilyMap, $arRawBySlug, $arEligibleSet);
    }

    /**
     * Pure assembly seam for unit testing (collections first in taxonomy order, then colors; 0-count dropped).
     *
     * @param  array<string, array<string, mixed>>  $arFamilyMap
     * @param  array<string, list<int>>  $arRawBySlug
     * @param  array<int, bool>  $arEligibleSet
     * @return list<array{slug: string, name: string, group: 'collection'|'color', offer_count: int, swatch_hex: ?string}>
     */
    public static function assembleSummaries(array $arFamilyMap, array $arRawBySlug, array $arEligibleSet): array
    {
        $arCollections = [];
        $arColors = [];

        foreach ($arFamilyMap as $sSlug => $arFamily) {
            $sSlug = (string) $sSlug;
            $iCount = 0;
            foreach ($arRawBySlug[$sSlug] ?? [] as $iOfferId) {
                if (isset($arEligibleSet[$iOfferId])) {
                    $iCount++;
                }
            }
            if ($iCount === 0) {
                continue;
            }

            $bIsCollection = ($arFamily['kind'] ?? '') === ColorFamilyMeta::KIND_COLLECTION;
            $sHex = is_string($arFamily['hex'] ?? null) && trim($arFamily['hex']) !== ''
                ? trim($arFamily['hex'])
                : null;

            $arRow = [
                'slug' => $sSlug,
                'name' => trim((string) ($arFamily['name'] ?? '')) !== '' ? trim((string) $arFamily['name']) : $sSlug,
                'group' => $bIsCollection ? 'collection' : 'color',
                'offer_count' => $iCount,
                'swatch_hex' => $sHex,
            ];

            if ($bIsCollection) {
                $arCollections[] = $arRow;
            } else {
                $arColors[] = $arRow;
            }
        }

        return array_merge($arCollections, $arColors);
    }

    /**
     * Single batched SQL check enforcing active, non-deleted, in-stock offers on active, non-deleted,
     * site-visible products (identical to ShopaholicCatalogLookup with in_stock_only=true).
     *
     * @param  list<int>  $arCandidateIds
     * @return array<int, bool>
     */
    private function fetchEligibleOfferIdSet(array $arCandidateIds, int $iSiteId): array
    {
        if ($arCandidateIds === [] || ! Schema::hasTable(self::OFFERS_TABLE) || ! Schema::hasTable(self::PRODUCTS_TABLE)) {
            return [];
        }

        $bHasOfferSites = $iSiteId > 0 && Schema::hasTable(self::OFFER_SITE_TABLE);
        $bHasProductSites = $iSiteId > 0 && Schema::hasTable(self::PRODUCT_SITE_TABLE);

        $obQuery = DB::table(self::OFFERS_TABLE.' as o')
            ->join(self::PRODUCTS_TABLE.' as p', 'p.id', '=', 'o.product_id')
            ->whereIn('o.id', $arCandidateIds)
            ->where('o.active', true)
            ->whereNull('o.deleted_at')
            ->where('o.quantity', '>', 0)
            ->where('p.active', true)
            ->whereNull('p.deleted_at');

        if ($bHasOfferSites) {
            $obQuery->where(static function (Builder $obWhere) use ($iSiteId): void {
                $obWhere->whereNotExists(static function (Builder $obSub): void {
                    $obSub->select(DB::raw(1))
                        ->from(self::OFFER_SITE_TABLE)
                        ->whereColumn(self::OFFER_SITE_TABLE.'.offer_id', 'o.id');
                })->orWhereExists(static function (Builder $obSub) use ($iSiteId): void {
                    $obSub->select(DB::raw(1))
                        ->from(self::OFFER_SITE_TABLE)
                        ->whereColumn(self::OFFER_SITE_TABLE.'.offer_id', 'o.id')
                        ->where(self::OFFER_SITE_TABLE.'.site_id', $iSiteId);
                });
            });
        }

        if ($bHasProductSites) {
            $obQuery->where(static function (Builder $obWhere) use ($iSiteId): void {
                $obWhere->whereNotExists(static function (Builder $obSub): void {
                    $obSub->select(DB::raw(1))
                        ->from(self::PRODUCT_SITE_TABLE)
                        ->whereColumn(self::PRODUCT_SITE_TABLE.'.product_id', 'p.id');
                })->orWhereExists(static function (Builder $obSub) use ($iSiteId): void {
                    $obSub->select(DB::raw(1))
                        ->from(self::PRODUCT_SITE_TABLE)
                        ->whereColumn(self::PRODUCT_SITE_TABLE.'.product_id', 'p.id')
                        ->where(self::PRODUCT_SITE_TABLE.'.site_id', $iSiteId);
                });
            });
        }

        $arEligibleSet = [];
        foreach ($obQuery->pluck('o.id') as $mOfferId) {
            $iOfferId = (int) $mOfferId;
            if ($iOfferId > 0) {
                $arEligibleSet[$iOfferId] = true;
            }
        }

        return $arEligibleSet;
    }

    private function resolveLocale(?SiteDefinition $obSite): string
    {
        if ($obSite instanceof SiteDefinition) {
            $sLocale = trim((string) ($obSite->hard_locale ?: $obSite->locale ?: ''));
            if ($sLocale !== '') {
                return $sLocale;
            }
        }

        return (string) app()->getLocale() ?: ColorFamilyMatcher::LOCALE_DEFAULT;
    }
}
