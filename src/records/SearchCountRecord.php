<?php

namespace webdna\typesensesync\records;

use craft\db\ActiveRecord;

/**
 * One row of `typesensesync_searchcounts`: how often one search was made in one collection, as
 * read from one of its insights lists on one UTC day.
 *
 * `total` is Typesense's all-time count as read that day, kept only so the next update can work
 * out its `added`. A period's figure is the sum of `added` over its days, never a sum of `total`:
 * Typesense restarts a search's count when it drops off the list.
 *
 * @property int $id
 * @property string $collection
 * @property string $kind
 * @property string $query
 * @property string $day
 * @property int $total
 * @property int $added
 *
 * @since 1.2.0
 */
class SearchCountRecord extends ActiveRecord
{
    public const TABLE = '{{%typesensesync_searchcounts}}';

    /**
     * Counted from the collection's popular-queries list.
     */
    public const KIND_POPULAR = 'popular';

    /**
     * Counted from the collection's no-hits list.
     */
    public const KIND_NOHITS = 'nohits';

    public const KINDS = [self::KIND_POPULAR, self::KIND_NOHITS];

    public static function tableName(): string
    {
        return self::TABLE;
    }
}
