<?php

namespace webdna\typesensesync\jobs;

use Craft;
use craft\queue\BaseJob;
use webdna\typesensesync\errors\SyncException;
use webdna\typesensesync\TypesenseSync;
use yii\queue\RetryableJobInterface;

/**
 * Run the daily insights update in the queue (BR-13): for one collection, or every collection
 * with insights on.
 *
 * The update is the same however often it runs on a day (BR-16), so a retry, or this job racing
 * the scheduled command, does no harm. Retried while Typesense cannot be read; a retry is picked
 * up once the TTR has passed, so the TTR is the backoff.
 *
 * @since 1.2.0
 */
class UpdateInsights extends BaseJob implements RetryableJobInterface
{
    /**
     * Attempts in all, the first included.
     */
    public const ATTEMPTS = 3;

    /**
     * Seconds an attempt may take, and before a failed one is retried. Reading two lists of a few
     * thousand searches takes seconds; the slack is for a slow server.
     */
    public const TTR = 600;

    /**
     * The collection handle, or null for every collection with insights on.
     */
    public ?string $collection = null;

    public function execute($queue): void
    {
        $failed = array_filter(
            TypesenseSync::getInstance()->insights->update($this->collection),
            fn(array $result) => $result['error'] !== null,
        );

        if ($failed !== []) {
            throw new SyncException(implode(' ', array_map(fn(array $result) => "{$result['collection']}: {$result['error']}", $failed)));
        }
    }

    public function getTtr(): int
    {
        return self::TTR;
    }

    public function canRetry($attempt, $error): bool
    {
        return $attempt < self::ATTEMPTS;
    }

    protected function defaultDescription(): ?string
    {
        return Craft::t('typesense-sync', 'Updating search insights');
    }
}
