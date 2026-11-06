<?php

namespace webdna\typesensesync\migrations;

use craft\db\Migration;

/**
 * 1.2.0: adds the stopword picks table, which records the one stopword set each collection uses
 * (insights spec 1.1, BR-3), and drops the per-collection words table an unreleased 1.2.0 build
 * made: a set's words now live only on the Typesense server (BR-1). A fresh install gets the picks
 * table from {@see Install} and never runs this.
 *
 * @since 1.2.0
 */
class m261106_000000_stopword_picks extends Migration
{
    public function safeUp(): bool
    {
        $this->dropTableIfExists(Install::RETIRED_STOPWORDS_TABLE);
        (new Install(['db' => $this->db]))->createTables();

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261106_000000_stopword_picks cannot be reverted: it would forget which stopword set each collection uses.\n";

        return false;
    }
}
