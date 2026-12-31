<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Source;

use Porta\DiffPlugin\DiffDocument;
use Porta\ReviewPlugin\Editor\LineTranslator;
use Porta\ReviewPlugin\Model\Anchor;
use Porta\ReviewPlugin\Model\ChangedFile;
use Porta\ReviewPlugin\Model\Changeset;
use Porta\ReviewPlugin\Model\Side;
use Porta\ReviewPlugin\Model\Thread;
use Porta\Support\Files;

/**
 * The files a review talks about and the changeset does not hold — a local
 * review of code that is committed already, a comment on a file nobody
 * touched — each as the lines around its conversations: from the working copy
 * when that is what the changeset shows, else from the commit under review. The
 * working copy may have other code on those lines, and a comment on one of them
 * would go to the commit's.
 */
final class ThreadContext
{
    /** Lines shown above and below the one a conversation is on. */
    private const int AROUND = 5;

    /**
     * @param list<Thread> $threads
     *
     * @return list<ChangedFile>
     */
    public static function files(string $root, Changeset $changeset, array $threads): array
    {
        /** @var array<array-key, non-empty-list<Thread>> $byPath a path spelled like a number is an int as a key */
        $byPath = [];
        foreach ($threads as $thread) {
            if (null !== $changeset->fileOf($thread->anchor)) {
                continue;
            }
            $byPath[$thread->anchor->path][] = $thread;
        }
        $files = [];
        foreach ($byPath as $path => $on) {
            $path = (string) $path;
            $lines = $changeset->live ? self::linesOf($root, $path) : $changeset->texts[$path] ?? [];
            // A picture has no lines to show.
            $binary = \array_any($lines, static fn (string $line): bool => \str_contains($line, "\0"));
            $patch = $binary ? '' : self::patch($lines, $on);
            $files[] = new ChangedFile($path, ChangedFile::UNCHANGED, DiffDocument::parse($patch), \hash('sha256', $patch));
        }

        return $files;
    }

    /**
     * $threads with each anchor on the line its text is on now, in the working
     * copy: from the whole file, since the few lines a diff shows would offer
     * another `}` for the one that is meant. One whose text is gone keeps its line.
     *
     * @param list<Thread> $threads
     *
     * @return list<Thread>
     */
    public static function whereTheyAre(string $root, array $threads): array
    {
        $lines = [];

        return \array_map(static function (Thread $thread) use ($root, &$lines): Thread {
            $anchor = $thread->anchor;
            if (null === $anchor->lineText || Side::Old === $anchor->side) {
                return $thread;
            }
            $lines[$anchor->path] ??= self::linesOf($root, $anchor->path);
            $line = LineTranslator::byText($lines[$anchor->path], $anchor->line, $anchor->lineText) ?? $anchor->line;

            return $thread->at(new Anchor($anchor->path, $line, $anchor->side, $anchor->lineText));
        }, $threads);
    }

    /** @return list<string> */
    private static function linesOf(string $root, string $path): array
    {
        // A review names files of the project; one that climbs out of it names none.
        $text = \in_array('..', \explode('/', $path), strict: true) ? '' : Files::read($root.'/'.$path);

        return '' === $text ? [] : \explode("\n", \str_ends_with($text, "\n") ? \substr($text, offset: 0, length: -1) : $text);
    }

    /**
     * Context-only hunks around each thread, those that touch made one.
     *
     * @param list<string> $lines
     * @param list<Thread> $threads
     */
    private static function patch(array $lines, array $threads): string
    {
        $count = \count($lines);
        $shown = [];
        foreach ($threads as $thread) {
            $anchor = $thread->anchor;
            $line = null === $anchor->lineText ? $anchor->line : LineTranslator::byText($lines, $anchor->line, $anchor->lineText) ?? $anchor->line;
            for ($n = \max(1, $line - self::AROUND); $n <= \min($count, $line + self::AROUND); ++$n) {
                $shown[$n] = true;
            }
        }
        \ksort($shown);
        $hunks = [];
        $start = 0;
        $last = -1;
        foreach (\array_keys($shown) as $n) {
            if ($n !== ($last + 1)) {
                $start = $n;
            }
            $hunks[$start][] = ' '.$lines[$n - 1];
            $last = $n;
        }
        $patch = '';
        foreach ($hunks as $start => $body) {
            $at = $start.','.\count($body);
            $patch .= '@@ -'.$at.' +'.$at." @@\n".\implode("\n", $body)."\n";
        }

        return $patch;
    }
}
