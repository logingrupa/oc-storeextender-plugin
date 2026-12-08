<?php

declare(strict_types=1);

namespace Logingrupa\StoreExtender\Classes\Event\AgentCommerce;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Lovata\Shopaholic\Models\Offer;
use Throwable;

/**
 * String-event bridge exposing StoreExtender's offer-level popularity column
 * (se_offer_popularity_idx) to AgentCommerce v1.8.0+ lookup sorting.
 */
class OfferPopularityBridge
{
    public const SORT_KEY = 'popularity';
    public const CACHE_TTL_SECONDS = 300;
    private const CACHE_KEY_PREFIX = 'storeextender.agentcommerce.offer_popularity_scores.v1.';

    /**
     * @param  mixed  $obEvent  untyped: October passes PriorityDispatcher
     */
    public function subscribe($obEvent): void
    {
        $obEvent->listen('agentcommerce.lookup.sortOptions', static fn (): array => [
            self::SORT_KEY => 'most popular offers first',
        ]);

        $obEvent->listen('agentcommerce.lookup.resolveSort', function ($mSortKey = null): ?array {
            if (!is_string($mSortKey) || strtolower(trim($mSortKey)) !== self::SORT_KEY) {
                return null;
            }

            return [
                'handled' => true,
                'scores' => $this->loadPopularityScores(),
            ];
        });
    }

    /**
     * Loads positive offer popularity scores using the covering index se_offer_popularity_idx
     * (deleted_at, popularity, id) with a 5-minute TTL cache isolated per DB host/database/shop.
     *
     * @return array<int, int>
     */
    public function loadPopularityScores(): array
    {
        try {
            $mCached = Cache::remember(self::cacheKey(), self::CACHE_TTL_SECONDS, static function (): array {
                // orderBy() strips Offer's SortableScope so se_offer_popularity_idx runs as a covering backward scan.
                $arRaw = Offer::where('popularity', '>', 0)
                    ->orderBy('popularity', 'desc')
                    ->orderBy('id', 'desc')
                    ->toBase()
                    ->pluck('popularity', 'id')
                    ->all();

                $arScores = [];
                foreach ($arRaw as $mOfferId => $mScore) {
                    $iOfferId = (int) $mOfferId;
                    $iScore = (int) $mScore;
                    if ($iOfferId > 0 && $iScore > 0) {
                        $arScores[$iOfferId] = $iScore;
                    }
                }

                return $arScores;
            });

            return is_array($mCached) ? $mCached : [];
        } catch (Throwable) {
            return [];
        }
    }

    public static function cacheKey(): string
    {
        $obConnection = DB::connection();
        $sConnectionName = (string) $obConnection->getName();
        $mRawHost = $obConnection->getConfig('host');
        $sHost = is_array($mRawHost) ? implode(',', array_map('strval', $mRawHost)) : (string) ($mRawHost ?? '');
        $sPort = (string) ($obConnection->getConfig('port') ?? '');
        $sDatabase = (string) $obConnection->getDatabaseName();
        $sAppUrl = strtolower(rtrim((string) Config::get('app.url', ''), '/'));

        return self::buildCacheKey($sConnectionName, $sHost, $sPort, $sDatabase, $sAppUrl);
    }

    public static function buildCacheKey(
        string $sConnectionName,
        string $sHost,
        string $sPort,
        string $sDatabase,
        string $sAppUrl
    ): string {
        $sFingerprint = implode('|', [
            trim($sConnectionName),
            trim($sHost),
            trim($sPort),
            trim($sDatabase),
            strtolower(rtrim(trim($sAppUrl), '/')),
        ]);

        return self::CACHE_KEY_PREFIX.substr(sha1($sFingerprint), 0, 12);
    }

    public static function clearCache(): void
    {
        try {
            Cache::forget(self::cacheKey());
        } catch (Throwable) {
            // Ignore cache backend errors during explicit test cleanup.
        }
    }
}
