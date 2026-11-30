<?php

require_once __DIR__ . '/../StoreExtenderPluginTestCase.php';

use Logingrupa\StoreExtender\Classes\Event\Offer\OfferPopularityHandler;
use Logingrupa\StoreExtender\Classes\Offer\OfferPopularityScorer;
use Lovata\OrdersShopaholic\Models\Order;
use Lovata\Shopaholic\Models\Offer;
use Lovata\Shopaholic\Models\Product;

/**
 * What the handler owns is the translation from a signal to (which offer ids, which
 * weight) - the write itself belongs to the scorer and is pinned by
 * OfferPopularityScorerTest without a database.
 *
 * Order positions are read by item_id rather than through $obPosition->item, which is
 * what Lovata's product handler does: hydrating one offer per line is a query per line
 * on a cold item cache, and the id is already on the position row.
 */
class OfferPopularityHandlerTest extends StoreExtenderPluginTestCase
{
    /**
     * @var bool No PLUGIN schema is needed - nothing here is saved or queried - and
     * Shopaholic's does not build on SQLite anyway (see ProductOpenOnAjaxTest). The core
     * modules are still migrated, because constructing a Lovata model reaches
     * PluginManager and the settings table behind it.
     */
    protected $autoMigrate = false;

    public function testAddToCartScoresTheOfferWithTheCartWeight()
    {
        $obScorer = new RecordingOfferPopularityScorer();

        $this->makeHandler($obScorer)->handleCartAdd('41');

        $this->assertSame([[['41'], 2]], $obScorer->arCallList);
    }

    public function testAnOrderScoresEveryOfferPositionWithTheOrderWeight()
    {
        $obScorer = new RecordingOfferPopularityScorer();

        $this->makeHandler($obScorer)->handleOrderCreated($this->makeOrder([
            [Offer::class, 11],
            [Offer::class, 12],
        ]));

        $this->assertSame([[[11, 12], 3]], $obScorer->arCallList);
    }

    public function testTheSameOfferOnTwoLinesIsPassedTwiceSoItEarnsTwice()
    {
        $obScorer = new RecordingOfferPopularityScorer();

        $this->makeHandler($obScorer)->handleOrderCreated($this->makeOrder([
            [Offer::class, 11],
            [Offer::class, 11],
        ]));

        $this->assertSame([[[11, 11], 3]], $obScorer->arCallList);
    }

    public function testPositionsThatAreNotOffersAreSkipped()
    {
        $obScorer = new RecordingOfferPopularityScorer();

        $this->makeHandler($obScorer)->handleOrderCreated($this->makeOrder([
            [Product::class, 99],
            [Offer::class, 11],
        ]));

        $this->assertSame([[[11], 3]], $obScorer->arCallList);
    }

    public function testSomethingOtherThanAnOrderScoresNothing()
    {
        $obScorer = new RecordingOfferPopularityScorer();

        $this->makeHandler($obScorer)->handleOrderCreated(null);

        $this->assertSame([], $obScorer->arCallList);
    }

    /**
     * The guard has to cover reading the positions and the settings, not just the write.
     * Scoring runs synchronously inside shopaholic.order.created, so anything thrown here
     * would fail a paid order over a popularity point.
     */
    public function testAFailureWhileScoringAnOrderNeverReachesCheckout()
    {
        $this->makeHandler(new ThrowingOfferPopularityScorer())
            ->handleOrderCreated($this->makeOrder([[Offer::class, 11]]));

        $this->assertTrue(true, 'order created survived a scorer failure');
    }

    public function testAFailureWhileScoringACartAddNeverReachesTheShopper()
    {
        $this->makeHandler(new ThrowingOfferPopularityScorer())->handleCartAdd(41);

        $this->assertTrue(true, 'cart add survived a scorer failure');
    }

    protected function makeHandler(OfferPopularityScorer $obScorer): OfferPopularityHandler
    {
        return new FixedWeightOfferPopularityHandler($obScorer);
    }

    /**
     * @param  list<array{0: string, 1: int}>  $arPositionList  item_type and item_id pairs
     */
    protected function makeOrder(array $arPositionList): Order
    {
        $obOrder = new Order();
        $obOrder->setRelation('order_position', collect(array_map(
            fn (array $arPosition) => (object) ['item_type' => $arPosition[0], 'item_id' => $arPosition[1]],
            $arPositionList
        )));

        return $obOrder;
    }
}

/**
 * Pins the weights so the assertions do not depend on a settings row.
 */
class FixedWeightOfferPopularityHandler extends OfferPopularityHandler
{
    protected function getWeight(string $sField): int
    {
        return $sField === 'popularity_cart_add' ? 2 : 3;
    }
}

class ThrowingOfferPopularityScorer extends OfferPopularityScorer
{
    public function add(array $arOfferIDList, int $iWeight): void
    {
        throw new RuntimeException('offers table is unreachable');
    }
}

class RecordingOfferPopularityScorer extends OfferPopularityScorer
{
    /** @var list<array{0: array, 1: int}> */
    public array $arCallList = [];

    public function add(array $arOfferIDList, int $iWeight): void
    {
        $this->arCallList[] = [$arOfferIDList, $iWeight];
    }
}
