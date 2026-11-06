<?php

namespace webdna\typesensesync\tests\unit\models;

use Codeception\Test\Unit;
use webdna\typesensesync\models\Stopword;

/**
 * What a stopword is (BR-2): one word, and the forms it is sent and compared in. A set's validation
 * of its words is `StopwordSetTest`'s.
 */
class StopwordTest extends Unit
{
    public function testAPhraseOrAPunctuatedWordIsNotOneWord(): void
    {
        // TS-2 step 1: Typesense would split or alter each of these.
        foreach (['care home', 'care-home', "o'clock", 'care.home', 'care,home', "care\thome", 'a/b', '#1', ''] as $word) {
            $this->assertSame(0, preg_match(Stopword::WORD_PATTERN, $word), 'refused: ' . $word);
        }
    }

    public function testLettersInAnyScriptMarksAndDigitsAreOneWord(): void
    {
        foreach (['été', 'straße', 'naïve', 'café', '2026', 'b2b', 'und', '٣'] as $word) {
            $this->assertSame(1, preg_match(Stopword::WORD_PATTERN, $word), 'accepted: ' . $word);
        }
    }

    public function testAWordIsSentTrimmedAndLowerCase(): void
    {
        $this->assertSame('the', Stopword::normalise('  The '));
        $this->assertSame('café', Stopword::normalise('Café'), 'what is sent is never folded');
    }

    public function testAWordFoldsAsTypesenseReadsItBack(): void
    {
        // Insights BR-1, BR-2: each pair as 30.0 returned it from GET /stopwords (probed 5 Nov 2026).
        $read = ['café' => 'cafe', 'naïve' => 'naive', 'straße' => 'strasse', 'søren' => 'soren', 'æble' => 'aeble', 'ÉCOLE' => 'ecole', 'ﬁne' => 'fine', '²' => '2', '٣' => '٣', 'The' => 'the'];

        foreach ($read as $word => $typesense) {
            $this->assertSame($typesense, Stopword::fold($word), $word);
        }
    }
}
