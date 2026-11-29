<?php namespace Logingrupa\StoreExtender\Classes\Color;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Logingrupa\StoreExtender\Models\ColorFamilyMeta;

/**
 * Class ColorFamilyMatcher
 *
 * The family term index behind the search sheet's pill row. Terms per
 * family: every localized display name, every per-locale synonym and the
 * current PropertyValue base value for the family slug (covers admin-edited
 * names), each stored both raw lowercase and normalized with mb_strtolower
 * + Str::ascii ('sarkanā' beside 'sarkana', 'красный' beside 'krasnyj').
 * The vocabulary ships to the theme as data-terms, where the client-side
 * pill filter matches it per keystroke - the server no longer matches
 * queries itself.
 *
 * Read on storefront renders, so the term index is memoized per request AND
 * kept in Laravel Cache under a fixed key. FamilyPropertySync calls
 * forgetIndex() after it rewrites the meta rows, so a warm render costs no
 * query at all; the TTL is the backstop for a write that bypasses the sync.
 * Missing or empty table = no families (fail-safe inactive), never an error.
 *
 * @package Logingrupa\StoreExtender\Classes\Color
 */
class ColorFamilyMatcher
{
    /** Part of the cache key: bump whenever buildIndex()'s output shape
     * changes, or a deploy would serve the old shape for CACHE_TTL_SECONDS */
    const INDEX_VERSION = 4;

    const CACHE_TTL_SECONDS = 3600;
    const CACHE_KEY_PREFIX = 'storeextender.color_family_matcher.index.';

    const LOCALE_DEFAULT = 'lv';

    /** Locale tried before LOCALE_DEFAULT when the active locale has no
     * name - a locale outside the export (nb-no on the .no store) reads
     * better in English than in Latvian */
    const LOCALE_NAME_FALLBACK = 'en';

    /** @var array|null per-request memo of the built term index */
    protected static $arIndexMemo = null;

    /**
     * Every synced family, resolved for one locale - the source of the
     * search sheet's all-family pill row. Fail-safe: no meta rows = empty
     * list.
     *
     * @param string $sLocale
     * @return array ['<valueSlug>' => ['name' => string, 'hex' => string|null, 'terms' => array]]
     */
    public function families(string $sLocale = self::LOCALE_DEFAULT): array
    {
        return static::resolveEntries($this->getIndex(), $sLocale);
    }

    /**
     * Collapse raw index entries to display data for one locale: requested
     * locale name, else English, else the default locale, else the raw
     * family name. The full term list rides along for the storefront's
     * client-side pill filter (per-keystroke, no round trip). The raw family
     * name rides along as the theme-message key callers translate with.
     *
     * @param array  $arEntryList index entries keyed by value slug
     * @param string $sLocale
     * @return array ['<valueSlug>' => ['name' => string, 'family' => string, 'hex' => string|null, 'terms' => array, 'kind' => string, 'gradient' => array|null]]
     */
    public static function resolveEntries(array $arEntryList, string $sLocale): array
    {
        $arResult = [];
        foreach ($arEntryList as $sSlug => $arEntry) {
            $arNames = (array) ($arEntry['names'] ?? []);
            $sName = (string) ($arNames[$sLocale] ?? '');
            if ($sName === '') {
                $sName = (string) ($arNames[self::LOCALE_NAME_FALLBACK] ?? '');
            }
            if ($sName === '') {
                $sName = (string) ($arNames[self::LOCALE_DEFAULT] ?? '');
            }
            if ($sName === '') {
                $sName = (string) ($arEntry['family'] ?? '');
            }

            $arResult[$sSlug] = [
                'name'     => $sName,
                'family'   => (string) ($arEntry['family'] ?? ''),
                'hex'      => $arEntry['hex'] ?? null,
                'terms'    => (array) ($arEntry['terms'] ?? []),
                'kind'     => (string) ($arEntry['kind'] ?? ColorFamilyMeta::KIND_COLOR),
                'gradient' => $arEntry['gradient'] ?? null,
            ];
        }

        return $arResult;
    }

    /**
     * Kind, display position, swatch hex and gradient of every family, keyed
     * by the family name offers.json reports. Position is the index order,
     * the families.json export order.
     *
     * @return array ['<familyName>' => ['kind' => string, 'iPosition' => int, 'hex' => string|null, 'gradient' => array|null]]
     */
    public function metaByFamilyName(): array
    {
        $arMetaByName = [];
        $iPosition = 0;
        foreach ($this->getIndex() as $arEntry) {
            $arMetaByName[(string) ($arEntry['family'] ?? '')] = [
                'kind'      => (string) ($arEntry['kind'] ?? ColorFamilyMeta::KIND_COLOR),
                'iPosition' => $iPosition++,
                'hex'       => $arEntry['hex'] ?? null,
                'gradient'  => $arEntry['gradient'] ?? null,
            ];
        }

        return $arMetaByName;
    }

    /**
     * @param string $sSlug family value slug (?color=)
     * @return bool true only when the slug has a synced meta row of kind color
     */
    public function isColorSlug(string $sSlug): bool
    {
        $arIndex = $this->getIndex();

        return isset($arIndex[$sSlug]) && ($arIndex[$sSlug]['kind'] ?? '') === ColorFamilyMeta::KIND_COLOR;
    }

    /**
     * Resolves a canonical family name, value slug, or multilingual synonym
     * (e.g. "emerald", "zaļa", "зеленый") into matching canonical family names.
     * Falls back to the lowercased input when no synced meta matches.
     *
     * @return list<string>
     */
    public function resolveFamilies(string $sTerm): array
    {
        $sLower = mb_strtolower(trim($sTerm), 'UTF-8');
        if ($sLower === '') {
            return [];
        }

        $sNormalized = static::normalizeTerm($sLower);
        $arMatched = [];

        foreach ($this->getIndex() as $sSlug => $arEntry) {
            $sFamily = strtolower(trim((string) ($arEntry['family'] ?? '')));
            if ($sFamily === '') {
                continue;
            }

            $arTerms = (array) ($arEntry['terms'] ?? []);
            $bMatch = $sLower === $sFamily
                || $sLower === strtolower((string) $sSlug)
                || in_array($sLower, $arTerms, true)
                || ($sNormalized !== '' && in_array($sNormalized, $arTerms, true));

            if ($bMatch) {
                $arMatched[$sFamily] = true;
            }
        }

        if ($arMatched !== []) {
            return array_keys($arMatched);
        }

        return [$sLower];
    }

    /**
     * Normalize a term onto one lowercase ASCII alphabet: 'Sarkanā' and
     * 'sarkana' converge, 'красный' becomes 'krasnyj'. Punctuation
     * collapses to spaces so it cannot defeat a whole-word comparison.
     * buildIndex() stores this form beside the raw lowercase one, so a
     * Latin query in the client-side pill filter meets Cyrillic vocabulary.
     *
     * @param string $sTerm
     * @return string
     */
    public static function normalizeTerm(string $sTerm): string
    {
        $sTerm = mb_strtolower($sTerm);
        // Str::ascii renders 'й' as 'i' ('krasnyi'), but a user typing the
        // transliteration writes 'j' ('krasnyj') - map it first so both meet
        $sTerm = str_replace('й', 'j', $sTerm);
        $sTerm = Str::ascii($sTerm);
        $sTerm = preg_replace('/[^a-z0-9]+/', ' ', $sTerm);

        return trim((string) $sTerm);
    }

    /**
     * The term index, memoized per request and cached against
     * INDEX_VERSION.
     *
     * @return array
     */
    protected function getIndex(): array
    {
        if (static::$arIndexMemo !== null) {
            return static::$arIndexMemo;
        }

        static::$arIndexMemo = (array) Cache::remember(
            static::getCacheKey(),
            self::CACHE_TTL_SECONDS,
            function () {
                // pre-migration boot: the matcher is simply inactive
                if (!Schema::hasTable((new ColorFamilyMeta)->getTable())) {
                    return [];
                }

                return $this->buildIndex();
            }
        );

        return static::$arIndexMemo;
    }

    /**
     * Cache key of the built index.
     *
     * @return string
     */
    protected static function getCacheKey(): string
    {
        return self::CACHE_KEY_PREFIX.'v'.self::INDEX_VERSION;
    }

    /**
     * Drop the index, memo and cache. FamilyPropertySync calls this after
     * rewriting the meta rows - the mass delete of dropped slugs bypasses
     * model events, so no model handler can carry this.
     *
     * @return void
     */
    public static function forgetIndex(): void
    {
        static::$arIndexMemo = null;
        Cache::forget(static::getCacheKey());
    }

    /**
     * Build the term index from ColorFamilyMeta + the current PropertyValue
     * base values. Index order follows sort_order - the families.json export
     * position the sync persists - so pills and chips render in the order
     * the color-lab decided; NULL positions (pre-migration data) and a
     * missing column fall back to id order, the pre-contract behavior.
     *
     * @return array ['<valueSlug>' => ['terms' => array, 'names' => array, 'family' => string, 'hex' => string|null, 'kind' => string, 'gradient' => array|null]]
     */
    protected function buildIndex(): array
    {
        $obMetaQuery = ColorFamilyMeta::query();
        if (Schema::hasColumn((new ColorFamilyMeta)->getTable(), 'sort_order')) {
            $obMetaQuery->orderByRaw('sort_order IS NULL')->orderBy('sort_order')->orderBy('id');
        }
        $obMetaList = $obMetaQuery->get();
        if ($obMetaList->isEmpty()) {
            return [];
        }

        $arBaseValueBySlug = $this->getBaseValueBySlug($obMetaList->pluck('value_slug')->all());

        $arIndex = [];
        foreach ($obMetaList as $obMeta) {
            $arRawTermList = [];
            foreach ((array) $obMeta->names as $sName) {
                $arRawTermList[] = $sName;
            }
            foreach ((array) $obMeta->synonyms as $arLocaleSynonymList) {
                foreach ((array) $arLocaleSynonymList as $sSynonym) {
                    $arRawTermList[] = $sSynonym;
                }
            }
            if (isset($arBaseValueBySlug[$obMeta->value_slug])) {
                $arRawTermList[] = $arBaseValueBySlug[$obMeta->value_slug];
            }

            $arTermList = [];
            foreach ($arRawTermList as $sTerm) {
                if (!is_string($sTerm)) {
                    continue;
                }
                // the raw lowercase form keeps the original alphabet for the
                // storefront's client-side pill filter (a Cyrillic query must
                // meet 'красный' - JS cannot transliterate); the normalized
                // form lets a Latin query meet the same vocabulary
                $sRawLowercase = mb_strtolower($sTerm);
                if ($sRawLowercase !== '') {
                    $arTermList[$sRawLowercase] = true;
                }
                $sNormalized = static::normalizeTerm($sTerm);
                if ($sNormalized !== '') {
                    $arTermList[$sNormalized] = true;
                }
            }
            if (empty($arTermList)) {
                continue;
            }

            $arIndex[$obMeta->value_slug] = [
                'terms'    => array_keys($arTermList),
                'names'    => (array) $obMeta->names,
                'family'   => $obMeta->family,
                'hex'      => $obMeta->hex,
                'kind'     => $obMeta->kind ?: ColorFamilyMeta::KIND_COLOR,
                'gradient' => is_array($obMeta->gradient) && !empty($obMeta->gradient) ? $obMeta->gradient : null,
            ];
        }

        return $arIndex;
    }

    /**
     * Current PropertyValue base value per family slug, so an admin-edited
     * display name keeps matching. Optional term source: skipped silently
     * when PropertiesShopaholic is absent or not migrated.
     *
     * @param array $arSlugList
     * @return array ['<valueSlug>' => string]
     */
    protected function getBaseValueBySlug(array $arSlugList): array
    {
        if (!class_exists(\Lovata\PropertiesShopaholic\Models\PropertyValue::class)) {
            return [];
        }
        if (!Schema::hasTable('lovata_properties_shopaholic_values')) {
            return [];
        }

        try {
            return \Lovata\PropertiesShopaholic\Models\PropertyValue::query()
                ->whereIn('slug', $arSlugList)
                ->pluck('value', 'slug')
                ->all();
        } catch (\Throwable $obException) {
            // boundary fail-safe: a search-sheet open must never 500 over an
            // optional term source
            return [];
        }
    }
}
