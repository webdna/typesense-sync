<?php

namespace webdna\typesensesync\migrations;

use craft\db\Migration;
use webdna\typesensesync\models\Rule;
use webdna\typesensesync\records\InsightsUpdateRecord;
use webdna\typesensesync\records\RuleRecord;
use webdna\typesensesync\records\SearchCountRecord;
use webdna\typesensesync\records\StopwordPickRecord;
use webdna\typesensesync\records\SynonymRecord;

/**
 * The plugin's tables: the curation rules and synonym groups editors manage in the CP, the stopword
 * set each collection uses (the words stay on the Typesense server), and the daily search counts
 * behind Insights with the record of each daily update.
 *
 * Uninstalling drops them all and leaves everything in Typesense in place: the sets stay attached
 * and intact (rules BR-20), as do every stopword set, presets and insights rules (insights BR-7).
 * Deleting a set a collection still links breaks every search on it, and unlinking would change
 * live search.
 *
 * @since 1.1.0
 */
class Install extends Migration
{
    /**
     * One stopword per row, made by a 1.2.0 development build that was never released (insights
     * spec 1.0). The words now live only on the Typesense server, so {@see m261106_000000_stopword_picks}
     * drops it, and so does uninstalling a site that still has it.
     *
     * @since 1.2.0
     */
    public const RETIRED_STOPWORDS_TABLE = '{{%typesensesync_stopwords}}';

    public function safeUp(): bool
    {
        $this->createTables();

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(RuleRecord::TABLE);
        $this->dropTableIfExists(SynonymRecord::TABLE);
        $this->dropTableIfExists(self::RETIRED_STOPWORDS_TABLE);
        $this->dropTableIfExists(StopwordPickRecord::TABLE);
        $this->dropTableIfExists(SearchCountRecord::TABLE);
        $this->dropTableIfExists(InsightsUpdateRecord::TABLE);

        return true;
    }

    /**
     * Creates whichever of the tables is missing, with its indexes. Shared with the 1.1.0 and
     * 1.2.0 update migrations, which an install never runs.
     */
    public function createTables(): void
    {
        if (!$this->db->tableExists(RuleRecord::TABLE)) {
            $this->createTable(RuleRecord::TABLE, [
                'id' => $this->primaryKey(),
                'collection' => $this->string(64)->notNull(),
                'sortOrder' => $this->smallInteger()->unsigned()->notNull(),
                'query' => $this->string(255)->notNull(),
                'matchType' => $this->enum('matchType', Rule::MATCH_TYPES)->notNull(),
                'matchSynonyms' => $this->boolean()->notNull()->defaultValue(false),
                'pins' => $this->json(),
                'hides' => $this->json(),
                'effectiveFrom' => $this->dateTime(),
                'effectiveTo' => $this->dateTime(),
                'enabled' => $this->boolean()->notNull()->defaultValue(true),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->createIndex(null, RuleRecord::TABLE, ['collection', 'sortOrder']);
        }

        if (!$this->db->tableExists(SynonymRecord::TABLE)) {
            $this->createTable(SynonymRecord::TABLE, [
                'id' => $this->primaryKey(),
                'collection' => $this->string(64)->notNull(),
                'sortOrder' => $this->smallInteger()->unsigned()->notNull(),
                'root' => $this->string(255),
                'words' => $this->json(),
                'enabled' => $this->boolean()->notNull()->defaultValue(true),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->createIndex(null, SynonymRecord::TABLE, ['collection', 'sortOrder']);
        }

        if (!$this->db->tableExists(StopwordPickRecord::TABLE)) {
            $this->createTable(StopwordPickRecord::TABLE, [
                'id' => $this->primaryKey(),
                'collection' => $this->string(64)->notNull(),
                'stopwordSet' => $this->string(64)->notNull(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->createIndex(null, StopwordPickRecord::TABLE, ['collection'], true);
        }

        if (!$this->db->tableExists(SearchCountRecord::TABLE)) {
            $this->createTable(SearchCountRecord::TABLE, [
                'id' => $this->primaryKey(),
                'collection' => $this->string(64)->notNull(),
                'kind' => $this->enum('kind', SearchCountRecord::KINDS)->notNull(),
                'query' => $this->string(255)->notNull(),
                'day' => $this->date()->notNull(),
                'total' => $this->integer()->unsigned()->notNull(),
                'added' => $this->integer()->unsigned()->notNull(),
            ]);
            $this->createIndex(null, SearchCountRecord::TABLE, ['collection', 'kind', 'query', 'day'], true);
            $this->createIndex(null, SearchCountRecord::TABLE, ['collection', 'kind', 'day']);
        }

        if (!$this->db->tableExists(InsightsUpdateRecord::TABLE)) {
            $this->createTable(InsightsUpdateRecord::TABLE, [
                'id' => $this->primaryKey(),
                'collection' => $this->string(64)->notNull(),
                'day' => $this->date()->notNull(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->createIndex(null, InsightsUpdateRecord::TABLE, ['collection', 'day'], true);
        }
    }
}
