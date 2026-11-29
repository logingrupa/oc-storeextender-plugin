<?php

declare(strict_types=1);

namespace Logingrupa\StoreExtender\Classes\Event\AgentCommerce;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Logingrupa\StoreExtender\Classes\Color\ColorFamilyMatcher;
use Logingrupa\StoreExtender\Classes\Color\ColorMapRepository;
use Logingrupa\StoreExtender\Classes\Color\OfferShadeResolver;
use Logingrupa\StoreExtender\Classes\Helper\OfferImageHelper;
use Lovata\Shopaholic\Classes\Store\OfferListStore;
use Lovata\Shopaholic\Models\Offer;
use Lovata\Shopaholic\Models\Product;

/**
 * String-event bridge extending AgentCommerce offer lookup and variant payloads with:
 * - Cached ColorMapRepository + Offer.variation shade index
 * - Active offer pre-intersection via OfferListStore before hydrating any OfferItem
 * - Batched color_family[] matching (with multilingual ColorFamilyMatcher synonym resolution),
 *   exact shade_code matching (with Offer.variation fallback and # stripping),
 *   and deterministic CIELAB CIE76 Delta-E hex search
 * - Non-resizing OfferImageHelper::swatchIfWarm() swatch URL enrichment
 */
class ColorLookupBridge
{
    public const CACHE_TTL_SECONDS = 600;

    public const DEFAULT_MAX_DELTA_E = 35.0;

    public const MAX_DELTA_E_LIMIT = 200.0;

    public const MAX_FAMILY_TERMS = 20;

    public const MAX_TERM_LENGTH = 64;

    private ?string $sMemoizedCacheKey = null;

    /** @var array{by_offer_id: array<int, array{family: string, families: list<string>, shade_code: ?string, hex: ?string, lab: ?array{0: float, 1: float, 2: float}}>}|null */
    private ?array $arMemoizedColorIndex = null;

    /**
     * @param  mixed  $obEvent  untyped: October passes PriorityDispatcher
     */
    public function subscribe($obEvent): void
    {
        $obEvent->listen('agentcommerce.lookup.allowedKeys', static function (): array {
            return self::lookupAllowedKeySchemas();
        });

        $obEvent->listen('agentcommerce.lookup.extendFilters', function ($arCriteria): ?array {
            if (!is_array($arCriteria)) {
                return null;
            }

            return $this->handleLookupFilters($arCriteria);
        });

        $obEvent->listen('agentcommerce.variant.extendPayload', function ($arPayload, $obOffer, $obProduct = null): array {
            if (!is_array($arPayload) || !$obOffer instanceof Offer) {
                return [];
            }

            $arExtra = $this->enrichVariantPayload($obOffer, $obProduct instanceof Product ? $obProduct : null);
            $sCleanName = self::resolveLocalizedOfferName($arPayload);
            if ($sCleanName !== null) {
                $arExtra['name'] = $sCleanName;
            }

            return $arExtra;
        });
    }

    /**
     * Registers NAILS Cosmetics shade/color lookup keys and JSON schemas with AgentCommerce.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function lookupAllowedKeySchemas(): array
    {
        return [
            'shade_code' => [
                'type' => 'string',
                'description' => 'Exact shade code (e.g. "1007", "F1007", "DISCO 30").',
            ],
            'color_family' => [
                'oneOf' => [
                    ['type' => 'string'],
                    ['type' => 'array', 'items' => ['type' => 'string']],
                ],
                'description' => 'Color family name or multilingual synonym (e.g. "red", "nude", "sarkans", "green").',
            ],
            'hex' => [
                'type' => 'string',
                'pattern' => '^#?[0-9A-Fa-f]{6}$',
                'description' => 'Target 6-digit hex color (e.g. "D00000" on GET or "#D00000" on POST/MCP) ranked by CIELAB Delta-E.',
            ],
            'max_color_distance' => [
                'type' => 'number',
                'description' => 'Maximum CIELAB CIE76 Delta-E distance for hex search (default 35, max 200).',
            ],
        ];
    }

    /**
     * Prevents mixed-language doubled names on 1C offers whose Offer.name already carries an English
     * product title while Product.name is translated (e.g. Norwegian Product + English "Title (Shade)").
     *
     * @param  array<string, mixed>  $arPayload
     */
    public static function resolveLocalizedOfferName(array $arPayload): ?string
    {
        $sProductName = is_string($arPayload['product_name'] ?? null) ? trim($arPayload['product_name']) : '';
        $sVariantName = is_string($arPayload['variant_name'] ?? null) ? trim($arPayload['variant_name']) : '';
        $sComposedName = is_string($arPayload['name'] ?? null) ? trim($arPayload['name']) : '';

        if ($sProductName === '' || $sVariantName === '' || $sComposedName !== $sProductName . ' — ' . $sVariantName) {
            return null;
        }

        if (
            preg_match('/\A(.+?)\s*(\([^()]+(?:\([^()]*\)[^()]*)*\))\z/u', $sVariantName, $arMatches) === 1
            && mb_strlen(trim($arMatches[1]), 'UTF-8') >= 8
        ) {
            return $sProductName . ' ' . trim($arMatches[2]);
        }

        if (preg_match('/\b\d+(?:[.,]\d+)?\s*(?:ml|g|gr|l|kg|mm|cm|oz|pcs|stk)\b/iu', $sVariantName) === 1) {
            $arProductTokens = self::meaningfulTokens($sProductName);
            $arVariantTokens = self::meaningfulTokens($sVariantName);
            if (count(array_intersect($arProductTokens, $arVariantTokens)) >= 2) {
                return $sProductName;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function meaningfulTokens(string $sText): array
    {
        $sNormalized = mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $sText), 'UTF-8');
        $arTokens = preg_split('/\s+/u', trim($sNormalized)) ?: [];

        return array_values(array_unique(array_filter(
            $arTokens,
            static fn (string $sToken): bool => mb_strlen($sToken, 'UTF-8') >= 3
        )));
    }

    /**
     * @param  array<string, mixed>  $arCriteria
     * @return array{handled: bool, offer_ids: list<int>, meta: array<int, array<string, mixed>>}|null
     */
    public function handleLookupFilters(array $arCriteria): ?array
    {
        $arFamilies = $this->normalizeFamilyFilter($arCriteria['color_family'] ?? null);
        $sHex = $this->normalizeHex($arCriteria['hex'] ?? null);
        $sShadeCode = OfferShadeResolver::matchKey($arCriteria['shade_code'] ?? null);

        if ($arFamilies === [] && $sHex === null && $sShadeCode === '') {
            return null;
        }

        $arIndex = $this->getOfferColorIndex();
        $arActiveIdMap = array_flip(array_map('intval', (array) OfferListStore::instance()->active->get()));
        $arTargetLab = $sHex !== null ? self::hexToLab($sHex) : null;
        $fMaxDeltaE = is_numeric($arCriteria['max_color_distance'] ?? null)
            ? max(0.0, min(self::MAX_DELTA_E_LIMIT, (float) $arCriteria['max_color_distance']))
            : self::DEFAULT_MAX_DELTA_E;

        $arScored = [];
        $arMeta = [];

        foreach ($arIndex['by_offer_id'] as $iOfferId => $arEntry) {
            if (!isset($arActiveIdMap[$iOfferId])) {
                continue;
            }

            if ($arFamilies !== [] && array_intersect($arFamilies, $arEntry['families']) === []) {
                continue;
            }

            if ($sShadeCode !== '' && OfferShadeResolver::matchKey($arEntry['shade_code']) !== $sShadeCode) {
                continue;
            }

            $fDistance = 0.0;
            if ($arTargetLab !== null) {
                if ($arEntry['lab'] === null) {
                    continue;
                }
                $fDistance = self::deltaE76($arTargetLab, $arEntry['lab']);
                if ($fDistance > $fMaxDeltaE) {
                    continue;
                }
            }

            $arScored[] = ['offer_id' => $iOfferId, 'distance' => $fDistance];
            $arRowMeta = self::buildNonEmptyMeta($arEntry);
            if ($arTargetLab !== null) {
                $arRowMeta['color_distance'] = round($fDistance, 2);
            }
            $arMeta[$iOfferId] = $arRowMeta;
        }

        usort($arScored, static function (array $arLeft, array $arRight): int {
            $iCmp = $arLeft['distance'] <=> $arRight['distance'];

            return $iCmp !== 0 ? $iCmp : ($arLeft['offer_id'] <=> $arRight['offer_id']);
        });

        return [
            'handled' => true,
            'offer_ids' => array_map(static fn (array $arRow): int => $arRow['offer_id'], $arScored),
            'meta' => $arMeta,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function enrichVariantPayload(Offer $obOffer, ?Product $obProduct = null): array
    {
        $arExtra = [];
        $sSwatch = $this->resolveWarmSwatch($obOffer, $obProduct);
        if ($sSwatch !== '') {
            $arExtra['swatch_image'] = $sSwatch;
        }

        $arIndex = $this->getOfferColorIndex();
        $iOfferId = (int) $obOffer->getKey();
        if (isset($arIndex['by_offer_id'][$iOfferId])) {
            $arExtra = array_merge($arExtra, self::buildNonEmptyMeta($arIndex['by_offer_id'][$iOfferId]));
        }

        return $arExtra;
    }

    /**
     * Emits only populated color/shade fields so shade-only offers never leak empty color fields.
     *
     * @param  array{family: string, families: list<string>, shade_code: ?string, hex: ?string, lab: ?array{0: float, 1: float, 2: float}}  $arEntry
     * @return array<string, mixed>
     */
    private static function buildNonEmptyMeta(array $arEntry): array
    {
        $arMeta = [];
        if ($arEntry['family'] !== '') {
            $arMeta['color_family'] = $arEntry['family'];
        }
        if ($arEntry['families'] !== []) {
            $arMeta['color_families'] = $arEntry['families'];
        }
        if ($arEntry['shade_code'] !== null) {
            $arMeta['shade_code'] = $arEntry['shade_code'];
        }
        if ($arEntry['hex'] !== null) {
            $arMeta['hex'] = $arEntry['hex'];
        }

        return $arMeta;
    }

    private function resolveWarmSwatch(Offer $obOffer, ?Product $obProduct): string
    {
        if ($obOffer->relationLoaded('preview_image')) {
            $sOfferSwatch = OfferImageHelper::swatchIfWarm($obOffer->getRelation('preview_image'));
            if ($sOfferSwatch !== '') {
                return $sOfferSwatch;
            }
        }

        if ($obProduct !== null && $obProduct->relationLoaded('preview_image')) {
            $obProductImage = $obProduct->getRelation('preview_image');
            $sSwatch = OfferImageHelper::swatchIfWarm($obProductImage);
            if ($sSwatch !== '') {
                return $sSwatch;
            }
            $sHeroPhone = OfferImageHelper::heroPhoneIfWarm($obProductImage);
            if ($sHeroPhone !== '') {
                return $sHeroPhone;
            }

            return OfferImageHelper::heroIfWarm($obProductImage);
        }

        return '';
    }

    /**
     * @return array{by_offer_id: array<int, array{family: string, families: list<string>, shade_code: ?string, hex: ?string, lab: ?array{0: float, 1: float, 2: float}}>}
     */
    private function getOfferColorIndex(): array
    {
        $obRepo = new ColorMapRepository();
        $sVersion = $obRepo->getVersion() ?: 'v0';
        $sCacheKey = 'storeextender.agentcommerce.color_index.v2.' . md5($sVersion);

        if ($this->sMemoizedCacheKey === $sCacheKey && $this->arMemoizedColorIndex !== null) {
            return $this->arMemoizedColorIndex;
        }

        $arIndex = (array) Cache::remember($sCacheKey, self::CACHE_TTL_SECONDS, static function () use ($obRepo): array {
            $arColorMap = $obRepo->getColorMap();
            $bHasVariation = Schema::hasColumn('lovata_shopaholic_offers', 'variation');
            $arColumns = $bHasVariation ? ['id', 'external_id', 'variation'] : ['id', 'external_id'];

            $arByOfferId = [];
            $obOffers = DB::table('lovata_shopaholic_offers')
                ->where('active', true)
                ->whereNull('deleted_at')
                ->get($arColumns);

            foreach ($obOffers as $obOffer) {
                $sExternalId = is_string($obOffer->external_id ?? null) ? $obOffer->external_id : '';
                $sOfferUuid = $sExternalId !== '' && str_contains($sExternalId, '#')
                    ? substr($sExternalId, (int) strrpos($sExternalId, '#') + 1)
                    : $sExternalId;

                $arEntry = ($sOfferUuid !== '' && isset($arColorMap[$sOfferUuid]) && is_array($arColorMap[$sOfferUuid]))
                    ? $arColorMap[$sOfferUuid]
                    : null;

                $sVariation = $bHasVariation ? ($obOffer->variation ?? null) : null;
                $sShadeCode = OfferShadeResolver::resolve($arEntry['shade_code'] ?? null, $sVariation);

                if ($arEntry === null && $sShadeCode === null) {
                    continue;
                }

                $sHex = ($arEntry !== null && is_string($arEntry['hex'] ?? null))
                    ? self::normalizeHexStatic($arEntry['hex'])
                    : null;
                $arFamilies = [];
                if ($arEntry !== null) {
                    $arFamilies = array_values(array_unique(array_map(
                        static fn (mixed $mFam): string => strtolower(trim((string) $mFam)),
                        is_array($arEntry['families'] ?? null) ? $arEntry['families'] : [(string) ($arEntry['family'] ?? '')]
                    )));
                    $arFamilies = array_values(array_filter($arFamilies, static fn (string $sFam): bool => $sFam !== ''));
                }

                $arByOfferId[(int) $obOffer->id] = [
                    'family' => $arEntry !== null ? strtolower(trim((string) ($arEntry['family'] ?? ($arFamilies[0] ?? '')))) : '',
                    'families' => $arFamilies,
                    'shade_code' => $sShadeCode,
                    'hex' => $sHex,
                    'lab' => $sHex !== null ? self::hexToLab($sHex) : null,
                ];
            }

            return ['by_offer_id' => $arByOfferId];
        });

        $this->sMemoizedCacheKey = $sCacheKey;
        $this->arMemoizedColorIndex = $arIndex;

        return $arIndex;
    }

    /**
     * @return array{0: float, 1: float, 2: float}
     */
    public static function hexToLab(string $sHex): array
    {
        $sClean = ltrim($sHex, '#');
        $fRed = self::srgbToLinear(hexdec(substr($sClean, 0, 2)) / 255.0);
        $fGreen = self::srgbToLinear(hexdec(substr($sClean, 2, 2)) / 255.0);
        $fBlue = self::srgbToLinear(hexdec(substr($sClean, 4, 2)) / 255.0);

        // sRGB to XYZ (D65 reference white)
        $fX = ($fRed * 0.4124564 + $fGreen * 0.3575761 + $fBlue * 0.1804375) / 0.95047;
        $fY = ($fRed * 0.2126729 + $fGreen * 0.7151522 + $fBlue * 0.0721750) / 1.00000;
        $fZ = ($fRed * 0.0193339 + $fGreen * 0.1191920 + $fBlue * 0.9503041) / 1.08883;

        $fFx = self::labF($fX);
        $fFy = self::labF($fY);
        $fFz = self::labF($fZ);

        return [
            116.0 * $fFy - 16.0,
            500.0 * ($fFx - $fFy),
            200.0 * ($fFy - $fFz),
        ];
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $arLabA
     * @param  array{0: float, 1: float, 2: float}  $arLabB
     */
    public static function deltaE76(array $arLabA, array $arLabB): float
    {
        $fDl = $arLabA[0] - $arLabB[0];
        $fDa = $arLabA[1] - $arLabB[1];
        $fDb = $arLabA[2] - $arLabB[2];

        return sqrt($fDl * $fDl + $fDa * $fDa + $fDb * $fDb);
    }

    private static function srgbToLinear(float $fChannel): float
    {
        return $fChannel <= 0.04045
            ? $fChannel / 12.92
            : (($fChannel + 0.055) / 1.055) ** 2.4;
    }

    private static function labF(float $fValue): float
    {
        return $fValue > 0.008856
            ? $fValue ** (1.0 / 3.0)
            : (7.787 * $fValue) + (16.0 / 116.0);
    }

    /**
     * @return list<string>
     */
    private function normalizeFamilyFilter(mixed $mRaw): array
    {
        $arList = is_array($mRaw) ? $mRaw : (is_string($mRaw) ? [$mRaw] : []);
        $arList = array_slice($arList, 0, self::MAX_FAMILY_TERMS);
        $obMatcher = new ColorFamilyMatcher();
        $arClean = [];

        foreach ($arList as $mItem) {
            if (!is_string($mItem)) {
                continue;
            }
            $sTrimmed = trim($mItem);
            if ($sTrimmed === '' || mb_strlen($sTrimmed, 'UTF-8') > self::MAX_TERM_LENGTH) {
                continue;
            }
            foreach ($obMatcher->resolveFamilies($sTrimmed) as $sFamily) {
                if ($sFamily !== '') {
                    $arClean[$sFamily] = true;
                }
            }
        }

        return array_keys($arClean);
    }

    private function normalizeHex(mixed $mRaw): ?string
    {
        return is_string($mRaw) ? self::normalizeHexStatic($mRaw) : null;
    }

    private static function normalizeHexStatic(string $sRaw): ?string
    {
        $sTrimmed = strtoupper(trim($sRaw));
        if (preg_match('/\A#?([0-9A-F]{6})\z/', $sTrimmed, $arMatches) !== 1) {
            return null;
        }

        return '#' . $arMatches[1];
    }
}
