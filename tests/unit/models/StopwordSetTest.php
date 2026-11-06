<?php

namespace webdna\typesensesync\tests\unit\models;

use Codeception\Test\Unit;
use webdna\typesensesync\models\StopwordSet;

/**
 * A stopword set's validation (BR-2, TS-2 at the model) and its shape on the Typesense server.
 */
class StopwordSetTest extends Unit
{
    public function testAValidSetIsTrimmedLowerCaseAndEachWordOnce(): void
    {
        $set = $this->set(['name' => ' care_words ', 'locale' => ' en ', 'words' => ["  The ", '', 'near', 'THE', "please\r", '   ']]);

        $this->assertTrue($set->validate(), json_encode($set->getErrors()) ?: '');
        $this->assertSame('care_words', $set->name);
        $this->assertSame('en', $set->locale);
        $this->assertSame(['the', 'near', 'please'], $set->words);
    }

    public function testWordsComeOnePerLineFromTheForm(): void
    {
        $this->assertSame(['the', 'near', 'please'], StopwordSet::normaliseWords("the\nnear\r\n\nPlease\n"));
    }

    public function testWordsCollapseAsTypesenseFoldsThem(): void
    {
        // 30.0 reads café back as cafe (profile Traps), so the two are one word; the first typed is kept.
        $this->assertSame(['café', 'straße'], StopwordSet::normaliseWords(['café', 'Cafe', 'straße', 'strasse']));
        $this->assertSame(['café', 'straße'], StopwordSet::normaliseWords(['café', 'Cafe', 'straße', 'strasse'], 'EN'));
    }

    public function testInAnotherLocaleAccentedWordsStayApart(): void
    {
        // Probed 6 Nov 2026: with `fr` or `de`, 30.0 keeps café and cafe as two words.
        $this->assertSame(['café', 'cafe'], StopwordSet::normaliseWords(['café', 'Cafe', 'CAFÉ'], 'fr'));

        $set = new StopwordSet(['name' => 'mots', 'locale' => 'fr', 'words' => ['Café', 'cafe']]);
        $this->assertTrue($set->validate());
        $this->assertSame(['café', 'cafe'], $set->words, 'the model collapses as the set’s own locale does');
    }

    public function testAPhraseIsRefusedAndEveryRefusedWordIsNamed(): void
    {
        // TS-2 / AC-2: "care home" is two words; nothing is accepted in part.
        $set = $this->set(['words' => ['the', 'care home', 'care-home', 'near']]);

        $this->assertFalse($set->validate());
        $this->assertSame(['“care home”: One word per entry.', '“care-home”: One word per entry.'], $set->getErrors('words'));
    }

    public function testAWordIsAtMost64Characters(): void
    {
        $this->assertTrue($this->set(['words' => [str_repeat('a', 64)]])->validate());

        $set = $this->set(['words' => [str_repeat('a', 65)]]);
        $this->assertFalse($set->validate());
        $this->assertStringContainsString('A word can be at most 64 characters.', $set->getErrors('words')[0]);
    }

    public function testAnEmptySetIsRefused(): void
    {
        // Typesense refuses `stopwords: []` (probed 5 Nov 2026).
        foreach ([[], ['', '  ']] as $words) {
            $set = $this->set(['words' => $words]);
            $this->assertFalse($set->validate());
            $this->assertSame(['A set needs at least one word.'], $set->getErrors('words'));
        }
    }

    public function testASetHoldsAtMost1000Words(): void
    {
        $words = array_map(fn(int $i) => 'w' . $i, range(1, 1000));
        $this->assertTrue($this->set(['words' => $words])->validate());

        $set = $this->set(['words' => [...$words, 'w1001']]);
        $this->assertFalse($set->validate());
        $this->assertSame(['A set can have at most 1000 words.'], $set->getErrors('words'));
    }

    public function testANameIsLettersDigitsUnderscoresAndHyphensUpTo64(): void
    {
        foreach (['common_en', 'care-words', 'A1', str_repeat('n', 64)] as $name) {
            $this->assertTrue($this->set(['name' => $name])->validate(), 'accepted: ' . $name);
        }

        foreach (['', 'care words', 'care.words', 'café', 'a/b', str_repeat('n', 65)] as $name) {
            $set = $this->set(['name' => $name]);
            $this->assertFalse($set->validate(), 'refused: ' . $name);
            $this->assertNotEmpty($set->getErrors('name'), $name);
        }

        // An existing set keeps the server's name, which one made elsewhere may have chosen otherwise
        // (insights 1.9: such a set stays editable).
        foreach (['care words', 'care.words', str_repeat('n', 65)] as $name) {
            $this->assertTrue($this->set(['name' => $name, 'isNew' => false])->validate(), 'an edit: ' . $name);
        }

        $this->assertFalse($this->set(['name' => '', 'isNew' => false])->validate(), 'a name is still required');
    }

    public function testTheInjectedNameCheckIsNeverInTheArray(): void
    {
        $this->assertArrayNotHasKey('nameTaken', $this->set(['nameTaken' => fn() => false])->toArray());
    }

    public function testALocaleIsOptionalAndAtMost16Characters(): void
    {
        $this->assertTrue($this->set(['locale' => ''])->validate());
        $this->assertTrue($this->set(['locale' => str_repeat('x', 16)])->validate());
        $this->assertFalse($this->set(['locale' => str_repeat('x', 17)])->validate());
    }

    public function testCreatingUnderATakenNameIsRefusedAndAnEditKeepsItsName(): void
    {
        $asked = [];
        $taken = function(string $name) use (&$asked): bool {
            $asked[] = $name;

            return $name === 'common_en';
        };

        $new = $this->set(['name' => 'common_en', 'nameTaken' => $taken]);
        $this->assertFalse($new->validate());
        $this->assertSame(['A set named common_en already exists.'], $new->getErrors('name'));

        $this->assertTrue($this->set(['name' => 'care_words', 'nameTaken' => $taken])->validate());
        $this->assertTrue($this->set(['name' => 'common_en', 'isNew' => false, 'nameTaken' => $taken])->validate(), 'an edit');
        $this->assertSame(['common_en', 'care_words'], $asked, 'the server is asked only for a new set');
    }

    public function testEveryReasonIsListedAtOnce(): void
    {
        $set = $this->set(['name' => 'bad name', 'locale' => str_repeat('x', 17), 'words' => ['care home']]);

        $this->assertFalse($set->validate());
        $this->assertSame(['name', 'locale', 'words'], array_keys($set->getErrors()));
    }

    public function testItReadsBothServerShapes(): void
    {
        // GET /stopwords lists bare sets; GET /stopwords/<name> wraps one (probed 6 Nov 2026).
        $listed = StopwordSet::fromServer(['id' => 'common_en', 'locale' => 'en', 'stopwords' => ['the', 'a']]);
        $this->assertSame(['common_en', 'en', ['the', 'a'], false], [$listed->name, $listed->locale, $listed->words, $listed->isNew]);

        $one = StopwordSet::fromServer(['stopwords' => ['id' => 'care_words', 'stopwords' => ['near']]]);
        $this->assertSame(['care_words', '', ['near']], [$one->name, $one->locale, $one->words], 'an empty locale is left out of the read');
    }

    public function testItWritesThePutBodyWithItsLocale(): void
    {
        // A PUT replaces the whole set, locale included: leaving it out would drop it.
        $this->assertSame(['stopwords' => ['the'], 'locale' => 'en'], $this->set(['words' => ['the'], 'locale' => 'en'])->toServer());
        $this->assertSame(['stopwords' => ['the']], $this->set(['words' => ['the']])->toServer());
    }

    /**
     * @param array<string, mixed> $config
     */
    private function set(array $config): StopwordSet
    {
        return new StopwordSet($config + ['name' => 'care_words', 'words' => ['the']]);
    }
}
