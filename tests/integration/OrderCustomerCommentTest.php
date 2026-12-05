<?php

declare(strict_types=1);

require_once __DIR__.'/../StoreExtenderPluginTestCase.php';
require_once __DIR__.'/../../updates/add_order_property_customer_comment.php';

use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Schema;
use Logingrupa\StoreExtender\Classes\Event\Order\OrderCustomerCommentHandler;
use Logingrupa\StoreExtender\Classes\Mail\OrderMailState;
use Logingrupa\StoreExtender\Plugin;
use Logingrupa\StoreExtender\Updates\AddOrderPropertyCustomerComment;
use Lovata\OrdersShopaholic\Models\Order;
use Lovata\OrdersShopaholic\Models\OrderProperty;
use Symfony\Component\Mime\Email;
use System\Classes\MailManager;

class OrderCustomerCommentTest extends StoreExtenderPluginTestCase
{
    protected $autoMigrate = false;

    public function setUp(): void
    {
        parent::setUp();

        Config::set('multisite.features.backend_mail_template', true);

        $obPlugin = new Plugin(App::make('app'));
        MailManager::instance()->registerMailTemplates($obPlugin->registerMailTemplates());
        MailManager::instance()->registerMailPartials($obPlugin->registerMailPartials());
    }

    public function testBeforeSaveDropsBlankWhitespaceAndNonStringCommentsAndKeepsSiblings(): void
    {
        foreach (['', "   \t\r\n  ", null, ['nested'], 123] as $mBlank) {
            $obOrder = new Order;
            $obOrder->property = [
                'email' => 'anna@example.com',
                'out_of_stock' => '0',
                'customer_comment' => $mBlank,
            ];

            $obOrder->fireEvent('model.beforeSave');

            $arProperty = $obOrder->property;
            $this->assertArrayNotHasKey('customer_comment', $arProperty);
            $this->assertSame('anna@example.com', $arProperty['email']);
            $this->assertSame('0', $arProperty['out_of_stock']);
            $this->assertStringNotContainsString('customer_comment', (string) ($obOrder->getAttributes()['property'] ?? ''));
        }
    }

    public function testBeforeSaveRemovesExistingCommentWhenAdminClearsFieldToEmptyString(): void
    {
        $obOrder = new Order;
        $obOrder->property = [
            'email' => 'anna@example.com',
            'customer_comment' => 'Peach oil please',
        ];
        $obOrder->fireEvent('model.beforeSave');
        $this->assertSame('Peach oil please', $obOrder->property['customer_comment']);

        // Simulates backend Form widget posting '' when an admin clears the textarea
        $obOrder->property = ['customer_comment' => ''];
        $obOrder->fireEvent('model.beforeSave');

        $this->assertArrayNotHasKey('customer_comment', $obOrder->property);
        $this->assertSame('anna@example.com', $obOrder->property['email']);
    }

    public function testBeforeSavePreservesZeroMultilineUnicodeAndCapsAt1000Chars(): void
    {
        $obZero = new Order;
        $obZero->property = ['customer_comment' => '0'];
        $obZero->fireEvent('model.beforeSave');
        $this->assertSame('0', $obZero->property['customer_comment']);

        $obMultiline = new Order;
        $obMultiline->property = ['customer_comment' => "  Eļļa: persiks\r\nKrāsa: #042\x07  "];
        $obMultiline->fireEvent('model.beforeSave');
        $this->assertSame("Eļļa: persiks\nKrāsa: #042", $obMultiline->property['customer_comment']);

        $obLong = new Order;
        $obLong->property = ['customer_comment' => str_repeat('ā', 1050)];
        $obLong->fireEvent('model.beforeSave');
        $this->assertSame(1000, mb_strlen((string) $obLong->property['customer_comment'], 'UTF-8'));
    }

    public function testMigrationIsIdempotentAndRegistersTextareaWidgetOnOrderInfoTab(): void
    {
        Schema::dropIfExists('lovata_orders_shopaholic_addition_properties');
        Schema::create('lovata_orders_shopaholic_addition_properties', function ($obTable): void {
            $obTable->increments('id');
            $obTable->boolean('active')->default(false);
            $obTable->string('name');
            $obTable->string('slug');
            $obTable->string('code')->nullable()->index();
            $obTable->string('type')->nullable();
            $obTable->text('settings')->nullable();
            $obTable->text('description')->nullable();
            $obTable->integer('sort_order')->nullable();
            $obTable->timestamps();
        });

        $obMigration = new AddOrderPropertyCustomerComment;
        $obMigration->up();
        $obMigration->up();

        $obList = OrderProperty::where('code', OrderCustomerCommentHandler::PROPERTY_KEY)->get();
        $this->assertCount(1, $obList);

        /** @var OrderProperty $obProp */
        $obProp = $obList->first();
        $this->assertTrue((bool) $obProp->active);
        $this->assertNotEmpty($obProp->slug);

        $arWidget = $obProp->getWidgetData();
        $this->assertSame('textarea', $arWidget['type'] ?? null);
        $this->assertSame('lovata.ordersshopaholic::lang.tab.info', $arWidget['tab'] ?? null);
        $this->assertSame('logingrupa.storeextender::lang.order_property.customer_comment', $arWidget['label'] ?? null);

        $obMigration->down();
        $this->assertSame(0, OrderProperty::where('code', OrderCustomerCommentHandler::PROPERTY_KEY)->count());
    }

    public function testManagerMailsRenderEscapedCommentWithoutMarkdownInjectionAndCustomerMailOmitsIt(): void
    {
        $sComment = "Oil: Peach & Mango\n# Not a heading\n<b>No HTML</b>";

        foreach ([
            [Plugin::MAIL_ORDER_CREATED_MANAGER, OrderMailState::BANK, 'lv', 'Klienta komentārs'],
            [Plugin::MAIL_ORDER_PAID_MANAGER, OrderMailState::PAID, 'lt', 'Kliento komentaras'],
            [Plugin::MAIL_ORDER_CANCELED_MANAGER, OrderMailState::CANCELED, 'nb-no', 'Kundekommentar'],
            [Plugin::MAIL_ORDER_CREATED_MANAGER, OrderMailState::PENDING, 'en', 'Customer comment'],
            [Plugin::MAIL_ORDER_PAID_MANAGER, OrderMailState::PAID, 'ru', 'Комментарий клиента'],
        ] as [$sTemplate, $sState, $sLocale, $sHeading]) {
            $obEmail = $this->renderMail($sTemplate, $sState, $sLocale, $sComment);
            $sHtml = (string) $obEmail->getHtmlBody();
            $sText = (string) $obEmail->getTextBody();

            $this->assertStringContainsString($sHeading, $sHtml);
            $this->assertStringContainsString('Oil: Peach &amp; Mango<br># Not a heading<br>&lt;b&gt;No HTML&lt;/b&gt;', $sHtml);
            $this->assertStringNotContainsString('<h1>Not a heading</h1>', $sHtml);
            $this->assertStringNotContainsString('<b>No HTML</b>', $sHtml);

            $this->assertStringContainsString($sHeading.':', $sText);
            $this->assertStringContainsString('Oil: Peach & Mango', $sText);
            $this->assertStringContainsString('<b>No HTML</b>', $sText);
        }

        // Comment '0' renders for managers
        $obZeroEmail = $this->renderMail(Plugin::MAIL_ORDER_CREATED_MANAGER, OrderMailState::BANK, 'lv', '0');
        $this->assertStringContainsString('Klienta komentārs', (string) $obZeroEmail->getHtmlBody());

        // Blank / missing comment omits the section for managers
        $obBlankEmail = $this->renderMail(Plugin::MAIL_ORDER_CREATED_MANAGER, OrderMailState::BANK, 'lv', null);
        $this->assertStringNotContainsString('Klienta komentārs', (string) $obBlankEmail->getHtmlBody());
        $this->assertStringNotContainsString('Klienta komentārs', (string) $obBlankEmail->getTextBody());

        // Customer mail never shows the manager comment block
        $obCustomerEmail = $this->renderMail(Plugin::MAIL_ORDER_CREATED_USER, OrderMailState::BANK, 'lv', $sComment);
        $this->assertStringNotContainsString('Klienta komentārs', (string) $obCustomerEmail->getHtmlBody());
        $this->assertStringNotContainsString('Peach', (string) $obCustomerEmail->getHtmlBody());

        // Malformed non-string comments on older unsanitized orders never throw or render as "1"
        foreach ([['unexpected'], true, false, 123] as $mMalformed) {
            $obBadEmail = $this->renderMail(Plugin::MAIL_ORDER_CREATED_MANAGER, OrderMailState::BANK, 'lv', $mMalformed);
            $this->assertStringNotContainsString('Klienta komentārs', (string) $obBadEmail->getHtmlBody());
            $this->assertStringNotContainsString('Klienta komentārs', (string) $obBadEmail->getTextBody());
        }
    }

    private function renderMail(string $sCode, string $sState, string $sLocale, mixed $mComment): Email
    {
        $arProperty = [
            'email' => 'buyer@example.com',
            'name' => 'Anna',
            'last_name' => 'Ozola',
            'phone' => '+371 20000000',
            'shipping_address2' => 'Brīvības 10, Rīga',
        ];
        if ($mComment !== null) {
            $arProperty['customer_comment'] = $mComment;
        }

        $arData = [
            'order' => [
                'id' => 999,
                'order_number' => '261205-0001',
                'secret_key' => 'abcdef1234567890abcdef1234567890',
                'created_at' => '2026-12-05 17:00:00',
                'currency_symbol' => '€',
                'total_price' => '24.50',
                'position_total_price' => '24.50',
                'shipping_price' => '0.00',
                'shipping_price_value' => 0,
                'payment_method' => ['name' => 'Bank transfer'],
                'shipping_type' => ['name' => 'Omniva'],
                'property' => $arProperty,
                'order_position' => [[
                    'quantity' => 1,
                    'price' => '24.50',
                    'total_price' => '24.50',
                    'item' => ['name' => 'Starter Kit', 'preview_image' => null],
                ]],
            ],
            'order_number' => '261205-0001',
            'site_url' => 'https://nailscosmetics.lv',
            'order_url' => 'https://nailscosmetics.lv/lv/checkout/abcdef1234567890abcdef1234567890',
            'proforma_url' => 'https://nailscosmetics.lv/lv/proforma/abcdef1234567890abcdef1234567890',
            'proforma_print_url' => 'https://nailscosmetics.lv/lv/proforma/abcdef1234567890abcdef1234567890/print',
            'mail_state' => $sState,
            'mail_view' => OrderMailState::view($sState),
            'can_pay_online' => false,
            '_current_locale' => $sLocale,
            'backend_order_url' => 'https://nailscosmetics.lv/back/lovata/ordersshopaholic/orders/update/999',
            'bank_detail_list' => [],
        ];

        $obMessage = new Message(new Email);
        $this->assertTrue(MailManager::instance()->addContentToMailer($obMessage, $sCode, $arData));

        return $obMessage->getSymfonyMessage();
    }
}
