<?php

namespace webdna\typesensesync\models;

/**
 * What a stopword is: one word a search ignores ("the", "and"), and the forms it is compared in.
 *
 * Typesense drops a stopword from the search before matching. It ignores single words only and
 * splits a phrase into its words, dropping each, so a stopword is exactly one word (BR-2). The
 * words themselves live in a {@see StopwordSet} on the server; nothing here is stored.
 *
 * @since 1.2.0
 */
final class Stopword
{
    public const MAX_LENGTH = 64;

    /**
     * Letters, combining marks and digits only. Whitespace or punctuation would make Typesense
     * split or alter the word, so it would no longer match what the editor typed.
     */
    public const WORD_PATTERN = '/^[\p{L}\p{M}\p{N}]+$/u';

    /**
     * Trimmed and lower case: the form an editor's word is sent in (BR-2). Compare with the
     * server's copy through {@see fold()}.
     */
    public static function normalise(mixed $word): string
    {
        return mb_strtolower(trim((string)$word));
    }

    /**
     * The word as Typesense reads it back, for comparing only, never for sending (BR-1, BR-2).
     *
     * 30.0 folds a stopword before keeping it: compatibility forms and Latin letters become plain
     * ASCII (café → cafe, straße → strasse, ² → 2), other scripts stay as they are. So *café* and
     * *cafe* are one word.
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
}
