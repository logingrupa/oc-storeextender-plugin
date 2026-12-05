<?php

declare(strict_types=1);

namespace Logingrupa\StoreExtender\Updates;

use Illuminate\Support\Facades\Schema;
use Logingrupa\StoreExtender\Classes\Event\Order\OrderCustomerCommentHandler;
use Lovata\OrdersShopaholic\Models\OrderProperty;
use Lovata\Toolbox\Models\CommonProperty;
use October\Rain\Database\Updates\Migration;

class AddOrderPropertyCustomerComment extends Migration
{
    private const ORDER_PROPERTIES_TABLE = 'lovata_orders_shopaholic_addition_properties';

    private const ORDER_INFO_TAB = 'lovata.ordersshopaholic::lang.tab.info';

    private const PROPERTY_NAME = 'logingrupa.storeextender::lang.order_property.customer_comment';

    public function up(): void
    {
        if (!Schema::hasTable(self::ORDER_PROPERTIES_TABLE)) {
            return;
        }

        // Preserve any pre-existing merchant configuration for this code; code is non-unique in upstream schema.
        if (OrderProperty::where('code', OrderCustomerCommentHandler::PROPERTY_KEY)->exists()) {
            return;
        }

        $obProperty = new OrderProperty;
        $obProperty->code = OrderCustomerCommentHandler::PROPERTY_KEY;
        $obProperty->active = true;
        $obProperty->name = self::PROPERTY_NAME;
        $obProperty->type = CommonProperty::TYPE_TEXT_AREA;
        $obProperty->settings = ['tab' => self::ORDER_INFO_TAB];
        $obProperty->sort_order = 200;
        $obProperty->save();
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::ORDER_PROPERTIES_TABLE)) {
            return;
        }

        OrderProperty::where('code', OrderCustomerCommentHandler::PROPERTY_KEY)
            ->where('name', self::PROPERTY_NAME)
            ->where('type', CommonProperty::TYPE_TEXT_AREA)
            ->where('sort_order', 200)
            ->delete();
    }
}
