<?php

declare(strict_types=1);

namespace Logingrupa\StoreExtender\Classes\Event\Order;

use Logingrupa\StoreExtender\Classes\Helper\OrderPropertyWriter;
use Lovata\OrdersShopaholic\Models\Order;

/**
 * Normalizes order.property.customer_comment and drops the key when blank.
 * Bound on Order::beforeSave so both checkout submits and backend form saves
 * (which post empty strings for untouched textareas) keep empty comments out.
 */
class OrderCustomerCommentHandler
{
    public const PROPERTY_KEY = 'customer_comment';

    public const MAX_LENGTH = 1000;

    public function subscribe(): void
    {
        Order::extend(function (Order $obOrder): void {
            $obOrder->bindEvent('model.beforeSave', function () use ($obOrder): void {
                $this->sanitizeComment($obOrder);
            });
        });
    }

    public static function normalize(mixed $mValue): ?string
    {
        if (!is_string($mValue)) {
            return null;
        }

        $sNormalized = str_replace(["\r\n", "\r"], "\n", $mValue);
        $sNormalized = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $sNormalized) ?? '';
        $sNormalized = trim($sNormalized);

        if ($sNormalized === '') {
            return null;
        }

        if (mb_strlen($sNormalized, 'UTF-8') > self::MAX_LENGTH) {
            $sNormalized = rtrim(mb_substr($sNormalized, 0, self::MAX_LENGTH, 'UTF-8'));
        }

        return $sNormalized === '' ? null : $sNormalized;
    }

    protected function sanitizeComment(Order $obOrder): void
    {
        $arProperty = $obOrder->property;
        if (!is_array($arProperty) || !array_key_exists(self::PROPERTY_KEY, $arProperty)) {
            return;
        }

        $mRaw = $arProperty[self::PROPERTY_KEY];
        $sClean = self::normalize($mRaw);

        if ($sClean === null) {
            unset($arProperty[self::PROPERTY_KEY]);
            OrderPropertyWriter::rewrite($obOrder, $arProperty);

            return;
        }

        if ($mRaw === $sClean) {
            return;
        }

        $arProperty[self::PROPERTY_KEY] = $sClean;
        OrderPropertyWriter::rewrite($obOrder, $arProperty);
    }
}
