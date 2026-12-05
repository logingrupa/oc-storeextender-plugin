<?php

declare(strict_types=1);

namespace Logingrupa\StoreExtender\Classes\Helper;

/**
 * Rewrites Order::$property directly on raw model attributes.
 * Lovata's SetPropertyAttributeTrait merges on assignment, so assigning an array
 * can never remove a key from the stored JSON snapshot.
 */
final class OrderPropertyWriter
{
    /**
     * @param  object  $obOrder  Order model (or test double exposing getAttributes/setRawAttributes)
     * @param  array<string, mixed>  $arProperty
     */
    public static function rewrite(object $obOrder, array $arProperty): void
    {
        $arAttributeList = $obOrder->getAttributes();
        $arAttributeList['property'] = json_encode(
            $arProperty,
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );
        $obOrder->setRawAttributes($arAttributeList);
    }
}
