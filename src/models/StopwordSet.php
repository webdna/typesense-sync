<?php

namespace webdna\typesensesync\models;

use Closure;
use Craft;
use craft\base\Model;

/**
 * A stopword set as it lives on the Typesense server: a name, an optional locale and its words.
 *
 * The set is the server's, shared by every site and environment using it (BR-1), so this model is
 * only ever what an editor typed or what the server returned; nothing of it is stored in Craft.
 * Validation is BR-2's, and a refusal lists every reason at once.
 *
 * @since 1.2.0
 */
class StopwordSet extends Model
{
    /**
     * Typesense refuses an empty set, and the plugin caps one at this many words (BR-2).
     */
    public const MAX_WORDS = 1000;

    public const MAX_NAME_LENGTH = 64;

    public const MAX_LOCALE_LENGTH = 16;

    public const NAME_PATTERN = '/^[A-Za-z0-9_-]+$/';

    /**
     * The set's name on the server, as typed. It is the same set everywhere the server is used, so
     * it is never prefixed or renamed per environment.
     */
    public string $name = '';

    /**
     * As Typesense takes it, e.g. `en`; empty for none.
     */
    public string $locale = '';

    /**
     * Trimmed and lower case once validated, each once as Typesense folds it, in the order typed.
     *
     * @var string[]
     */
    public array $words = [];

    /**
     * True when saving would create the set, so its name must not be taken.
     */
    public bool $isNew = true;

    /**
     * Whether the server already holds a set by this name: `fn(string $name): bool`. Injected by
     * whoever saves (the server is asked there, never here). Null skips the check.
     */
    public ?Closure $nameTaken = null;

    /**
     * A set as `GET /stopwords` or `GET /stopwords/<name>` returns it: `{id, locale?, stopwords}`,
     * the second wrapped in `stopwords`. The locale is left out of the read when empty.
     *
     * @param array<string, mixed> $set
     */
    public static function fromServer(array $set): self
    {
        if (isset($set['stopwords']) && is_array($set['stopwords']) && isset($set['stopwords']['id'])) {
            $set = $set['stopwords'];
        }

        return new self([
            'name' => (string)($set['id'] ?? ''),
            'locale' => (string)($set['locale'] ?? ''),
            'words' => array_values(array_map('strval', (array)($set['stopwords'] ?? []))),
            'isNew' => false,
        ]);
    }

    /**
     * The body of `PUT /stopwords/<name>`. A PUT replaces the whole set, locale included, so the
     * locale is always sent when there is one (probed 6 Nov 2026).
     *
     * @return array{stopwords: string[], locale?: string}
     */
    public function toServer(): array
    {
        $body = ['stopwords' => array_values($this->words)];

        if ($this->locale !== '') {
            $body['locale'] = $this->locale;
        }

        return $body;
    }

    /**
     * Words from the form's textarea (one per line) or a list: trimmed, lower case, blanks dropped,
     * each kept once as Typesense will keep it. With no locale or `en` the server folds to ASCII,
     * so *café* and *cafe* are one word; in another locale it keeps the accents, so they are two
     * (probed 6 Nov 2026).
     *
     * @return string[]
     */
    public static function normaliseWords(mixed $words, string $locale = ''): array
    {
        $lines = is_array($words) ? $words : preg_split('/\R/u', (string)$words);
        $folds = self::foldsToAscii($locale);
        $kept = [];

        foreach ($lines ?: [] as $line) {
            $word = Stopword::normalise($line);

            if ($word !== '') {
                $kept[$folds ? Stopword::fold($word) : $word] ??= $word;
            }
        }

        return array_values($kept);
    }

    /**
     * Whether 30.0 folds a set's words to ASCII: only with no locale or `en` (probed 6 Nov 2026).
     */
    public static function foldsToAscii(string $locale): bool
    {
        return in_array(strtolower(trim($locale)), ['', 'en'], true);
    }

    /**
     * The set as a failed save's JSON gives it back: never the injected name check.
     *
     * @return array<int|string, string|callable>
     */
    public function fields(): array
    {
        $fields = parent::fields();
        unset($fields['nameTaken']);

        return $fields;
    }

    public function attributeLabels(): array
    {
        return [
            'name' => Craft::t('typesense-sync', 'Name'),
            'locale' => Craft::t('typesense-sync', 'Locale'),
            'words' => Craft::t('typesense-sync', 'Words'),
        ];
    }

    /**
     * @return array<int, array<int|string, mixed>>
     */
    protected function defineRules(): array
    {
        return [
            [['name', 'locale'], 'trim'],
            [['words'], 'filter', 'filter' => fn(mixed $words): array => self::normaliseWords($words, $this->locale)],
            [['name'], 'required'],
            // Only a new name is BR-2's to judge: an existing set keeps the name the server holds,
            // which a set made outside the plugin may have chosen otherwise, and stays editable.
            [['name'], 'string', 'max' => self::MAX_NAME_LENGTH, 'when' => fn() => $this->isNew],
            [['name'], 'match', 'pattern' => self::NAME_PATTERN, 'when' => fn() => $this->isNew, 'message' => Craft::t('typesense-sync', 'A set’s name can use only letters, numbers, underscores and hyphens.')],
            [['name'], 'validateNameFree'],
            [['locale'], 'string', 'max' => self::MAX_LOCALE_LENGTH],
            [['words'], 'validateWords', 'skipOnEmpty' => false],
        ];
    }

    /**
     * BR-2: creating a set under a name the server already holds is refused; an edit keeps its name.
     */
    public function validateNameFree(string $attribute): void
    {
        if ($this->isNew && $this->nameTaken !== null && ($this->nameTaken)($this->name)) {
            $this->addError($attribute, Craft::t('typesense-sync', 'A set named {name} already exists.', ['name' => $this->name]));
        }
    }

    /**
     * BR-2: 1 to {@see MAX_WORDS} words, each one word of letters, marks and digits, at most
     * {@see Stopword::MAX_LENGTH} characters. Every refused word is named.
     */
    public function validateWords(string $attribute): void
    {
        if ($this->words === []) {
            $this->addError($attribute, Craft::t('typesense-sync', 'A set needs at least one word.'));

            return;
        }

        if (count($this->words) > self::MAX_WORDS) {
            $this->addError($attribute, Craft::t('typesense-sync', 'A set can have at most {max} words.', ['max' => self::MAX_WORDS]));
        }

        foreach ($this->words as $word) {
            if (!preg_match(Stopword::WORD_PATTERN, $word)) {
                $this->addError($attribute, Craft::t('typesense-sync', '“{word}”: One word per entry.', ['word' => $word]));
            } elseif (mb_strlen($word) > Stopword::MAX_LENGTH) {
                $this->addError($attribute, Craft::t('typesense-sync', '“{word}”: A word can be at most {max} characters.', ['word' => $word, 'max' => Stopword::MAX_LENGTH]));
            }
        }
    }
}
