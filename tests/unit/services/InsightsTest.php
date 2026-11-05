<?php

namespace webdna\typesensesync\tests\unit\services;

use Codeception\Test\Unit;
use webdna\typesensesync\errors\SyncException;
use webdna\typesensesync\jobs\UpdateInsights;
use webdna\typesensesync\services\Insights;

/**
 * The daily update's arithmetic without a server or a database: `added` from one day's total and
 * the previous update's (BR-14), and the job's retry policy.
 */
class InsightsTest extends Unit
{
    /**
     * @return array<string, array{int, int|null, int}>
     */
    public static function addedCases(): array
    {
        return [
            'growth since the previous update' => [12, 5, 7],
            'no searches since' => [5, 5, 0],
            'not on the previous update: new or back on the list' => [4, null, 4],
            'total fell: dropped and restarted (TN-7)' => [3, 40, 3],
            'never negative' => [-2, null, 0],
        ];
    }

    /**
     * @dataProvider addedCases
     */
    public function testAddedIsTheGrowthOrTheWholeTotalAndNeverNegative(int $total, ?int $previous, int $expected): void
    {
        $this->assertSame($expected, Insights::added($total, $previous));
    }

    public function testTheJobRetriesWhileTypesenseCannotBeRead(): void
    {
        $job = new UpdateInsights();

        $this->assertSame(UpdateInsights::TTR, $job->getTtr());
        $this->assertTrue($job->canRetry(1, new SyncException()));
        $this->assertFalse($job->canRetry(UpdateInsights::ATTEMPTS, new SyncException()));
    }
}
