<?php

use PHPUnit\Framework\TestCase;
use Logingrupa\StoreExtender\Classes\Offer\OfferPopularityScorer;

/**
 * The scorer's one subtlety is that a shade may appear twice in the same order and must
 * earn twice, which whereIn()->increment() cannot express: [5, 5] collapses to a single
 * row and a single increment. Occurrences are therefore counted into a CASE expression,
 * and the rows are addressed in ascending id order so the statement takes its locks the
 * same way OrderStockLockHandler does inside OrderProcessor's transaction.
 *
 * The statement is built here and executed in applyIncrement(), so these assertions run
 * without a Shopaholic schema - which this suite's SQLite connection cannot stand up
 * anyway (see ProductOpenOnAjaxTest).
 */
class OfferPopularityScorerTest extends TestCase
{
    public function testARepeatedOfferEarnsOncePerOccurrenceAndIdsAreBoundAscending()
    {
        [$sStatement, $arBindingList] = $this->build([7, 3, 7], 3);

        // CASE pairs first in ascending id order (3 => 1x3, 7 => 2x3), then the IN list
        $this->assertSame([3, 3, 7, 6, 3, 7], $arBindingList);
        $this->assertStringContainsString('CASE id WHEN ? THEN ? WHEN ? THEN ? ELSE 0 END', $sStatement);
        $this->assertStringContainsString('WHERE deleted_at IS NULL AND id IN (?, ?)', $sStatement);
    }

    public function testTheColumnIsIncrementedRatherThanOverwritten()
    {
        [$sStatement] = $this->build([4], 2);

        $this->assertStringContainsString('SET popularity = popularity + CASE id', $sStatement);
    }

    public function testNonPositiveIdsAreDroppedBeforeTheStatementIsBuilt()
    {
        [, $arBindingList] = $this->build([0, 5, -2, 'x'], 1);

        $this->assertSame([5, 1, 5], $arBindingList);
    }

    public function testAZeroOrNegativeWeightWritesNothing()
    {
        $obScorer = new OfferPopularityScorerSpy();

        $obScorer->add([5], 0);
        $obScorer->add([5], -3);

        $this->assertSame([], $obScorer->arBuiltList);
    }

    public function testAnEmptyOrFullyInvalidIdListWritesNothing()
    {
        $obScorer = new OfferPopularityScorerSpy();

        $obScorer->add([], 3);
        $obScorer->add([0, -1], 3);

        $this->assertSame([], $obScorer->arBuiltList);
    }

    /**
     * @param  list<int|string>  $arOfferIDList
     * @return array{0: string, 1: list<int>}
     */
    protected function build(array $arOfferIDList, int $iWeight): array
    {
        $obScorer = new OfferPopularityScorerSpy();
        $obScorer->add($arOfferIDList, $iWeight);

        $this->assertCount(1, $obScorer->arBuiltList);

        return $obScorer->arBuiltList[0];
    }
}

/**
 * Captures what would have been executed, so the SQL contract is asserted without a
 * database and without a Shopaholic schema.
 */
class OfferPopularityScorerSpy extends OfferPopularityScorer
{
    /** @var list<array{0: string, 1: list<int>}> */
    public array $arBuiltList = [];

    protected function applyIncrement(array $arCountByID, int $iWeight): void
    {
        $this->arBuiltList[] = $this->buildIncrement($arCountByID, $iWeight);
    }

    protected function getTable(): string
    {
        return 'lovata_shopaholic_offers';
    }
}
