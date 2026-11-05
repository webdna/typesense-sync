<?php

namespace webdna\typesensesync\records;

use craft\db\ActiveRecord;

/**
 * One row of `typesensesync_stopwords`: one word a collection's searches ignore.
 *
 * `word` is stored in lower case and is unique per collection (BR-2).
 *
 * @property int $id
 * @property string $collection
 * @property string $word
 * @property string $dateCreated
 * @property string $dateUpdated
 * @property string $uid
 *
 * @since 1.2.0
 */
class StopwordRecord extends ActiveRecord
{
    public const TABLE = '{{%typesensesync_stopwords}}';

    public static function tableName(): string
    {
        return self::TABLE;
    }
}
