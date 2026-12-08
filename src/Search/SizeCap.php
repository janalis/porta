<?php

declare(strict_types=1);

namespace Porta\Search;

/**
 * The largest file the built-in engine reads, and the text files past it a
 * search passed over, by root-relative path: said, so a hit in a large file
 * is not taken for absent. Not one with a NUL in its first 8 KiB, binary,
 * which grep passes over too; nor one a scope names, read whole; nor one a
 * grep that stopped short listed lines of, read as far as it got — one it
 * read without a hit before it stopped cannot be told apart. Only those
 * walked before the list filled.
 */
final class SizeCap
{
    /** 1 MiB. */
    public const int MAX_BYTES = 1_048_576;

    /** How far into a file a NUL makes it binary, as grep reads one. */
    private const int BINARY_PROBE = 8192;

    /** @var array<string, true> */
    private array $passed = [];

    /** Whether the built-in engine reads $file: not past the cap. */
    public static function admits(\SplFileInfo $file): bool
    {
        return (int) $file->getSize() <= self::MAX_BYTES;
    }

    /** A new search: nothing passed over yet. */
    public function clear(): void
    {
        $this->passed = [];
    }

    /** $file, at $rel, walked: kept as passed over if it is text past the cap, and one the mask lets in ($masked). */
    // @mago-expect lint:no-boolean-flag-parameter -- whether the mask lets the file in is the one fact the walk adds
    public function walked(string $rel, \SplFileInfo $file, bool $masked): void
    {
        if ($masked && !self::admits($file) && $file->isReadable() && !\str_contains((string) \file_get_contents($file->getPathname(), length: self::BINARY_PROBE), needle: "\0")) {
            $this->passed[$rel] = true;
        }
    }

    /**
     * $rel, as the scopes go: read whole once one named it, whichever came first ($seen: those read).
     *
     * @param array<string, bool> $seen
     */
    public function reached(string $rel, array $seen): void
    {
        if ($seen[$rel] ?? false) {
            unset($this->passed[$rel]);
        }
    }

    /** @param list<array{path: string, line: int, text: string, ranges: list<array{start: int, length: int}>}> $listed a grep that stopped short's lines: their files read as far as it got */
    public function listed(array $listed): void
    {
        $this->passed = \array_diff_key($this->passed, \array_flip(\array_column($listed, 'path')));
    }

    public function count(): int
    {
        return \count($this->passed);
    }
}
