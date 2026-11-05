<?php

namespace webdna\typesensesync\models;

use Craft;
use craft\base\Model;
use DateTime;
use webdna\typesensesync\records\StopwordRecord;

/**
 * A word a collection's searches ignore ("the", "and").
 *
 * Typesense drops a stopword from the search before matching. It ignores single words only and
 * splits a phrase into its words, dropping each, so a stopword is exactly one word (BR-2).
 *
 * @since 1.2.0
 */
class Stopword extends Model
{
    /**
     * Most stopwords one collection may have (BR-2).
     */
    public const MAX_WORDS = 1000;

    public const MAX_LENGTH = 64;

    /**
     * Letters, combining marks and digits only. Whitespace or punctuation would make Typesense
     * split or alter the word, so it would no longer match what the editor typed.
     */
    public const WORD_PATTERN = '/^[\p{L}\p{M}\p{N}]+$/u';

    public ?int $id = null;

    /**
     * The collection's handle from config.
     */
    public string $collection = '';

    /**
     * Trimmed and lower case once validated.
     */
    public string $word = '';

    public ?DateTime $dateCreated = null;

    public ?DateTime $dateUpdated = null;

    public ?string $uid = null;

    public static function fromRecord(StopwordRecord $record): self
    {
        return new self($record->getAttributes());
    }

    public function populateRecord(StopwordRecord $record): void
    {
        $record->collection = $this->collection;
        $record->word = $this->word;
    }

    /**
     * Trimmed and lower case: the form a stopword is stored in (BR-2). Compare with Typesense's
     * copy through {@see fold()}.
     */
    public static function normalise(mixed $word): string
    {
        return mb_strtolower(trim((string)$word));
    }

    /**
     * The word as Typesense reads it back, for comparing only, never for storing (BR-4, BR-5).
     *
     * 30.0 folds a stopword before keeping it: compatibility forms and Latin letters become plain
     * ASCII (café → cafe, straße → strasse, ² → 2), other scripts stay as they are. Without the
     * fold, a set holding "café" would never read as in step with Craft's row.
     *
     * @since 1.2.0
     */
    public static function fold(mixed $word): string
    {
        $word = self::normalise($word);

        if (class_exists(\Normalizer::class)) {
            $word = (string)\Normalizer::normalize($word, \Normalizer::FORM_KC);
        }

        $latinAscii = class_exists(\Transliterator::class) ? \Transliterator::create('Latin-ASCII') : null;

        return $latinAscii !== null ? self::normalise($latinAscii->transliterate($word)) : $word;
    }

    public function attributeLabels(): array
    {
        return [
            'word' => Craft::t('typesense-sync', 'Word'),
        ];
    }

    /**
     * @return array<int, array<int|string, mixed>>
     */
    protected function defineRules(): array
    {
        return [
            [['collection'], 'trim'],
            [['word'], 'filter', 'filter' => [self::class, 'normalise']],
            [['collection', 'word'], 'required'],
            [['collection'], 'string', 'max' => 64],
            [['word'], 'string', 'max' => self::MAX_LENGTH],
            [['word'], 'match', 'pattern' => self::WORD_PATTERN, 'message' => Craft::t('typesense-sync', 'One word per entry.')],
            [['word'], 'validateUniqueWord'],
            [['word'], 'validateWordLimit'],
        ];
    }

    /**
     * BR-2: each word once per collection. The table's unique key backs this up when two editors
     * add the same word at once (TN-15).
     */
    public function validateUniqueWord(string $attribute): void
    {
        $taken = StopwordRecord::find()->where(['collection' => $this->collection, 'word' => $this->word]);

        if ($this->id !== null) {
            $taken->andWhere(['not', ['id' => $this->id]]);
        }

        if ($taken->exists()) {
            $this->addError($attribute, Craft::t('typesense-sync', '“{word}” is already a stopword.', ['word' => $this->word]));
        }
    }

    /**
     * BR-2: at most {@see MAX_WORDS} per collection. An existing row is never refused by it.
     */
    public function validateWordLimit(string $attribute): void
    {
        if ($this->id !== null) {
            return;
        }

        if ((int)StopwordRecord::find()->where(['collection' => $this->collection])->count() >= self::MAX_WORDS) {
            $this->addError($attribute, Craft::t('typesense-sync', 'A collection can have at most {max} stopwords.', ['max' => self::MAX_WORDS]));
        }
    }
}
