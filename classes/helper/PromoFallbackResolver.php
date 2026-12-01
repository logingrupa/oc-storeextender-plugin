<?php

declare(strict_types=1);

namespace Logingrupa\StoreExtender\Classes\Helper;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lovata\Shopaholic\Models\PromoBlock;
use October\Rain\Support\Facades\Site;
use System\Models\SiteDefinition;

/**
 * Resolves empty-pivot Shopaholic PromoBlock shelves (`new` and `sale`) for AgentCommerce
 * without touching storefront home-page LazyPromoBlockLoader components.
 */
final class PromoFallbackResolver
{
    public const NEW_PRODUCTS_LIMIT = 28;

    private const PRODUCTS_TABLE = 'lovata_shopaholic_products';

    private const PRODUCT_SITE_TABLE = 'lovata_shopaholic_product_site_relation';

    /**
     * @return array{handled: bool, product_ids?: list<int>, preferred_product_order?: list<int>, on_sale_only?: bool}|null
     */
    public function resolve(mixed $obPromo): ?array
    {
        if (! $obPromo instanceof PromoBlock) {
            return null;
        }

        $sCode = strtolower(trim((string) $obPromo->getAttribute('code')));
        if ($sCode === 'sale') {
            return [
                'handled' => true,
                'on_sale_only' => true,
            ];
        }

        if ($sCode === 'new') {
            $arProductIds = $this->fetchNewestActiveProductIds($this->activeSiteId());

            return [
                'handled' => true,
                'product_ids' => $arProductIds,
                'preferred_product_order' => $arProductIds,
            ];
        }

        return null;
    }

    /**
     * @return list<int>
     */
    private function fetchNewestActiveProductIds(int $iSiteId): array
    {
        if (! Schema::hasTable(self::PRODUCTS_TABLE)) {
            return [];
        }

        $obQuery = DB::table(self::PRODUCTS_TABLE.' as p')
            ->where('p.active', true)
            ->whereNull('p.deleted_at');

        if ($iSiteId > 0 && Schema::hasTable(self::PRODUCT_SITE_TABLE)) {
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

        $arIds = [];
        foreach ($obQuery->orderByDesc('p.id')->limit(self::NEW_PRODUCTS_LIMIT)->pluck('p.id') as $mId) {
            $iId = (int) $mId;
            if ($iId > 0) {
                $arIds[] = $iId;
            }
        }

        return $arIds;
    }

    private function activeSiteId(): int
    {
        $obSite = Site::getActiveSite();

        return $obSite instanceof SiteDefinition ? (int) $obSite->id : 0;
    }
}
