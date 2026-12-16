<?php

declare(strict_types=1);

namespace Porta\Support;

use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Reads a JSON file into an array, tolerating a missing file, unreadable
 * contents or malformed JSON by returning null. Centralizes the
 * `json_decode(file_get_contents(...), true, …, JSON_THROW_ON_ERROR)` idiom that
 * was repeated across config/session/run loaders. {@see write()} is the same
 * service for the write half.
 */
final class JsonFile
{
    /**
     * @param string|null $error why decoding produced null, when it did — the decoder's own
     *                           reason ("Syntax error", …; from PHP 8.6 with the line:column it
     *                           stopped at) or the not-an-object case. Untouched when the file
     *                           is simply absent.
     *
     * @return array<mixed>|null decoded JSON object/array, or null when the file
     *                           is absent, invalid JSON, or not a JSON array/object
     */
    public static function read(string $path, ?string &$error = null): ?array
    {
        if (!\is_file($path)) {
            return null;
        }

        return self::decode((string) \file_get_contents($path), $error);
    }

    /**
     * {@see read()}'s decoding, for bytes from elsewhere than a local file: a
     * remote project's server.
     *
     * @param string|null $error why it decoded to null
     *
     * @return array<mixed>|null
     */
    public static function decode(string $bytes, ?string &$error = null): ?array
    {
        try {
            // A byte-order mark is not JSON, and json_decode rejects it; some
            // editors write one, and Porta's own hides it from the user.
            $bytes = \str_starts_with($bytes, "\u{FEFF}") ? \substr($bytes, offset: 3) : $bytes;
            /** @var array<array-key, mixed>|scalar|null $data */
            $data = \json_decode($bytes, associative: true, depth: 512, flags: \JSON_THROW_ON_ERROR);
            if (!\is_array($data)) {
                $error = 'the file is not a JSON object';
                $data = null;
            }
        } catch (\JsonException $e) {
            $error = $e->getMessage();
            $data = null;
        }

        return $data;
    }

    /**
     * Atomically write $data as pretty-printed JSON (unescaped slashes);
     * false when the encode or the write fails. Centralizes the write idiom
     * the persistence stores each hand-rolled — a spread that let two of them
     * ship catching only the IO half, where an unencodable payload (invalid
     * UTF-8 in a stored path) crashed instead of degrading. Best-effort by
     * design: a store that cannot persist keeps working from memory.
     *
     * @param array<array-key, mixed> $data
     */
    public static function write(Filesystem $fs, string $path, array $data): bool
    {
        return self::dump($fs, $path, $data, tail: '');
    }

    /**
     * {@see write()} for a file of Porta's own in the project $root, which is
     * not written through a link ({@see Files::throughLink()}), nor into a
     * project that is gone — moved or deleted while open, it was made again,
     * holding nothing but the file: false then, as for any write that fails.
     *
     * @param array<array-key, mixed> $data
     */
    public static function writeInProject(Filesystem $fs, string $root, string $path, array $data): bool
    {
        return \is_dir($root) && !Files::throughLink($root, $path) && self::write($fs, $path, $data);
    }

    /**
     * A file of JSON lines of Porta's own in the project, each decoded — one
     * that does not decode is no line: a write cut short, or a hand's.
     *
     * @return list<mixed>
     */
    public static function readLines(string $path): array
    {
        \set_error_handler(static fn (): bool => true); // unreadable: no lines, and no warning over the screen
        try {
            $lines = \is_file($path) ? \file($path, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) : false;
        } finally {
            \restore_error_handler();
        }

        return \array_map(
            static fn (string $line): mixed => \json_decode($line, associative: true, flags: \JSON_THROW_ON_ERROR),
            \array_values(\array_filter(false === $lines ? [] : $lines, \json_validate(...))),
        );
    }

    /**
     * Each of $lines appended to the file of JSON lines $path in the project
     * $root, as {@see writeInProject()} writes: never through a link. A write
     * that costs what it adds, not what the file holds — false when it fails.
     *
     * @param list<array<array-key, mixed>> $lines
     */
    public static function appendInProject(Filesystem $fs, string $root, string $path, array $lines): bool
    {
        \set_error_handler(static fn (): bool => true); // refused, or the disk full: false, and no warning over the screen
        try {
            $bytes = self::lines($lines);
            $here = \is_dir($root) && !Files::throughLink($root, $path);
            $here ? $fs->mkdir(\dirname($path)) : null;

            // Cut short — the disk full — is not written: the next line would be glued to the cut one, both lost.
            return $here && \strlen($bytes) === \file_put_contents($path, $bytes, flags: \FILE_APPEND | \LOCK_EX);
        } catch (\JsonException|IOExceptionInterface) {
            return false;
        } finally {
            \restore_error_handler();
        }
    }

    /**
     * The file of JSON lines $path written anew with $lines — atomically, as
     * {@see writeInProject()} — and removed when there are none.
     *
     * @param list<array<array-key, mixed>> $lines
     */
    public static function writeLinesInProject(Filesystem $fs, string $root, string $path, array $lines): bool
    {
        try {
            $bytes = self::lines($lines);
            $here = \is_dir($root) && !Files::throughLink($root, $path);
            [] === $lines ? self::removeInProject($fs, $root, $path) : null;
            $here && [] !== $lines ? $fs->dumpFile($path, $bytes) : null;

            return [] === $lines || $here;
        } catch (\JsonException|IOExceptionInterface) {
            return false;
        }
    }

    /**
     * @param list<array<array-key, mixed>> $lines
     *
     * @throws \JsonException
     */
    private static function lines(array $lines): string
    {
        return \implode('', \array_map(static fn (array $line): string => \json_encode($line, flags: \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES)."\n", $lines));
    }

    /** Remove what {@see writeInProject()} wrote — never through a link either, which would remove what it points into. */
    public static function removeInProject(Filesystem $fs, string $root, string $path): void
    {
        if (!Files::throughLink($root, $path)) {
            $fs->remove($path);
        }
    }

    /**
     * {@see write()} for a file a person edits too — `.porta.json`,
     * `composer.json` — which ends in a newline the way an editor leaves it,
     * so the next hand edit's diff is not a "no newline at end of file".
     *
     * And which keeps the shape the person gave it, so changing one setting
     * changes one line: an empty object the file had (`"env": {}`) stays an
     * object — decoded to an array, it would come back `[]`, which reads as a
     * list and which composer refuses — and the file's own indent stays its
     * own, where PHP only knows four spaces.
     *
     * @param array<array-key, mixed> $data
     */
    public static function writeEditable(Filesystem $fs, string $path, array $data): bool
    {
        $before = \is_file($path) ? (string) \file_get_contents($path) : '';
        try {
            $shape = self::node(\json_decode($before, associative: false, flags: \JSON_THROW_ON_ERROR));
        } catch (\JsonException) {
            $shape = null;
        }
        $m = [];
        $indent = 1 === \preg_match('/^\{\R([ \t]+)"/', $before, $m) ? $m[1] : '    ';

        return self::dump($fs, $path, self::shaped($data, $shape), \PHP_EOL, $indent);
    }

    /**
     * $data with an empty array turned back into an object wherever $shape —
     * the same document as it was decoded with objects — held one.
     *
     * @param array<array-key, mixed>|\stdClass|null $shape
     */
    private static function shaped(mixed $data, array|\stdClass|null $shape): mixed
    {
        return match (true) {
            [] === $data && $shape instanceof \stdClass => new \stdClass(),
            \is_array($data) => self::shapedChildren($data, $shape),
            default => $data,
        };
    }

    /**
     * @param array<array-key, mixed>          $data
     * @param array<array-key, mixed>|\stdClass|null $shape
     *
     * @return array<array-key, mixed>
     */
    private static function shapedChildren(array $data, array|\stdClass|null $shape): array
    {
        $children = $shape instanceof \stdClass ? \get_object_vars($shape) : $shape ?? [];
        foreach (\array_keys($data) as $key) {
            $data[$key] = self::shaped($data[$key], self::node($children[$key] ?? null));
        }

        return $data;
    }

    /**
     * A decoded value as {@see shaped()} walks it: what can hold children.
     *
     * @return array<array-key, mixed>|\stdClass|null
     */
    private static function node(mixed $value): array|\stdClass|null
    {
        return $value instanceof \stdClass || \is_array($value) ? $value : null;
    }

    private static function dump(Filesystem $fs, string $path, mixed $data, string $tail, string $indent = '    '): bool
    {
        try {
            $json = \json_encode($data, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES);
            if ('    ' !== $indent) {
                // Every line break in the output is structure — a newline in a
                // string is escaped — so each run of leading four-space steps is
                // one level deep.
                $json = (string) \preg_replace_callback('/^(?:    )+/m', static fn (array $m): string => \str_replace('    ', $indent, $m[0]), $json);
            }
            $fs->dumpFile($path, $json.$tail);
        } catch (IOExceptionInterface|\JsonException) {
            return false;
        }

        return true;
    }
}
