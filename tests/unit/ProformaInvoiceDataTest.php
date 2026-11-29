<?php declare(strict_types=1);

use Logingrupa\StoreExtender\Classes\Helper\OrderAddressFormatter;
use Logingrupa\StoreExtender\Classes\Helper\ProformaInvoiceData;
use PHPUnit\Framework\TestCase;

class ProformaInvoiceDataTest extends TestCase
{
    public function testSellerEntitySwitchIsAllOrNothing()
    {
        $arPrimary = [
            'name' => 'PROMINENCE SIA',
            'reg_number' => '40103186559',
            'vat_number' => 'LV40103186559',
            'address' => 'Mālkalnes pr. 27-48, Ogre',
            'bank_swift' => 'Luminor Bank AS',
            'bank_account' => 'LV78NDEA0000082814159',
        ];
        $arSecondary = [
            'name' => 'Vīzija L SIA',
            'reg_number' => '40103590026',
            'vat_number' => '',
            'address' => 'Rīga',
            'bank_swift' => 'Swedbank AS',
            'bank_account' => 'LV00HABA0000000000000',
        ];

        $arLegal = ProformaInvoiceData::resolveSeller($arPrimary, $arSecondary, true);
        $this->assertSame('Vīzija L SIA', $arLegal['name']);
        $this->assertSame('40103590026', $arLegal['reg_number']);
        // Must NOT leak primary entity's VAT number onto the secondary entity
        $this->assertSame('', $arLegal['vat_number']);

        // When secondary entity is unset (e.g. .lt/.no), fall back to primary as a whole
        $arEmptySecondary = ['name' => '', 'reg_number' => '', 'vat_number' => '', 'address' => '', 'bank_swift' => '', 'bank_account' => ''];
        $arFallback = ProformaInvoiceData::resolveSeller($arPrimary, $arEmptySecondary, true);
        $this->assertSame('PROMINENCE SIA', $arFallback['name']);
        $this->assertSame('LV40103186559', $arFallback['vat_number']);

        // Private person always gets primary entity
        $arPrivate = ProformaInvoiceData::resolveSeller($arPrimary, $arSecondary, false);
        $this->assertSame('PROMINENCE SIA', $arPrivate['name']);
    }

    public function testBuyerExtractsB2bFieldsAndDeduplicatesAddresses()
    {
        $arBuyer = ProformaInvoiceData::resolveBuyer([
            'account_type' => 'legal_person',
            'company_name' => 'Studio Forma SIA',
            'registration_number' => '40203319482',
            'VAT_ID' => 'LV40203319482',
            'bank_name' => 'Swedbank AS',
            'bank_account' => 'LV11HABA0551000000000',
            'billing_address1' => '',
            'legal_address' => 'Brīvības iela 112-4',
            'billing_city' => 'Rīga',
            'billing_postcode' => 'LV-1001',
            'billing_country' => 'Latvija',
            'name' => 'Laura',
            'last_name' => 'Bērziņa',
            'email' => 'laura@studioforma.lv',
            'phone' => '+37129114820',
            'shipping_address2' => 'undefined Omniva Rīga, TC Domina - BEZMAKSAS',
            'shipping_address1' => 'TC Domina',
            'shipping_city' => 'Rīga',
            'shipping_postcode' => 'NaN',
        ], 'Omniva');

        $this->assertTrue($arBuyer['is_legal_person']);
        $this->assertSame('Studio Forma SIA', $arBuyer['company_name']);
        $this->assertSame('40203319482', $arBuyer['registration_number']);
        $this->assertSame('LV40203319482', $arBuyer['vat_id']);
        $this->assertSame('Swedbank AS', $arBuyer['bank_name']);
        $this->assertSame('LV11HABA0551000000000', $arBuyer['bank_account']);
        $this->assertSame('Brīvības iela 112-4, Rīga, LV-1001, Latvija', $arBuyer['billing_address']);
        $this->assertSame('Laura Bērziņa', $arBuyer['contact_name']);
        $this->assertSame('Omniva Rīga, TC Domina, Rīga', $arBuyer['shipping_address']);
    }

    public function testFormattingFollowsOrderCurrencyNotSessionCurrency()
    {
        $this->assertSame('64.00', ProformaInvoiceData::formatAmount(64.0, 'EUR'));
        $this->assertSame('64.00 EUR', ProformaInvoiceData::formatAmountWithCurrency(64.0, 'EUR'));

        $this->assertSame('1 225,-', ProformaInvoiceData::formatAmount(1225.4, 'NOK'));
        $this->assertSame('1 225,- NOK', ProformaInvoiceData::formatAmountWithCurrency(1225.4, 'NOK'));
        $this->assertSame('0,-', ProformaInvoiceData::formatAmount(-0.1, 'nok'));

        // Missing currency never invents a symbol
        $this->assertSame('19.50', ProformaInvoiceData::formatAmountWithCurrency(19.5, ''));
    }

    public function testAddressFormatterPreservesValidStreetNamesAndAvoidsPostNordDuplication()
    {
        $this->assertSame(
            ['Fridtjof Nansens plass 4', 'Finanšu iela 3', 'Nantes', 'France'],
            OrderAddressFormatter::shippingLines([
                'shipping_address2' => 'Fridtjof Nansens plass 4',
                'shipping_address1' => 'Finanšu iela 3',
                'shipping_city' => 'Nantes',
                'shipping_country' => 'France',
            ])
        );

        $this->assertSame(
            ['Punane 46 (Automaat Tallinna Punane Selver)'],
            OrderAddressFormatter::shippingLines([
                'shipping_address2' => 'NaN Punane 46 (Automaat Tallinna Punane Selver) - BEZMAKSAS',
            ])
        );

        // When shipping_address2 is populated, PostNord fields must NOT duplicate it
        $this->assertSame(
            ['REFSNESALLEEN 66, MOSS, 1518, (PAKKEAUTOMAT KIWI REFSNES)', 'NO'],
            OrderAddressFormatter::shippingLines([
                'postnord_service_point_name' => 'PAKKEAUTOMAT KIWI REFSNES',
                'postnord_service_point_address' => 'REFSNESALLEEN 66, 1518 MOSS',
                'shipping_address2' => 'REFSNESALLEEN 66, MOSS, 1518, (PAKKEAUTOMAT KIWI REFSNES)',
                'shipping_country' => 'NO',
            ])
        );

        // When shipping_address2 is empty, fall back to PostNord fields
        $this->assertSame(
            ['PAKKEAUTOMAT KIWI REFSNES', 'REFSNESALLEEN 66, 1518 MOSS'],
            OrderAddressFormatter::shippingLines([
                'postnord_service_point_name' => 'PAKKEAUTOMAT KIWI REFSNES',
                'postnord_service_point_address' => 'REFSNESALLEEN 66, 1518 MOSS',
                'shipping_address2' => '',
            ])
        );
    }

    public function testFullDiscountedGiftItemShows100PercentAndLowercaseNokReconciles()
    {
        $arFreeGift = ProformaInvoiceData::buildLinesAndTotals(
            [
                [
                    'index' => 1,
                    'name' => 'Promo Gift',
                    'code' => 'GIFT-1',
                    'quantity' => 1,
                    'price_value' => 20.00,
                    'old_price_value' => 20.00,
                    'line_total_value' => 0.00,
                ],
            ],
            0.0,
            0.0,
            0.0,
            'EUR'
        );

        $this->assertTrue($arFreeGift['has_discount']);
        $this->assertSame(100, $arFreeGift['lines'][0]['discount_percent']);
        $this->assertSame('20.00', $arFreeGift['lines'][0]['unit_price']);
        $this->assertSame('0.00', $arFreeGift['lines'][0]['line_total']);

        $arNok = ProformaInvoiceData::buildLinesAndTotals(
            [
                [
                    'index' => 1,
                    'name' => 'Base Gel',
                    'code' => 'BG-1',
                    'quantity' => 1,
                    'price_value' => 225.0,
                    'old_price_value' => 0.0,
                    'line_total_value' => 225.0,
                ],
            ],
            225.0,
            0.0,
            225.0,
            'nok'
        );
        $this->assertSame('225,- NOK', $arNok['totals']['grand_total']);
        $this->assertSame('', $arNok['totals']['merchandise_adjustment']);
    }

    public function testLinesAndTotalsHandleDiscountsFallbacksAndReconciliation()
    {
        $arResult = ProformaInvoiceData::buildLinesAndTotals(
            [
                [
                    'index' => 1,
                    'name' => 'NAI_S Fiber Base Clear 15ml',
                    'code' => 'NS-FB-015',
                    'quantity' => 2,
                    'price_value' => 14.50,
                    'old_price_value' => 0.0,
                    'line_total_value' => 26.10, // 10% promo discount
                ],
                [
                    'index' => 2,
                    'name' => '',
                    'code' => 'LEGACY-SKU',
                    'quantity' => 1,
                    'price_value' => 10.00,
                    'old_price_value' => 8.00, // corrupted old_price below unit price must NOT produce negative discount
                    'line_total_value' => 10.00,
                ],
                [
                    'index' => 3,
                    'name' => '',
                    'code' => '',
                    'quantity' => 0, // zero-quantity safety guard
                    'price_value' => 0.00,
                    'old_price_value' => 0.00,
                    'line_total_value' => 0.00,
                ],
            ],
            31.10, // -5.00 merchandise order-level discount
            3.90,
            35.00,
            'EUR',
            'Item #:index'
        );

        $this->assertTrue($arResult['has_discount']);
        $this->assertSame(10, $arResult['lines'][0]['discount_percent']);
        $this->assertSame('26.10', $arResult['lines'][0]['line_total']);
        $this->assertSame('NS-FB-015', $arResult['lines'][0]['code']);

        // Second row falls back to SKU and suppresses duplicate code line + negative discount
        $this->assertSame('LEGACY-SKU', $arResult['lines'][1]['name']);
        $this->assertSame('', $arResult['lines'][1]['code']);
        $this->assertNull($arResult['lines'][1]['discount_percent']);

        // Third row falls back to Item #3 when offer & code are missing
        $this->assertSame('Item #3', $arResult['lines'][2]['name']);

        // Reconciled two-stage totals: 36.10 (sum of lines) - 5.00 + 3.90 = 35.00
        $this->assertSame('36.10 EUR', $arResult['totals']['subtotal']);
        $this->assertSame('-5.00 EUR', $arResult['totals']['merchandise_adjustment']);
        $this->assertSame('3.90 EUR', $arResult['totals']['shipping']);
        $this->assertFalse($arResult['totals']['shipping_is_free']);
        $this->assertSame('', $arResult['totals']['order_adjustment']);
        $this->assertSame('35.00 EUR', $arResult['totals']['grand_total']);
    }

    public function testLinesHideDiscountColumnWhenNoLineHasDiscount()
    {
        $arResult = ProformaInvoiceData::buildLinesAndTotals(
            [
                [
                    'index' => 1,
                    'name' => 'Gel Polish',
                    'code' => 'GP-01',
                    'quantity' => 1,
                    'price_value' => 12.00,
                    'old_price_value' => 12.00,
                    'line_total_value' => 12.00,
                ],
            ],
            12.00,
            0.0,
            12.00,
            'EUR'
        );

        $this->assertFalse($arResult['has_discount']);
        $this->assertTrue($arResult['totals']['shipping_is_free']);
        $this->assertSame('', $arResult['totals']['merchandise_adjustment']);
        $this->assertSame('', $arResult['totals']['order_adjustment']);
    }
}
