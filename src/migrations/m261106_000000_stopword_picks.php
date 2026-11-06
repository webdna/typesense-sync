<?php

namespace webdna\typesensesync\migrations;

use craft\db\Migration;

/**
 * 1.2.0: adds the stopword picks table, which records the one stopword set each collection uses
 * (insights spec 1.1, BR-3). A fresh install gets it from {@see Install} and never runs this.
 *
 * @since 1.2.0
 */
class m261106_000000_stopword_picks extends Migration
{
    public function safeUp(): bool
    {
        (new Install(['db' => $this->db]))->createTables();

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261106_000000_stopword_picks cannot be reverted: it would forget which stopword set each collection uses.\n";

        return false;
    }
}
