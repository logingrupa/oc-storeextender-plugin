<?php

declare(strict_types=1);

namespace Logingrupa\StoreExtender\Classes\Color;

/**
 * Resolves and normalizes offer shade codes across color-map data and Shopaholic Offer.variation.
 */
final class OfferShadeResolver
{
    public static function normalize(mixed $mRaw): ?string
    {
        if (!is_string($mRaw) && !is_int($mRaw)) {
            return null;
        }

        $sClean = ltrim(trim((string) $mRaw), '#');

        return $sClean !== '' ? $sClean : null;
    }

    public static function resolve(mixed $mMappedShadeCode, mixed $mVariation): ?string
    {
        return self::normalize($mMappedShadeCode) ?? self::normalize($mVariation);
    }

    public static function matchKey(mixed $mRaw): string
    {
        $sNormalized = self::normalize($mRaw);

        return $sNormalized !== null ? strtolower($sNormalized) : '';
    }
}
