<?php

namespace webdna\typesensesync\records;

use craft\db\ActiveRecord;

/**
 * One row of `typesensesync_stopwordpicks`: the stopword set one collection's searches use.
 *
 * No row means the collection uses no set (BR-3). The words are never stored here: a set lives on
 * the Typesense server, shared by every site and environment using it (BR-1), so this holds only
 * its name, as typed.
 *
 * @property int $id
 * @property string $collection
 * @property string $stopwordSet
 * @property string $dateCreated
 * @property string $dateUpdated
 * @property string $uid
 *
 * @since 1.2.0
 */
class StopwordPickRecord extends ActiveRecord
{
    public const TABLE = '{{%typesensesync_stopwordpicks}}';

    public static function tableName(): string
    {
        return self::TABLE;
    }
}
