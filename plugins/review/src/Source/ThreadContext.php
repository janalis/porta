<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Source;

use Porta\DiffPlugin\DiffDocument;
use Porta\ReviewPlugin\Editor\LineTranslator;
use Porta\ReviewPlugin\Model\ChangedFile;
use Porta\ReviewPlugin\Model\Changeset;
use Porta\ReviewPlugin\Model\Thread;
use Porta\Support\Files;

/**
 * The files a review talks about and the changeset does not hold — a local
 * review of code that is committed already, a comment on a file nobody
 * touched — each as the lines around its conversations, from the working copy.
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
            if (null !== $changeset->file($thread->anchor->path)) {
                continue;
            }
            $byPath[$thread->anchor->path][] = $thread;
        }
        $files = [];
        foreach ($byPath as $path => $on) {
            $path = (string) $path;
            $patch = self::patch(self::linesOf($root, $path), $on);
            $files[] = new ChangedFile($path, ChangedFile::UNCHANGED, DiffDocument::parse($patch), \hash('sha256', $patch));
        }

        return $files;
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
