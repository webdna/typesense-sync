<?php

namespace webdna\typesensesync\tests\unit\services;

use Codeception\Test\Unit;
use webdna\typesensesync\services\Rules;

/**
 * Comparing what Typesense holds with what a push would send (BR-14). The retrieved shapes are
 * the ones Typesense 30.0 answers with: it fills in `remove_matched_tokens: false` on a curation
 * item and `root: ""` on an all-equal synonym item.
 */
class RulesTest extends Unit
{
    public function testARetrievedItemEqualsTheOneSent(): void
    {
        $sent = [
            'id' => 'rule-0001',
            'rule' => ['query' => 'garden', 'match' => 'exact'],
            'includes' => [['id' => '2', 'position' => 1]],
            'excludes' => [['id' => '3']],
            'filter_curated_hits' => true,
            'stop_processing' => true,
        ];
        $retrieved = [
            'excludes' => [['id' => '3']],
            'filter_curated_hits' => true,
            'id' => 'rule-0001',
            'includes' => [['id' => '2', 'position' => 1]],
            'remove_matched_tokens' => false,
            'rule' => ['match' => 'exact', 'query' => 'garden'],
            'stop_processing' => true,
        ];

        $this->assertSame(0, Rules::countDiffering([$sent], [$retrieved]));
        $this->assertSame(0, Rules::countDiffering(
            [['id' => 'synonym-0001', 'synonyms' => ['care home', 'nursing home']]],
            [['id' => 'synonym-0001', 'root' => '', 'synonyms' => ['care home', 'nursing home']]],
        ));
    }

    public function testChangedMissingAndExtraItemsEachCountOnce(): void
    {
        $wanted = [
            ['id' => 'synonym-0001', 'synonyms' => ['a', 'b']],
            ['id' => 'synonym-0002', 'synonyms' => ['c', 'd']],
        ];

        $this->assertSame(1, Rules::countDiffering($wanted, [$wanted[0]]), 'missing');
        $this->assertSame(1, Rules::countDiffering([$wanted[0]], $wanted), 'extra');
        $this->assertSame(1, Rules::countDiffering($wanted, [$wanted[0], ['id' => 'synonym-0002', 'synonyms' => ['d', 'c']]]), 'order of words');
        $this->assertSame(2, Rules::countDiffering($wanted, []));
    }

    public function testADashboardEditThatSwitchesSomethingOffIsADifference(): void
    {
        $sent = ['id' => 'rule-0001', 'rule' => ['query' => 'a', 'match' => 'exact'], 'excludes' => [['id' => '1']], 'filter_curated_hits' => true, 'stop_processing' => true];

        $this->assertSame(1, Rules::countDiffering([$sent], [['filter_curated_hits' => false] + $sent]));
        $this->assertSame(1, Rules::countDiffering([$sent], [['replace_query' => 'b'] + $sent]));
    }

    public function testAlsoMatchSynonymsIsComparedOnlyWhereTheServerReportsIt(): void
    {
        $sent = ['id' => 'rule-0001', 'rule' => ['query' => 'care home', 'match' => 'exact', 'synonyms' => true], 'excludes' => [['id' => '1']], 'filter_curated_hits' => true, 'stop_processing' => true];
        $off = ['rule' => ['query' => 'care home', 'match' => 'exact']] + $sent;
        $read = fn(bool $synonyms) => ['rule' => ['match' => 'exact', 'query' => 'care home', 'stem' => false, 'synonyms' => $synonyms]] + $sent;

        // 30.0 honours the option but leaves it out of a read (BR-23).
        $this->assertSame(0, Rules::countDiffering([$sent], [$off]));

        // 30.2 reports it, with stem.
        $this->assertSame(0, Rules::countDiffering([$sent], [$read(true)]));
        $this->assertSame(0, Rules::countDiffering([$off], [$read(false)]));

        // TN-17: switched off in a 30.2 dashboard, or on where Craft has it off.
        $this->assertSame(1, Rules::countDiffering([$sent], [$read(false)]));
        $this->assertSame(1, Rules::countDiffering([$off], [$read(true)]));
    }

    public function testStopwordsCompareAsWordsWhateverTheCaseOrderOrPlaceholder(): void
    {
        // Insights BR-4: 30.0 reads a list back lower case, each word once, in its own order.
        $this->assertSame(0, Rules::countDifferingWords(['near', 'the'], ['the', 'near']));
        $this->assertSame(0, Rules::countDifferingWords(['near', 'the'], ['The', 'near', 'the']));
        // The placeholder an empty list is pushed as is never a word.
        $this->assertSame(0, Rules::countDifferingWords([Rules::EMPTY_STOPWORD], []));
        $this->assertSame(0, Rules::countDifferingWords([], [Rules::EMPTY_STOPWORD]));
        $this->assertSame(1, Rules::countDifferingWords([Rules::EMPTY_STOPWORD], ['the']));
        // One missing and one extra are two differences.
        $this->assertSame(2, Rules::countDifferingWords(['near', 'the'], ['the', 'please']));
        // 30.0 folds what it keeps: Craft's "café" is Typesense's "cafe", in step.
        $this->assertSame(0, Rules::countDifferingWords(['café', 'straße'], ['cafe', 'strasse']));
        $this->assertSame(2, Rules::countDifferingWords(['café'], ['cafes']));
    }

    public function testAStopwordsSetStateCountsWords(): void
    {
        $row = ['state' => Rules::STATE_OUT_OF_STEP, 'exists' => true, 'linked' => true, 'differs' => 2, 'message' => null];

        $this->assertSame('2 words differ', Rules::describeState($row, Rules::KIND_STOPWORDS));
        $this->assertSame('2 items differ', Rules::describeState($row, Rules::KIND_SYNONYMS));
        $this->assertSame('2 items differ', Rules::describeState($row));
    }

    public function testStopwordsHaveNoOrder(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Rules())->reorder(Rules::KIND_STOPWORDS, 'content', [1, 2]);
    }
}
