<?php

namespace webdna\typesensesync\migrations;

use craft\db\Migration;

/**
 * 1.2.0: adds the search counts table to a site installed on 1.0.x or 1.1.x (and, since
 * {@see Install::createTables()} makes whichever is missing, the tables of the 1.2.0 migrations
 * after it). A fresh install gets them from {@see Install} and never runs this.
 *
 * @since 1.2.0
 */
class m261105_000000_insights extends Migration
{
    public function safeUp(): bool
    {
        (new Install(['db' => $this->db]))->createTables();

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261105_000000_insights cannot be reverted: it would delete the recorded search counts.\n";

        return false;
    }
}
