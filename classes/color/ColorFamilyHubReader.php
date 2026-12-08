<?php namespace Logingrupa\StoreExtender\Classes\Color;

use Logingrupa\StoreExtender\Classes\Helper\ColorFamilyHelper;
use Logingrupa\StoreExtender\Classes\Helper\OfferImageHelper;
use Logingrupa\StoreExtender\Models\ColorFamilyMeta;
use Logingrupa\StoreExtender\Models\Settings;
use Lovata\Shopaholic\Classes\Item\OfferItem;
use Lovata\Shopaholic\Classes\Store\OfferListStore;

/**
 * Class ColorFamilyHubReader
 *
 * The read side of the collections hub: which families this shop publishes,
 * how many live shades each one carries and which of them is worth indexing.
 *
 * Membership is DERIVED on every read, never stored. The color classifier
 * re-syncs hourly, so a copied membership pivot gives two answers to "what is
 * in DISCO" within a day. The family -> offer link comes from the same
 * CCache-backed FilterShopaholic property store the catalog filter reads, and
 * the count is the intersect with the active offer list, because that
 * intersect is exactly what the grid draws (OfferCollection::applySorting
 * intersects as it reorders).
 *
 * Fail-safe like the rest of the color surface: an unsynced taxonomy, an
 * absent FilterShopaholic or an unknown slug answers an empty list or null,
 * never an exception. A public hub page must not 500 on missing data.
 *
 * @package Logingrupa\StoreExtender\Classes\Color
 */
class ColorFamilyHubReader
{
    /** First path segment of the hub and of every family page */
    const PATH_SEGMENT = 'collections';

    /** Shades a family needs before its page is worth indexing */
    const SHADE_THRESHOLD_DEFAULT = 8;

    /** @var array<string, array> per-request memo of the live shade ids, keyed by family slug */
    protected $arOfferIdListMemo = [];

    /** @var array|null per-request memo of the active offer id list */
    protected $arActiveOfferIdListMemo = null;

    /** @var array|null the active offer ids flipped for isset() lookups, built once per request */
    protected $arActiveOfferIdSetMemo = null;

    /**
     * Every family this shop can show a page for, collections first in
     * taxonomy order, then colors. A family with no live shade is left out
     * entirely - it gets no chip and no page (Gold and Beige carry zero).
     *
     * @param string $sLocale     active locale code
     * @param int    $iCoverCount how many cover nails to resolve per family;
     *                            0 resolves none, which is what the sitemap
     *                            builder wants - it needs paths, not pictures,
     *                            and a derivative per family on a sitemap
     *                            render would be work for nobody
     * @return array [['slug','name','family','kind','hex','background','count','path','bIsIndexable','arNailList']]
     */
    public function familyList(string $sLocale, int $iCoverCount = 0): array
    {
        $arFamilyMap = $this->resolveFamilyMap($sLocale);
        if (empty($arFamilyMap)) {
            return [];
        }

        $arPendingBySlug = [];
        foreach (array_keys($arFamilyMap) as $sSlug) {
            $sSlug = (string) $sSlug;
            if (!isset($this->arOfferIdListMemo[$sSlug])) {
                $arPendingBySlug[$sSlug] = $this->activeRawOfferIds($sSlug);
            }
        }

        foreach (ColorFamilyHelper::orderOfferIdsByConfidenceBatch($arPendingBySlug) as $sSlug => $arOfferIdList) {
            $this->arOfferIdListMemo[$sSlug] = $arOfferIdList;
        }

        $arOfferIdListBySlug = [];
        foreach (array_keys($arFamilyMap) as $sSlug) {
            $arOfferIdListBySlug[(string) $sSlug] = $this->arOfferIdListMemo[(string) $sSlug];
        }

        $arFamilyList = static::assembleFamilyList($arFamilyMap, $arOfferIdListBySlug, $this->getShadeThreshold());
        if ($iCoverCount < 1) {
            return $arFamilyList;
        }

        foreach ($arFamilyList as $iIndex => $arFamily) {
            $arFamilyList[$iIndex]['arNailList'] = $this->nailList($arOfferIdListBySlug[$arFamily['slug']], $iCoverCount);
        }

        return $arFamilyList;
    }

    /**
     * The cover nails of one family, in the order the family page draws its
     * grid - classification confidence, so the first nail is the one that
     * most certainly IS that colour.
     *
     * Ordering this by anything else is a trap worth naming: an earlier draft
     * put the transparent cut-outs first, and the brown family led with a
     * black nail.
     *
     * @param array $arOfferIdList live offer ids, confidence ordered
     * @param int   $iCount
     * @return array<string> derivative URLs, offers without a picture skipped
     */
    protected function nailList(array $arOfferIdList, int $iCount): array
    {
        $arNailList = [];
        foreach ($arOfferIdList as $iOfferId) {
            if (count($arNailList) >= $iCount) {
                break;
            }

            $sUrl = OfferImageHelper::nail(OfferItem::make($iOfferId)->preview_image);
            if ($sUrl !== '') {
                $arNailList[] = $sUrl;
            }
        }

        return $arNailList;
    }

    /**
     * The families split the way the hub renders them: the named effects
     * people search for first, the color wheel after.
     *
     * @param string $sLocale
     * @return array ['collections' => array, 'colors' => array]
     */
    public function sectionList(string $sLocale): array
    {
        $arFamilyList = $this->familyList($sLocale);

        return [
            'collections' => array_values(array_filter(
                $arFamilyList,
                fn (array $arFamily) => $arFamily['kind'] === ColorFamilyMeta::KIND_COLLECTION
            )),
            'colors' => array_values(array_filter(
                $arFamilyList,
                fn (array $arFamily) => $arFamily['kind'] !== ColorFamilyMeta::KIND_COLLECTION
            )),
        ];
    }

    /**
     * One family by its value slug, or null when the slug is not a synced
     * family or carries no live shade. This is the family page's 404 rule,
     * and it costs one property-store read rather than the whole hub list.
     *
     * @param string $sSlug
     * @param string $sLocale
     * @return array|null
     */
    public function family(string $sSlug, string $sLocale): ?array
    {
        $arFamilyMap = $this->resolveFamilyMap($sLocale);
        if (!isset($arFamilyMap[$sSlug])) {
            return null;
        }

        $arFamilyList = static::assembleFamilyList(
            [$sSlug => $arFamilyMap[$sSlug]],
            [$sSlug => $this->offerIdList($sSlug)],
            $this->getShadeThreshold()
        );

        return $arFamilyList[0] ?? null;
    }

    /**
     * Live shade ids of one family, in the order the grid draws them
     * (classification confidence first). Empty for an unknown slug.
     *
     * @param string $sSlug
     * @return array
     */
    public function offerIdList(string $sSlug): array
    {
        if (isset($this->arOfferIdListMemo[$sSlug])) {
            return $this->arOfferIdListMemo[$sSlug];
        }

        $this->arOfferIdListMemo[$sSlug] = ColorFamilyHelper::orderOfferIdsByConfidence(
            $this->activeRawOfferIds($sSlug)
        );

        return $this->arOfferIdListMemo[$sSlug];
    }

    /**
     * Path of a family page, relative to the site route prefix. The sitemap
     * builder prefixes it per site; a template builds its own URL from the
     * page code.
     *
     * @param string $sSlug
     * @return string
     */
    public static function familyPath(string $sSlug): string
    {
        return '/'.self::PATH_SEGMENT.'/'.$sSlug;
    }

    /**
     * Path of the hub itself.
     *
     * @return string
     */
    public static function hubPath(): string
    {
        return '/'.self::PATH_SEGMENT;
    }

    /**
     * Shades a family page needs before it is indexable. A setting rather
     * than a constant so the line can move without a release: six collections
     * sit at five shades or fewer and a thin page is a liability, but the
     * right cut-off is an SEO judgement, not a code one.
     *
     * @return int
     */
    public function getShadeThreshold(): int
    {
        $iThreshold = (int) Settings::get('collection_shade_threshold', self::SHADE_THRESHOLD_DEFAULT);

        return $iThreshold > 0 ? $iThreshold : self::SHADE_THRESHOLD_DEFAULT;
    }

    /**
     * Pure assembly - the unit-testable seam. Collections keep taxonomy order
     * and come first, colors follow in taxonomy order; a family whose live
     * shade count is zero is dropped, so a chip is always a promise of
     * results.
     *
     * @param array $arFamilyMap ['<valueSlug>' => ['name','family','hex','kind','gradient']]
     * @param array $arOfferIdListBySlug ['<valueSlug>' => [<liveOfferId>]]
     * @param int   $iShadeThreshold
     * @return array
     */
    public static function assembleFamilyList(array $arFamilyMap, array $arOfferIdListBySlug, int $iShadeThreshold): array
    {
        $arCollectionList = [];
        $arColorList = [];

        foreach ($arFamilyMap as $sSlug => $arFamily) {
            $sSlug = (string) $sSlug;
            $iCount = count((array) ($arOfferIdListBySlug[$sSlug] ?? []));
            if ($iCount === 0) {
                continue;
            }

            $bIsCollection = ($arFamily['kind'] ?? '') === ColorFamilyMeta::KIND_COLLECTION;
            $arEntry = [
                'slug'         => $sSlug,
                'name'         => (string) ($arFamily['name'] ?? $sSlug),
                'family'       => (string) ($arFamily['family'] ?? ''),
                'kind'         => $bIsCollection ? ColorFamilyMeta::KIND_COLLECTION : ColorFamilyMeta::KIND_COLOR,
                'hex'          => $arFamily['hex'] ?? null,
                'background'   => ColorFamilyHelper::buildSwatchBackground($arFamily['hex'] ?? null, $arFamily['gradient'] ?? null),
                'count'        => $iCount,
                'path'         => static::familyPath($sSlug),
                'bIsIndexable' => $iCount >= $iShadeThreshold,
            ];

            if ($bIsCollection) {
                $arCollectionList[] = $arEntry;
                continue;
            }
            $arColorList[] = $arEntry;
        }

        return array_merge($arCollectionList, $arColorList);
    }

    /**
     * Taxonomy entries for one locale, named by the theme message wherever
     * the shop has its own wording - the same names the offer sheet and the
     * swatch strip print.
     *
     * @param string $sLocale
     * @return array
     */
    protected function resolveFamilyMap(string $sLocale): array
    {
        $arFamilyMap = (new ColorFamilyMatcher())->families($sLocale);
        if (empty($arFamilyMap)) {
            return [];
        }

        return ColorFamilyHelper::applyThemeMessageNames($arFamilyMap, $sLocale);
    }

    /**
     * A family's live offer ids in taxonomy order, unranked. The one derivation both
     * offerIdList() and familyList() build on, so the two cannot drift apart.
     *
     * @param string $sSlug
     * @return list<int>
     */
    protected function activeRawOfferIds(string $sSlug): array
    {
        $arActiveOfferIdSet = $this->getActiveOfferIdSet();
        if (empty($arActiveOfferIdSet)) {
            return [];
        }

        $arOfferIdList = [];
        foreach (ColorFamilyHelper::rawOfferIdsForFamily($sSlug) as $iOfferId) {
            if (isset($arActiveOfferIdSet[$iOfferId])) {
                $arOfferIdList[] = $iOfferId;
            }
        }

        return $arOfferIdList;
    }

    /**
     * @return array active offer ids as keys, so a membership test costs no rescan
     */
    protected function getActiveOfferIdSet(): array
    {
        if ($this->arActiveOfferIdSetMemo === null) {
            $this->arActiveOfferIdSetMemo = array_flip($this->getActiveOfferIdList());
        }

        return $this->arActiveOfferIdSetMemo;
    }

    /**
     * @return array every active offer id
     */
    protected function getActiveOfferIdList(): array
    {
        if ($this->arActiveOfferIdListMemo === null) {
            $this->arActiveOfferIdListMemo = (array) OfferListStore::instance()->active->get();
        }

        return $this->arActiveOfferIdListMemo;
    }
}
