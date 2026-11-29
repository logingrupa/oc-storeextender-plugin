<?php declare(strict_types=1);

namespace Logingrupa\StoreExtender\Classes\Helper;

use Backend;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Logingrupa\StoreExtender\Classes\Event\Currency\WholeNumberPriceFormatter;
use Lovata\OrdersShopaholic\Classes\Item\OrderItem;
use Lovata\OrdersShopaholic\Models\Order;

/**
 * Prepares the view model for /proforma/:slug and /proforma/:slug/print.
 *
 * Pure array helpers carry seller-entity, buyer, currency, and line
 * reconciliation logic so they stay unit-testable without a database.
 */
class ProformaInvoiceData
{
    private const DUE_DAYS = 3;

    /**
     * Build the full proforma view model for a loaded OrderItem.
     *
     * @param  OrderItem  $obOrder
     * @return array<string, mixed>
     */
    public static function forOrder(OrderItem $obOrder): array
    {
        $obModel = $obOrder->getObject();
        if (!$obModel instanceof Order) {
            throw new \InvalidArgumentException('ProformaInvoiceData::forOrder() requires a loaded OrderItem');
        }

        $arProperty = is_array($obModel->property) ? $obModel->property : [];
        $sState = OrderPaymentState::forOrder($obModel);
        $sCurrencyCode = strtoupper(trim((string) $obOrder->currency_code));

        $obShippingType = $obOrder->shipping_type;
        $sShippingTypeName = ($obShippingType && !$obShippingType->isEmpty())
            ? trim((string) $obShippingType->name)
            : '';

        $obPaymentMethod = $obOrder->payment_method;
        $sPaymentMethodName = ($obPaymentMethod && !$obPaymentMethod->isEmpty())
            ? trim((string) $obPaymentMethod->name)
            : '';

        $arBuyer = self::resolveBuyer($arProperty, $sShippingTypeName);

        // Use the exact same entity predicate as BankTransferDetails::forOrder() so Seller
        // and Bank Transfer Details always describe the same legal entity.
        $bUseSecondaryEntity = BankTransferDetails::isLegalPerson($obModel);
        $arSeller = self::resolveSeller(
            self::readThemeSeller('print_invoice_'),
            self::readThemeSeller('secondary_print_invoice_'),
            $bUseSecondaryEntity
        );

        $arBankRows = BankTransferDetails::forOrder($obModel);

        $arRawPositions = [];
        $iIndex = 0;
        foreach ($obOrder->order_position as $obPosition) {
            $iIndex++;
            $obOffer = $obPosition->item;
            $sOfferName = ($obOffer && !$obOffer->isEmpty()) ? trim((string) $obOffer->name) : '';

            $arRawPositions[] = [
                'index' => $iIndex,
                'name' => $sOfferName,
                'code' => trim((string) $obPosition->code),
                'quantity' => (int) $obPosition->quantity,
                'price_value' => (float) $obPosition->price_value,
                'old_price_value' => (float) $obPosition->old_price_value,
                'line_total_value' => (float) $obPosition->price_data->price_value,
            ];
        }

        $arPricing = self::buildLinesAndTotals(
            $arRawPositions,
            (float) $obOrder->position_total_price_data->price_value,
            (float) $obOrder->shipping_price_data->price_value,
            (float) $obOrder->total_price_data->price_value,
            $sCurrencyCode,
            (string) Lang::get('logingrupa.storeextender::order_proforma.item_fallback')
        );

        if ($arPricing['reconciliation_warning'] !== '') {
            Log::warning(sprintf(
                'proforma: totals adjustment on order %s (%s): %s',
                (string) $obOrder->order_number,
                $sCurrencyCode ?: 'unknown',
                $arPricing['reconciliation_warning']
            ));
        }

        $sIssueDate = $obOrder->created_at ? $obOrder->created_at->format('d.m.Y') : '';
        $sDueDate = ($sState === OrderPaymentState::BANK && $obOrder->created_at)
            ? $obOrder->created_at->copy()->addDays(self::DUE_DAYS)->format('d.m.Y')
            : '';
        $sSiteHost = (string) (parse_url((string) Config::get('app.url'), PHP_URL_HOST) ?: '');

        return [
            'state' => $sState,
            'site_host' => $sSiteHost,
            'order_number' => (string) $obOrder->order_number,
            'issue_date' => $sIssueDate,
            'due_date' => $sDueDate,
            'printed_at' => now()->format('d.m.Y'),
            'payment_method' => $sPaymentMethodName,
            'currency_code' => $sCurrencyCode,
            'show_bank' => $sState === OrderPaymentState::BANK,
            'seller' => $arSeller,
            'buyer' => $arBuyer,
            'bank_rows' => $arBankRows,
            'lines' => $arPricing['lines'],
            'has_discount' => $arPricing['has_discount'],
            'totals' => $arPricing['totals'],
            'admin_url' => Backend::url('lovata/ordersshopaholic/orders/update/' . (int) $obOrder->id),
        ];
    }

    /**
     * Format a numeric amount in the order's own currency, never the viewer's session currency.
     *
     * @param  float  $fAmount
     * @param  string  $sCurrencyCode
     * @return string
     */
    public static function formatAmount(float $fAmount, string $sCurrencyCode): string
    {
        $sNormalizedCode = strtoupper(trim($sCurrencyCode));
        if ($sNormalizedCode !== '' && WholeNumberCurrencyConfig::isWholeNumberCurrency($sNormalizedCode)) {
            $fWhole = round($fAmount, 0);
            if (abs($fWhole) < 0.5) {
                $fWhole = 0.0;
            }

            return WholeNumberPriceFormatter::formatForCurrency($fWhole, $sNormalizedCode);
        }

        $fRounded = round($fAmount, 2);
        if (abs($fRounded) < 0.005) {
            $fRounded = 0.0;
        }

        return number_format($fRounded, 2, '.', '');
    }

    /**
     * Format a display amount with ISO currency code appended when known.
     *
     * @param  float  $fAmount
     * @param  string  $sCurrencyCode
     * @return string
     */
    public static function formatAmountWithCurrency(float $fAmount, string $sCurrencyCode): string
    {
        $sFormatted = self::formatAmount($fAmount, $sCurrencyCode);
        $sCode = strtoupper(trim($sCurrencyCode));

        return $sCode !== '' ? $sFormatted . ' ' . $sCode : $sFormatted;
    }

    /**
     * Select seller identity all-or-nothing by legal entity so fields never mix across companies.
     *
     * @param  array<string, string>  $arPrimary
     * @param  array<string, string>  $arSecondary
     * @param  bool  $bUseSecondary
     * @return array<string, string>
     */
    public static function resolveSeller(array $arPrimary, array $arSecondary, bool $bUseSecondary): array
    {
        $arChosen = ($bUseSecondary && trim((string) ($arSecondary['name'] ?? '')) !== '')
            ? $arSecondary
            : $arPrimary;

        return [
            'name' => trim((string) ($arChosen['name'] ?? '')),
            'reg_number' => trim((string) ($arChosen['reg_number'] ?? '')),
            'vat_number' => trim((string) ($arChosen['vat_number'] ?? '')),
            'address' => trim((string) ($arChosen['address'] ?? '')),
            'bank_swift' => trim((string) ($arChosen['bank_swift'] ?? '')),
            'bank_account' => trim((string) ($arChosen['bank_account'] ?? '')),
        ];
    }

    /**
     * Extract buyer B2B identity, billing address, contact and sanitized delivery details.
     *
     * @param  array<string, mixed>  $arProperty
     * @param  string  $sShippingTypeName
     * @return array<string, mixed>
     */
    public static function resolveBuyer(array $arProperty, string $sShippingTypeName): array
    {
        $sCompanyName = OrderAddressFormatter::cleanProp($arProperty, 'company_name');
        $sRegNumber = OrderAddressFormatter::cleanProp($arProperty, 'registration_number');
        $sVatId = OrderAddressFormatter::cleanProp($arProperty, 'VAT_ID');
        $sBankName = OrderAddressFormatter::cleanProp($arProperty, 'bank_name');
        $sBankAccount = OrderAddressFormatter::cleanProp($arProperty, 'bank_account');

        $bIsLegalPerson = OrderAddressFormatter::cleanProp($arProperty, 'account_type') === BankTransferDetails::LEGAL_PERSON
            || $sCompanyName !== ''
            || $sRegNumber !== ''
            || $sVatId !== '';

        $sFirstName = OrderAddressFormatter::cleanProp($arProperty, 'name');
        $sLastName = OrderAddressFormatter::cleanProp($arProperty, 'last_name');
        $sContactName = trim($sFirstName . ' ' . $sLastName);

        return [
            'is_legal_person' => $bIsLegalPerson,
            'company_name' => $sCompanyName,
            'registration_number' => $sRegNumber,
            'vat_id' => $sVatId,
            'bank_name' => $sBankName,
            'bank_account' => $sBankAccount,
            'contact_name' => $sContactName,
            'email' => OrderAddressFormatter::cleanProp($arProperty, 'email'),
            'phone' => OrderAddressFormatter::cleanProp($arProperty, 'phone'),
            'billing_address' => OrderAddressFormatter::formatBilling($arProperty),
            'shipping_type' => trim($sShippingTypeName),
            'shipping_address' => OrderAddressFormatter::formatShipping($arProperty),
        ];
    }

    /**
     * Build formatted line items and reconciled totals strictly from float values.
     *
     * @param  array<int, array<string, mixed>>  $arRawPositions
     * @param  float  $fSubtotalValue
     * @param  float  $fShippingValue
     * @param  float  $fGrandTotalValue
     * @param  string  $sCurrencyCode
     * @param  string  $sItemFallbackPattern
     * @return array<string, mixed>
     */
    public static function buildLinesAndTotals(
        array $arRawPositions,
        float $fSubtotalValue,
        float $fShippingValue,
        float $fGrandTotalValue,
        string $sCurrencyCode,
        string $sItemFallbackPattern = 'Item #:index'
    ): array {
        $sNormalizedCurrency = strtoupper(trim($sCurrencyCode));
        $bIsWhole = $sNormalizedCurrency !== '' && WholeNumberCurrencyConfig::isWholeNumberCurrency($sNormalizedCurrency);
        $iPrecision = $bIsWhole ? 0 : 2;
        $fTolerance = $bIsWhole ? 0.5 : 0.009;

        $arLines = [];
        $bHasDiscount = false;
        $fLinesSumDisplayed = 0.0;

        foreach ($arRawPositions as $arRaw) {
            $iIndex = (int) ($arRaw['index'] ?? (count($arLines) + 1));
            $iQuantity = max(0, (int) ($arRaw['quantity'] ?? 0));
            $fPriceValue = (float) ($arRaw['price_value'] ?? 0.0);
            $fOldPriceValue = (float) ($arRaw['old_price_value'] ?? 0.0);
            $fLineTotalValue = (float) ($arRaw['line_total_value'] ?? 0.0);

            $fEffectiveUnit = $iQuantity > 0 ? ($fLineTotalValue / $iQuantity) : $fPriceValue;
            $fBaseUnit = ($fOldPriceValue > $fPriceValue) ? $fOldPriceValue : $fPriceValue;
            if ($fEffectiveUnit > $fBaseUnit) {
                $fBaseUnit = $fEffectiveUnit;
            }

            $iDiscountPercent = null;
            if ($iQuantity > 0 && $fBaseUnit > 0 && ($fBaseUnit - $fEffectiveUnit) > 0.004) {
                $iComputed = (int) round((1 - ($fEffectiveUnit / $fBaseUnit)) * 100);
                if ($iComputed > 0 && $iComputed <= 100) {
                    $iDiscountPercent = $iComputed;
                    $bHasDiscount = true;
                }
            }

            $sName = trim((string) ($arRaw['name'] ?? ''));
            $sCode = trim((string) ($arRaw['code'] ?? ''));
            if ($sName === '') {
                $sName = $sCode !== '' ? $sCode : str_replace(':index', (string) $iIndex, $sItemFallbackPattern);
            }

            $fRoundedLineTotal = round($fLineTotalValue, $iPrecision);
            $fLinesSumDisplayed += $fRoundedLineTotal;

            $arLines[] = [
                'index' => $iIndex,
                'name' => $sName,
                'code' => ($sCode !== '' && $sCode !== $sName) ? $sCode : '',
                'quantity' => $iQuantity,
                'unit_price' => self::formatAmount($iDiscountPercent !== null ? $fBaseUnit : $fEffectiveUnit, $sNormalizedCurrency),
                'discount_percent' => $iDiscountPercent,
                'line_total' => self::formatAmount($fLineTotalValue, $sNormalizedCurrency),
            ];
        }

        $fSubtotalDisplayed = round($fSubtotalValue, $iPrecision);
        $fShippingDisplayed = round($fShippingValue, $iPrecision);
        $fGrandTotalDisplayed = round($fGrandTotalValue, $iPrecision);

        $fMerchandiseAdjustment = round($fSubtotalDisplayed - $fLinesSumDisplayed, $iPrecision);
        $fOrderAdjustment = round($fGrandTotalDisplayed - ($fSubtotalDisplayed + $fShippingDisplayed), $iPrecision);

        $arWarnings = [];
        if (abs($fMerchandiseAdjustment) > $fTolerance) {
            $arWarnings[] = sprintf('merchandise_adj=%.2f', $fMerchandiseAdjustment);
        } else {
            $fMerchandiseAdjustment = 0.0;
        }
        if (abs($fOrderAdjustment) > $fTolerance) {
            $arWarnings[] = sprintf('order_adj=%.2f', $fOrderAdjustment);
        } else {
            $fOrderAdjustment = 0.0;
        }

        $fDisplayedSubtotal = $fMerchandiseAdjustment !== 0.0 ? $fLinesSumDisplayed : $fSubtotalDisplayed;

        return [
            'lines' => $arLines,
            'has_discount' => $bHasDiscount,
            'reconciliation_warning' => implode(', ', $arWarnings),
            'totals' => [
                'subtotal' => self::formatAmountWithCurrency($fDisplayedSubtotal, $sNormalizedCurrency),
                'merchandise_adjustment' => $fMerchandiseAdjustment !== 0.0
                    ? self::formatSignedAmountWithCurrency($fMerchandiseAdjustment, $sNormalizedCurrency)
                    : '',
                'shipping' => self::formatAmountWithCurrency($fShippingDisplayed, $sNormalizedCurrency),
                'shipping_is_free' => $fShippingDisplayed <= 0.0,
                'order_adjustment' => $fOrderAdjustment !== 0.0
                    ? self::formatSignedAmountWithCurrency($fOrderAdjustment, $sNormalizedCurrency)
                    : '',
                'grand_total' => self::formatAmountWithCurrency($fGrandTotalDisplayed, $sNormalizedCurrency),
            ],
        ];
    }

    /**
     * @param  string  $sPrefix
     * @return array<string, string>
     */
    protected static function readThemeSeller(string $sPrefix): array
    {
        return [
            'name' => (string) ThemeVariable::get($sPrefix . 'seller'),
            'reg_number' => (string) ThemeVariable::get($sPrefix . 'reg_number'),
            'vat_number' => (string) ThemeVariable::get($sPrefix . 'vat_number'),
            'address' => (string) ThemeVariable::get($sPrefix . 'legal_address'),
            'bank_swift' => (string) ThemeVariable::get($sPrefix . 'bank_swift'),
            'bank_account' => (string) ThemeVariable::get($sPrefix . 'bank_accont'),
        ];
    }

    /**
     * @param  float  $fAmount
     * @param  string  $sCurrencyCode
     * @return string
     */
    protected static function formatSignedAmountWithCurrency(float $fAmount, string $sCurrencyCode): string
    {
        $sSign = $fAmount < 0 ? '-' : '+';

        return $sSign . self::formatAmountWithCurrency(abs($fAmount), $sCurrencyCode);
    }
}
