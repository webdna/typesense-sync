<?php

namespace webdna\typesensesync\migrations;

use craft\db\Migration;

/**
 * 1.2.0: adds the record of each daily insights update to a site that already ran
 * {@see m261105_000000_insights} before that table existed. Every other site gets it from that
 * migration or from {@see Install}, and this finds it there.
 *
 * @since 1.2.0
 */
class m261105_000001_insights_updates extends Migration
{
    public function safeUp(): bool
    {
        (new Install(['db' => $this->db]))->createTables();

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261105_000001_insights_updates cannot be reverted: it would forget when insights were updated.\n";

        return false;
    }
}
