<?php

namespace webdna\typesensesync\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\helpers\Db;
use webdna\typesensesync\migrations\Install;
use webdna\typesensesync\migrations\m261029_000000_rules;
use webdna\typesensesync\migrations\m261030_000000_rule_synonyms;
use webdna\typesensesync\migrations\m261105_000000_insights;
use webdna\typesensesync\migrations\m261105_000001_insights_updates;
use webdna\typesensesync\migrations\m261106_000000_stopword_picks;
use webdna\typesensesync\records\InsightsUpdateRecord;
use webdna\typesensesync\records\RuleRecord;
use webdna\typesensesync\records\SearchCountRecord;
use webdna\typesensesync\records\StopwordPickRecord;
use webdna\typesensesync\records\StopwordRecord;
use webdna\typesensesync\records\SynonymRecord;
use yii\db\IntegrityException;

/**
 * The plugin's tables: made on install, made on an upgrade from 1.0.x or 1.1.x, and dropped
 * on uninstall (rules BR-20, insights BR-7). Each test leaves every table in place for the rest of
 * the suite.
 */
class MigrationsTest extends Unit
{
    protected function _after(): void
    {
        (new Install())->createTables();
    }

    public function testInstallMadeEveryTable(): void
    {
        $this->assertTablesExist(true);
    }

    public function testUninstallDropsEveryTable(): void
    {
        $this->assertTrue((new Install())->safeDown());

        $this->assertTablesExist(false);
    }

    public function testTheUpgradeMakesWhicheverTableIsMissing(): void
    {
        Craft::$app->getDb()->createCommand()->dropTable(SynonymRecord::TABLE)->execute();
        $this->assertTablesExist(false, SynonymRecord::TABLE);

        $this->assertTrue((new m261029_000000_rules())->safeUp());

        $this->assertTablesExist(true);
    }

    public function testTheUpgradeIsNotReverted(): void
    {
        ob_start();
        $reverted = (new m261029_000000_rules())->safeDown();
        ob_end_clean();

        $this->assertFalse($reverted);
        $this->assertTablesExist(true);
    }

    public function testThe12UpgradeMakesTheStopwordsAndCountsTablesAndKeepsRules(): void
    {
        // Regression: a 1.1.0 install, with a rule, gains the two new tables and loses nothing.
        $db = Craft::$app->getDb();
        $db->createCommand()->dropTable(StopwordRecord::TABLE)->execute();
        $db->createCommand()->dropTable(SearchCountRecord::TABLE)->execute();
        $this->assertTablesExist(false, StopwordRecord::TABLE, SearchCountRecord::TABLE);
        Db::insert(RuleRecord::TABLE, ['collection' => 'content', 'sortOrder' => 1, 'query' => 'garden', 'matchType' => 'exact', 'pins' => '[1]', 'hides' => '[]', 'enabled' => true]);

        try {
            $this->assertTrue((new m261105_000000_insights())->safeUp());
            $this->assertTrue((new m261105_000000_insights())->safeUp(), 'a second run finds the tables');

            $this->assertTablesExist(true);
            $this->assertSame(['garden'], (new Query())->select('query')->from(RuleRecord::TABLE)->column());
            $this->assertUniqueIndex(StopwordRecord::TABLE, ['collection', 'word']);
            $this->assertUniqueIndex(SearchCountRecord::TABLE, ['collection', 'kind', 'query', 'day']);

            ob_start();
            $reverted = (new m261105_000000_insights())->safeDown();
            ob_end_clean();
            $this->assertFalse($reverted);
            $this->assertTablesExist(true);
        } finally {
            Db::delete(RuleRecord::TABLE);
        }
    }

    public function testASiteThatRanThe12UpgradeEarlyGainsTheUpdatesTable(): void
    {
        // Made after m261105_000000_insights first ran on development sites (task 3.2).
        Craft::$app->getDb()->createCommand()->dropTable(InsightsUpdateRecord::TABLE)->execute();
        $this->assertTablesExist(false, InsightsUpdateRecord::TABLE);

        $this->assertTrue((new m261105_000001_insights_updates())->safeUp());
        $this->assertTrue((new m261105_000001_insights_updates())->safeUp(), 'a second run finds the table');

        $this->assertTablesExist(true);
        $this->assertUniqueIndex(InsightsUpdateRecord::TABLE, ['collection', 'day']);

        ob_start();
        $reverted = (new m261105_000001_insights_updates())->safeDown();
        ob_end_clean();
        $this->assertFalse($reverted);
    }

    public function testTheStopwordPicksUpgradeMakesThePicksTableAndKeepsRules(): void
    {
        // Regression: a site on 1.1.0, or on the superseded 1.2.0.1 state, gains the picks table
        // (insights spec 1.1, BR-3) and loses nothing.
        Craft::$app->getDb()->createCommand()->dropTable(StopwordPickRecord::TABLE)->execute();
        $this->assertTablesExist(false, StopwordPickRecord::TABLE);
        Db::insert(RuleRecord::TABLE, ['collection' => 'content', 'sortOrder' => 1, 'query' => 'garden', 'matchType' => 'exact', 'pins' => '[1]', 'hides' => '[]', 'enabled' => true]);

        try {
            $this->assertTrue((new m261106_000000_stopword_picks())->safeUp());
            $this->assertTrue((new m261106_000000_stopword_picks())->safeUp(), 'a second run finds the table');

            $this->assertTablesExist(true);
            $this->assertSame(['garden'], (new Query())->select('query')->from(RuleRecord::TABLE)->column());
            $this->assertUniqueIndex(StopwordPickRecord::TABLE, ['collection']);

            ob_start();
            $reverted = (new m261106_000000_stopword_picks())->safeDown();
            ob_end_clean();
            $this->assertFalse($reverted);
            $this->assertTablesExist(true);
        } finally {
            Db::delete(RuleRecord::TABLE);
        }
    }

    public function testACollectionPicksOneSet(): void
    {
        // BR-3: one row per collection, holding only the set's name as typed.
        $pick = new StopwordPickRecord(['collection' => 'content', 'stopwordSet' => 'Care_Words']);
        $this->assertTrue($pick->save());

        $this->assertSame(['content' => 'Care_Words'], (new Query())->select(['stopwordSet', 'collection'])->from(StopwordPickRecord::TABLE)->indexBy('collection')->column());

        $this->expectException(IntegrityException::class);
        (new StopwordPickRecord(['collection' => 'content', 'stopwordSet' => 'common_en']))->save();
    }

    public function testTheSynonymsUpgradeAddsTheOptionOffForExistingRules(): void
    {
        // Regression row 6 (BR-23): a rules table made before 1.1's option, with a rule in it.
        $db = Craft::$app->getDb();
        $db->createCommand()->dropColumn(RuleRecord::TABLE, 'matchSynonyms')->execute();
        Db::insert(RuleRecord::TABLE, ['collection' => 'content', 'sortOrder' => 1, 'query' => 'garden', 'matchType' => 'exact', 'pins' => '[1]', 'hides' => '[]', 'enabled' => true]);

        try {
            $this->assertTrue((new m261030_000000_rule_synonyms())->safeUp());
            $this->assertTrue((new m261030_000000_rule_synonyms())->safeUp(), 'a second run finds the column');
            $db->getSchema()->refresh();
            $this->assertSame([0], array_map('intval', (new Query())->select('matchSynonyms')->from(RuleRecord::TABLE)->column()));

            ob_start();
            $reverted = (new m261030_000000_rule_synonyms())->safeDown();
            ob_end_clean();
            $this->assertFalse($reverted);
        } finally {
            if (!$db->columnExists(RuleRecord::TABLE, 'matchSynonyms')) {
                (new m261030_000000_rule_synonyms())->safeUp();
            }
            Db::delete(RuleRecord::TABLE);
        }
    }

    private function assertTablesExist(bool $exist, string ...$tables): void
    {
        $db = Craft::$app->getDb();
        $db->getSchema()->refresh();

        foreach ($tables ?: [RuleRecord::TABLE, SynonymRecord::TABLE, StopwordRecord::TABLE, StopwordPickRecord::TABLE, SearchCountRecord::TABLE, InsightsUpdateRecord::TABLE] as $table) {
            $this->assertSame($exist, $db->tableExists($table), $table);
        }
    }

    /**
     * @param string[] $columns
     */
    private function assertUniqueIndex(string $table, array $columns): void
    {
        $unique = array_values(Craft::$app->getDb()->getSchema()->findUniqueIndexes(Craft::$app->getDb()->getTableSchema($table) ?? $this->fail($table)));

        $this->assertContains($columns, $unique, $table . ' has a unique key on ' . implode(', ', $columns));
    }
}
