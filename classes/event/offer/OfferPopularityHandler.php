<?php

declare(strict_types=1);

namespace Logingrupa\StoreExtender\Classes\Event\Offer;

use Illuminate\Support\Facades\Log;
use Logingrupa\StoreExtender\Classes\Offer\OfferPopularityScorer;
use Lovata\OrdersShopaholic\Models\Order;
use Lovata\Shopaholic\Models\Offer;
use Lovata\Shopaholic\Models\Settings;
use Throwable;

/**
 * Scores the offer itself where Lovata's PopularityShopaholic scores only the parent
 * product, so one hot shade is no longer indistinguishable from its siblings.
 *
 * Add-to-cart and order creation only. Views are deliberately unscored: crawlers reach
 * every product page, and a view carries no purchase intent to pay for that noise.
 *
 * Weights are read from Shopaholic's existing settings rather than duplicated, so a
 * shop that retunes product popularity retunes offers with it.
 */
class OfferPopularityHandler
{
    protected OfferPopularityScorer $obScorer;

    public function __construct(?OfferPopularityScorer $obScorer = null)
    {
        $this->obScorer = $obScorer ?? new OfferPopularityScorer();
    }

    /**
     * @param  \Illuminate\Events\Dispatcher  $obEvent
     */
    public function subscribe($obEvent): void
    {
        $obEvent->listen('shopaholic.cart.add', [$this, 'handleCartAdd']);
        $obEvent->listen('shopaholic.order.created', [$this, 'handleOrderCreated']);
    }

    /**
     * @param  mixed  $mOfferID
     */
    public function handleCartAdd($mOfferID): void
    {
        $this->score('cart add', function () use ($mOfferID) {
            $this->obScorer->add([$mOfferID], $this->getWeight('popularity_cart_add'));
        });
    }

    /**
     * @param  mixed  $obOrder
     */
    public function handleOrderCreated($obOrder): void
    {
        if (!$obOrder instanceof Order) {
            return;
        }

        $this->score('order created', function () use ($obOrder) {
            $this->obScorer->add($this->collectOfferIDList($obOrder), $this->getWeight('popularity_order_create'));
        });
    }

    /**
     * Reading the positions, the settings and the write itself all sit inside the guard.
     * shopaholic.order.created fires after DB::commit(), so the order itself is already
     * safe, but it still runs synchronously before the cart is cleared and the checkout
     * response is returned - a throw here would break a paid order's response over a
     * popularity point. The cart.add path has the sharper exposure: its UPDATE can wait
     * on the FOR UPDATE locks another shopper's checkout holds across the gateway call.
     */
    protected function score(string $sSignal, callable $cbScore): void
    {
        try {
            $cbScore();
        } catch (Throwable $obException) {
            Log::warning('Offer popularity was not scored.', [
                'signal' => $sSignal,
                'exception' => $obException::class,
                'message' => $obException->getMessage(),
            ]);
        }
    }

    /**
     * item_id rather than $obPosition->item: hydrating one offer per line is a query per
     * line on a cold item cache, and the id is already on the position row.
     *
     * @return list<mixed> repeated ids are kept, so a shade on two lines earns twice
     */
    protected function collectOfferIDList(Order $obOrder): array
    {
        $arOfferIDList = [];
        foreach ($obOrder->order_position as $obPosition) {
            if ($obPosition->item_type !== Offer::class) {
                continue;
            }

            $arOfferIDList[] = $obPosition->item_id;
        }

        return $arOfferIDList;
    }

    protected function getWeight(string $sField): int
    {
        return (int) Settings::getValue($sField);
    }
}
