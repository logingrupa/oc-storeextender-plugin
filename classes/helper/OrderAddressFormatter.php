<?php declare(strict_types=1);

namespace Logingrupa\StoreExtender\Classes\Helper;

/**
 * Shared order address sanitizer & deduplicator used by both Order Complete
 * (partials/order/order-complete/info-cards.htm) and Proforma Invoice
 * (ProformaInvoiceData).
 */
class OrderAddressFormatter
{
    private const FREE_DELIVERY_SUFFIXES = ['- BEZMAKSAS', '- NEMOKAMAI'];

    private const PLACEHOLDER_VALUES = ['undefined', 'nan', 'null'];

    /**
     * Ordered, sanitized, deduplicated shipping address segments.
     *
     * @param  array<string, mixed>  $arProperty
     * @return array<int, string>
     */
    public static function shippingLines(array $arProperty): array
    {
        $sAddress2 = self::cleanProp($arProperty, 'shipping_address2');
        if ($sAddress2 !== '') {
            $sAddress2 = str_replace(self::FREE_DELIVERY_SUFFIXES, ' ', $sAddress2);
            // Word-bounded and case-sensitive so place names like "Nantes", "Nansens",
            // "Finanšu", or "Punane" are never corrupted by stripping "NaN".
            $sAddress2 = (string) preg_replace('/\b(?:undefined|NaN)\b/', ' ', $sAddress2);
            $sAddress2 = trim((string) preg_replace('/\s+/', ' ', $sAddress2));
        }

        $arSeedParts = [];
        if ($sAddress2 !== '') {
            $arSeedParts[] = $sAddress2;
        } else {
            // PostNord service point fields duplicate shipping_address2 when present;
            // only fall back to them if shipping_address2 is empty.
            foreach (['postnord_service_point_name', 'postnord_service_point_address'] as $sPostNordField) {
                $sVal = self::cleanProp($arProperty, $sPostNordField);
                if ($sVal !== '') {
                    $arSeedParts[] = $sVal;
                }
            }
        }

        foreach (['shipping_address1', 'shipping_city', 'shipping_state', 'shipping_postcode', 'shipping_country'] as $sField) {
            $sVal = self::cleanProp($arProperty, $sField);
            if ($sVal !== '') {
                $arSeedParts[] = $sVal;
            }
        }

        return self::dedupeParts($arSeedParts);
    }

    /**
     * Single-line sanitized shipping address for compact document blocks.
     *
     * @param  array<string, mixed>  $arProperty
     * @return string
     */
    public static function formatShipping(array $arProperty): string
    {
        return implode(', ', self::shippingLines($arProperty));
    }

    /**
     * Single-line buyer billing address from billing_* fields, falling back to legal_address.
     *
     * @param  array<string, mixed>  $arProperty
     * @return string
     */
    public static function formatBilling(array $arProperty): string
    {
        $sLine1 = self::cleanProp($arProperty, 'billing_address1');
        if ($sLine1 === '') {
            $sLine1 = self::cleanProp($arProperty, 'legal_address');
        }

        $arParts = array_filter([
            $sLine1,
            self::cleanProp($arProperty, 'billing_address2'),
            self::cleanProp($arProperty, 'billing_city'),
            self::cleanProp($arProperty, 'billing_state'),
            self::cleanProp($arProperty, 'billing_postcode'),
            self::cleanProp($arProperty, 'billing_country'),
        ], static fn (string $sPart): bool => $sPart !== '');

        return implode(', ', self::dedupeParts($arParts));
    }

    /**
     * Read and clean a scalar property value, stripping standalone JS placeholder strings.
     *
     * @param  array<string, mixed>  $arProperty
     * @param  string  $sKey
     * @return string
     */
    public static function cleanProp(array $arProperty, string $sKey): string
    {
        $mValue = $arProperty[$sKey] ?? '';
        if (!is_scalar($mValue)) {
            return '';
        }

        $sText = trim((string) $mValue);
        if (in_array(strtolower($sText), self::PLACEHOLDER_VALUES, true)) {
            return '';
        }

        return $sText;
    }

    /**
     * Deduplicate address segments against earlier full segments and comma-separated tokens.
     *
     * @param  array<int, string>  $arParts
     * @return array<int, string>
     */
    protected static function dedupeParts(array $arParts): array
    {
        $arSeen = [];
        $arResult = [];

        foreach ($arParts as $sPart) {
            $sTrimmed = trim($sPart, " \t\n\r\0\x0B,");
            if ($sTrimmed === '') {
                continue;
            }

            $sLower = mb_strtolower($sTrimmed, 'UTF-8');
            if (isset($arSeen[$sLower])) {
                continue;
            }

            $arResult[] = $sTrimmed;
            $arSeen[$sLower] = true;

            foreach (explode(',', $sTrimmed) as $sSub) {
                $sCleanSub = mb_strtolower(trim($sSub), 'UTF-8');
                if ($sCleanSub !== '') {
                    $arSeen[$sCleanSub] = true;
                }
            }
        }

        return $arResult;
    }
}
