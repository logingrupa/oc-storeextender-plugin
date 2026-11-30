<?php namespace Logingrupa\StoreExtender\Updates;

use Schema;
use October\Rain\Database\Updates\Migration;

/**
 * Offer-level popularity counter, the counterpart to Lovata's product column.
 * Add-to-cart and order creation score the offer itself; views are not scored.
 *
 * The composite index serves the ranking read in one pass: SoftDelete contributes
 * the deleted_at equality, then popularity DESC with id DESC as a unique tie-break,
 * so the full-offer id list never degrades to a filesort.
 */
class UpdateTableOffersAddPopularity extends Migration
{
    const TABLE = 'lovata_shopaholic_offers';
    const INDEX = 'se_offer_popularity_idx';

    public function up()
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        if (!Schema::hasColumn(self::TABLE, 'popularity')) {
            Schema::table(self::TABLE, function ($obTable) {
                $obTable->unsignedInteger('popularity')->default(0);
            });
        }

        if (!Schema::hasIndex(self::TABLE, self::INDEX)) {
            Schema::table(self::TABLE, function ($obTable) {
                $obTable->index(['deleted_at', 'popularity', 'id'], self::INDEX);
            });
        }
    }

    public function down()
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        if (Schema::hasIndex(self::TABLE, self::INDEX)) {
            Schema::table(self::TABLE, function ($obTable) {
                $obTable->dropIndex(self::INDEX);
            });
        }

        if (Schema::hasColumn(self::TABLE, 'popularity')) {
            Schema::table(self::TABLE, function ($obTable) {
                $obTable->dropColumn('popularity');
            });
        }
    }
}
