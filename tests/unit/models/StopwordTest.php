<?php

namespace webdna\typesensesync\tests\unit\models;

use Codeception\Test\Unit;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTime;
use webdna\typesensesync\models\Stopword;
use webdna\typesensesync\records\StopwordRecord;
use yii\db\IntegrityException;

/**
 * A stopword's validation (BR-2, TS-2) and its round trip through the table.
 */
class StopwordTest extends Unit
{
    public function testAPhraseOrAPunctuatedWordIsRefusedAsOneWordPerEntry(): void
    {
        // TS-2 step 1: Typesense would split or alter each of these.
        foreach (['care home', 'care-home', "o'clock", 'care.home', 'care,home', "care\thome", 'a/b', '#1'] as $word) {
            $stopword = $this->stopword(['word' => $word]);
            $this->assertFalse($stopword->validate(), 'refused: ' . $word);
            $this->assertSame(['One word per entry.'], $stopword->getErrors('word'), $word);
        }
    }

    public function testAWordIsTrimmedAndLowerCase(): void
    {
        $stopword = $this->stopword(['word' => '  The ']);

        $this->assertTrue($stopword->validate());
        $this->assertSame('the', $stopword->word);
    }

    public function testLettersInAnyScriptMarksAndDigitsAreOneWord(): void
    {
        foreach (['ÉTÉ', 'straße', 'naïve', 'café', '2026', 'b2b', 'und'] as $word) {
            $this->assertTrue($this->stopword(['word' => $word])->validate(), 'accepted: ' . $word);
        }
    }

    public function testAWordFoldsAsTypesenseReadsItBack(): void
    {
        // Insights BR-4, BR-5: each pair as 30.0 returned it from GET /stopwords (probed 5 Nov 2026).
        $read = ['café' => 'cafe', 'naïve' => 'naive', 'straße' => 'strasse', 'søren' => 'soren', 'æble' => 'aeble', 'ÉCOLE' => 'ecole', 'ﬁne' => 'fine', '²' => '2', '٣' => '٣', 'The' => 'the'];

        foreach ($read as $word => $typesense) {
            $this->assertSame($typesense, Stopword::fold($word), $word);
        }

        $this->assertSame('café', Stopword::normalise('Café'), 'what is stored is never folded');
    }

    public function testAWordIsOneTo64Characters(): void
    {
        $this->assertTrue($this->stopword(['word' => str_repeat('a', 64)])->validate());
        $this->assertFalse($this->stopword(['word' => str_repeat('a', 65)])->validate());

        foreach (['', '   '] as $blank) {
            $stopword = $this->stopword(['word' => $blank]);
            $this->assertFalse($stopword->validate(), 'refused a blank');
            $this->assertArrayHasKey('word', $stopword->getErrors());
        }
    }

    public function testAWordIsKeptOncePerCollectionInAnyCase(): void
    {
        // TS-2 step 1: "  The " and "the" are stored once.
        $first = $this->save($this->stopword(['word' => '  The ']));

        $again = $this->stopword(['word' => 'the']);
        $this->assertFalse($again->validate());
        $this->assertSame(['“the” is already a stopword.'], $again->getErrors('word'));

        $this->assertTrue($this->stopword(['word' => 'THE', 'collection' => 'other'])->validate(), 'another collection');
        $this->assertTrue($first->validate(), 'a stopword does not clash with itself');
    }

    public function testTheTableRefusesADuplicateTheModelDidNotSee(): void
    {
        // TN-15: two editors validate at once; the unique key keeps one row.
        Db::insert(StopwordRecord::TABLE, ['collection' => 'content', 'word' => 'the']);

        $this->expectException(IntegrityException::class);
        Db::insert(StopwordRecord::TABLE, ['collection' => 'content', 'word' => 'the']);
    }

    public function testACollectionHoldsAtMostAThousandStopwords(): void
    {
        // TS-2 step 2.
        $now = Db::prepareDateForDb(new DateTime());
        $rows = [];
        for ($i = 1; $i <= Stopword::MAX_WORDS; $i++) {
            $rows[] = ['content', 'w' . $i, $now, $now, StringHelper::UUID()];
        }
        Db::batchInsert(StopwordRecord::TABLE, ['collection', 'word', 'dateCreated', 'dateUpdated', 'uid'], $rows);

        $extra = $this->stopword(['word' => 'another']);
        $this->assertFalse($extra->validate());
        $this->assertSame(['A collection can have at most 1000 stopwords.'], $extra->getErrors('word'));

        $existing = Stopword::fromRecord(StopwordRecord::findOne(['collection' => 'content', 'word' => 'w1']) ?? $this->fail('row w1'));
        $existing->word = 'renamed';
        $this->assertTrue($existing->validate(), 'an existing row is not refused by the limit');

        $this->assertTrue($this->stopword(['word' => 'another', 'collection' => 'other'])->validate(), 'the limit is per collection');
    }

    public function testAStopwordSurvivesTheTable(): void
    {
        $saved = $this->save($this->stopword(['word' => 'And']));

        $record = StopwordRecord::findOne($saved->id);
        $this->assertNotNull($record);
        $this->assertSame('and', $record->word);

        $loaded = Stopword::fromRecord($record);
        $this->assertSame('content', $loaded->collection);
        $this->assertSame('and', $loaded->word);
        $this->assertNotNull($loaded->uid);
        $this->assertNotNull($loaded->dateCreated);
        $this->assertSame(1, (int)(new Query())->from(StopwordRecord::TABLE)->count());
    }

    /**
     * @param array<string, mixed> $config
     */
    private function stopword(array $config = []): Stopword
    {
        return new Stopword($config + ['collection' => 'content', 'word' => 'the']);
    }

    private function save(Stopword $stopword): Stopword
    {
        $this->assertTrue($stopword->validate(), implode(' ', $stopword->getErrorSummary(true)));

        $record = new StopwordRecord();
        $stopword->populateRecord($record);
        $this->assertTrue($record->save());
        $stopword->id = $record->id;

        return $stopword;
    }
}
