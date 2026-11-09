<?php

namespace webdna\typesensesync\helpers;

use Throwable;
use webdna\typesensesync\models\Settings;

/**
 * The one scrubber every schema and Typesense message passes before it reaches output: a log line,
 * an exception message, the console, the utility (semantic search spec BR-4).
 *
 * The secrets are the resolved provider keys of every collection that declares `semantic`. Each is
 * replaced by `••••` and its last four characters, the form `Settings::getMaskedApiKey()` shows the
 * admin key in. Typesense 30.0 echoes the key in a refused create or alter (the provider's message
 * quoted whole) and in a document's `embedding_error`; its own read-back masks it as the first five
 * characters and then stars, which gives away five characters and the length, so that form is
 * replaced too.
 *
 * Only the key sent to Typesense keeps the real value. The rules, presets, stopwords and analytics
 * endpoints are never sent a provider key, so their messages cannot echo one and do not pass here.
 *
 * @since 1.3.0
 */
final class Secrets
{
    /**
     * The resolved provider key of every collection that declares `semantic`, longest first.
     * Never throws: a configuration that cannot be read has no keys to hide yet.
     *
     * @return list<string>
     */
    public static function keys(Settings $settings): array
    {
        try {
            $configs = $settings->getCollectionConfigs();
        } catch (Throwable) {
            return [];
        }

        $keys = [];

        foreach ($configs as $config) {
            $key = $config->semantic?->getApiKey() ?? '';

            if ($key !== '') {
                $keys[$key] = strlen($key);
            }
        }

        arsort($keys);

        return array_map('strval', array_keys($keys));
    }

    /**
     * A key as output may show it: `••••` and its last four characters, none of a short one.
     */
    public static function mask(string $key): string
    {
        if ($key === '') {
            return '';
        }

        return strlen($key) <= 4 ? '••••' : '••••' . substr($key, -4);
    }

    /**
     * Text with every provider key of these settings masked.
     */
    public static function scrub(string $text, Settings $settings): string
    {
        return self::scrubWith($text, self::keys($settings));
    }

    /**
     * @param list<string> $keys
     */
    public static function scrubWith(string $text, array $keys): string
    {
        $map = self::replacements($keys);

        // strtr() tries the longest match first and never rescans what it wrote, so a key that
        // contains another is replaced whole.
        return $map === [] ? $text : strtr($text, $map);
    }

    /**
     * An array (a schema, a payload, a result) with every string key and value scrubbed.
     *
     * @param array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    public static function scrubArray(array $value, Settings $settings): array
    {
        return self::scrubArrayWith($value, self::keys($settings));
    }

    /**
     * @param array<array-key, mixed> $value
     * @param list<string> $keys
     * @return array<array-key, mixed>
     */
    public static function scrubArrayWith(array $value, array $keys): array
    {
        if (self::replacements($keys) === []) {
            return $value;
        }

        $scrubbed = [];

        foreach ($value as $name => $item) {
            $name = is_string($name) ? self::scrubWith($name, $keys) : $name;
            $scrubbed[$name] = match (true) {
                is_string($item) => self::scrubWith($item, $keys),
                is_array($item) => self::scrubArrayWith($item, $keys),
                default => $item,
            };
        }

        return $scrubbed;
    }

    /**
     * The exception to chain behind a scrubbed one: itself, or null when any message in its chain
     * holds a key. A failed queue job logs the whole chain, previous exceptions included, so a
     * raw Typesense refusal kept as the cause would print the key the message hid.
     *
     * @param list<string> $keys
     */
    public static function causeWith(Throwable $e, array $keys): ?Throwable
    {
        for ($link = $e; $link !== null; $link = $link->getPrevious()) {
            if (self::scrubWith($link->getMessage(), $keys) !== $link->getMessage()) {
                return null;
            }
        }

        return $e;
    }

    public static function cause(Throwable $e, Settings $settings): ?Throwable
    {
        return self::causeWith($e, self::keys($settings));
    }

    /**
     * Every form a key can take in a message, mapped to its mask: as sent, JSON-escaped (a
     * provider's quoted body), URL-encoded, and as the server's read-back masks it.
     *
     * @param list<string> $keys
     * @return array<string, string>
     */
    private static function replacements(array $keys): array
    {
        $map = [];

        foreach ($keys as $key) {
            if ($key === '') {
                continue;
            }

            $mask = self::mask($key);
            $forms = [$key, substr((string)json_encode($key, JSON_UNESCAPED_UNICODE), 1, -1), rawurlencode($key)];

            if (strlen($key) > 5) {
                $forms[] = substr($key, 0, 5) . str_repeat('*', strlen($key) - 5);
            }

            foreach ($forms as $form) {
                $map[$form] ??= $mask;
            }
        }

        return $map;
    }
}
