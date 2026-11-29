<?php

declare(strict_types=1);

namespace Logingrupa\StoreExtender\Classes\Event\AgentCommerce;

use Logingrupa\StoreExtender\Classes\Helper\PlainText;
use Lovata\Shopaholic\Models\Product;
use October\Rain\Support\Facades\Markdown;
use Throwable;

/**
 * String-event bridge exposing localized usage instructions (`how_to`),
 * normalized YouTube `video_urls`, `warning`, and `ingredients` on
 * AgentCommerce single-product detail reads (`$sView === 'detail'`) only.
 * Fails closed (`[]`) on `search` views or legacy 4-argument dispatches.
 */
class ProductContentBridge
{
    private const YOUTUBE_ID_PATTERN = '/\A([A-Za-z0-9_-]{11})(?:[&?#]\S*)?\z/';

    private const YOUTUBE_WATCH_URL_PATTERN = '/\Ahttps?:\/\/(?:www\.|m\.)?youtube\.com\/watch\?(?:[^#\s]*&)?v=([A-Za-z0-9_-]{11})(?:[&#][^\s]*)?\z/i';

    private const YOUTUBE_PATH_URL_PATTERN = '/\Ahttps?:\/\/(?:www\.|m\.)?youtube\.com\/(?:embed|shorts|live)\/([A-Za-z0-9_-]{11})(?:[\/?#][^\s]*)?\z/i';

    private const YOUTU_BE_URL_PATTERN = '/\Ahttps?:\/\/youtu\.be\/([A-Za-z0-9_-]{11})(?:[\/?#][^\s]*)?\z/i';

    /**
     * @param  mixed  $obEvent  untyped: October passes PriorityDispatcher
     */
    public function subscribe($obEvent): void
    {
        $obEvent->listen('agentcommerce.product.extendPayload', function (
            $arPayload,
            $obProduct,
            $obPrincipal = null,
            $obPricing = null,
            $sView = null
        ): array {
            if ($sView !== 'detail' || !$obProduct instanceof Product) {
                return [];
            }

            return $this->extractDetailContent($obProduct);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function extractDetailContent(Product $obProduct): array
    {
        $arExtra = [];

        $sHowTo = PlainText::fromHtml((string) ($obProduct->getAttribute('how_to') ?? ''));
        if ($sHowTo !== '') {
            $arExtra['how_to'] = $sHowTo;
        }

        $arVideoUrls = self::parseVideoUrls((string) ($obProduct->getAttribute('video_link') ?? ''));
        if ($arVideoUrls !== []) {
            $arExtra['video_urls'] = $arVideoUrls;
        }

        $sWarning = self::cleanMarkdown((string) ($obProduct->getAttribute('warning') ?? ''));
        if ($sWarning !== '') {
            $arExtra['warning'] = $sWarning;
        }

        $sIngredients = PlainText::fromHtml((string) ($obProduct->getAttribute('ingredients') ?? ''));
        if ($sIngredients !== '') {
            $arExtra['ingredients'] = $sIngredients;
        }

        return $arExtra;
    }

    /**
     * Parses product `video_link` values (single IDs, comma/newline/space-separated IDs,
     * `&t=...` suffixed IDs, or full YouTube URLs) while rejecting prose sentences that
     * happen to contain 11-letter words.
     *
     * @return list<string>
     */
    public static function parseVideoUrls(string $sRaw): array
    {
        $sTrimmed = trim($sRaw);
        if ($sTrimmed === '') {
            return [];
        }

        $arSegments = preg_split('/[\r\n,]+/', $sTrimmed);
        if (!is_array($arSegments)) {
            return [];
        }

        $arUrls = [];
        $arSeen = [];
        foreach ($arSegments as $sSegment) {
            foreach (self::extractSegmentVideoIds($sSegment) as $sVideoId) {
                if (!isset($arSeen[$sVideoId])) {
                    $arSeen[$sVideoId] = true;
                    $arUrls[] = 'https://www.youtube.com/watch?v=' . $sVideoId;
                }
            }
        }

        return $arUrls;
    }

    /**
     * All-or-nothing bare-ID rule per comma/newline segment: if every whitespace-separated
     * token in the segment is a valid YouTube ID or URL, accept all of them; otherwise
     * reject bare IDs from that prose segment and keep only explicit full YouTube URLs.
     *
     * @return list<string>
     */
    private static function extractSegmentVideoIds(string $sSegment): array
    {
        $sClean = trim($sSegment);
        if ($sClean === '') {
            return [];
        }

        $arTokens = preg_split('/\s+/', $sClean);
        if (!is_array($arTokens) || $arTokens === []) {
            return [];
        }

        $arAllIds = [];
        $arExplicitUrlIds = [];
        $bAllValid = true;

        foreach ($arTokens as $sToken) {
            $sUrlId = self::extractIdFromUrl($sToken);
            if ($sUrlId !== null) {
                $arAllIds[] = $sUrlId;
                $arExplicitUrlIds[] = $sUrlId;
                continue;
            }

            if (preg_match(self::YOUTUBE_ID_PATTERN, $sToken, $arMatches) === 1) {
                $arAllIds[] = $arMatches[1];
                continue;
            }

            $bAllValid = false;
        }

        return $bAllValid ? $arAllIds : $arExplicitUrlIds;
    }

    private static function extractIdFromUrl(string $sToken): ?string
    {
        foreach ([self::YOUTUBE_WATCH_URL_PATTERN, self::YOUTUBE_PATH_URL_PATTERN, self::YOUTU_BE_URL_PATTERN] as $sPattern) {
            if (preg_match($sPattern, $sToken, $arMatches) === 1) {
                return $arMatches[1];
            }
        }

        return null;
    }

    private static function cleanMarkdown(string $sRaw): string
    {
        $sTrimmed = trim($sRaw);
        if ($sTrimmed === '') {
            return '';
        }

        $sRendered = $sTrimmed;
        if (class_exists(Markdown::class) && Markdown::getFacadeRoot() !== null) {
            try {
                $sRendered = (string) Markdown::parse($sTrimmed);
            } catch (Throwable) {
                $sRendered = $sTrimmed;
            }
        }

        return PlainText::fromHtml($sRendered);
    }
}
