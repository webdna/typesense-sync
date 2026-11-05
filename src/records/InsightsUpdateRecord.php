<?php

namespace webdna\typesensesync\records;

use craft\db\ActiveRecord;

/**
 * One row of `typesensesync_insightsupdates`: one collection's daily update on one UTC day.
 *
 * The counts table cannot say when updates ran: an update that finds no searches writes no
 * counts. This row is what tells a collection's first update (a starting point, BR-15) from a
 * later one (BR-14), which earlier day the next update compares against, and when figures were
 * last updated (BR-13). A second run on the same day touches `dateUpdated` only (BR-16).
 *
 * @property int $id
 * @property string $collection
 * @property string $day
 * @property string $dateCreated
 * @property string $dateUpdated
 * @property string $uid
 *
 * @since 1.2.0
 */
class InsightsUpdateRecord extends ActiveRecord
{
    public const TABLE = '{{%typesensesync_insightsupdates}}';

    public static function tableName(): string
    {
        return self::TABLE;
    }
}
