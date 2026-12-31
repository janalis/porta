<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Widget;

use Porta\DiffPlugin\DiffDocument;
use Porta\DiffPlugin\DiffHunk;
use Porta\DiffPlugin\DiffLine;
use Porta\DiffPlugin\DiffRowKind;
use Porta\DiffPlugin\Widget\DiffRowHeights;
use Porta\I18n\Translator;
use Porta\Layout\DiffLayout;
use Porta\ReviewPlugin\Model\ChangedFile;
use Porta\ReviewPlugin\Model\Comment;
use Porta\ReviewPlugin\Model\Side;
use Porta\ReviewPlugin\Model\Thread;
use Porta\Support\AnsiText;
use Porta\Ui\Glyphs;
use Porta\Ui\Markup\MarkupParser;

/**
 * Lays a {@see ReviewSection} out in rows at one width: its header, then —
 * unless it is folded — its diff with each thread under the line it is on, or
 * the conversation. Only what a row IS is decided here; {@see SectionPainter}
 * draws the ones on screen.
 */
final readonly class SectionLayout
{
    public function __construct(
        private Translator $translator,
        private int $width,
        private DiffLayout $layout,
        private bool $wrap,
    ) {}

    /** @return non-empty-list<ReviewRow> */
    public function rows(ReviewSection $section): array
    {
        $rows = [new ReviewRow(RowKind::Header)];
        if ($section->collapsed) {
            return $rows;
        }
        \array_push($rows, ...null === $section->file ? $this->conversation($section->conversation) : $this->file($section->file, $section->threads));

        // A comment at the end brings its own blank row.
        if (RowKind::Talk !== \array_last($rows)->kind) {
            $rows[] = new ReviewRow(RowKind::Blank);
        }

        return $rows;
    }

    /**
     * @param list<Comment> $comments
     *
     * @return list<ReviewRow>
     */
    private function conversation(array $comments): array
    {
        $rows = [];
        foreach ($comments as $comment) {
            \array_push($rows, ...$this->comment($comment, thread: null, indent: ' '));
        }

        return (
            [] === $rows
                ? [new ReviewRow(RowKind::Note, $this->translator->trans('No comments yet — press c to write one'))]
                : $rows
        );
    }

    /**
     * @param list<Thread> $threads
     *
     * @return list<ReviewRow>
     */
    private function file(ChangedFile $file, array $threads): array
    {
        $diff = $file->diff;
        [$placed, $orphans] = self::place($diff, $threads);
        $rows = [] === $diff->hunks ? [new ReviewRow(RowKind::Note, $this->note($file))] : [];
        $diffRows = DiffLayout::Split === $this->layout ? $diff->splitRows() : $diff->rows();
        $heights = DiffRowHeights::of($diff, $diffRows, $this->width, $this->wrap);
        $stop = -1;
        foreach ($diffRows as $i => $row) {
            $hunk = $diff->hunks[$row['hunk']];
            if (DiffRowKind::Hunk === $row['kind']) {
                $gap = self::unmodified($diff->hunks[$row['hunk'] - 1] ?? null, $hunk);
                if ($gap > 0 || $row['hunk'] > 0) {
                    $rows[] = new ReviewRow(RowKind::Gap, $this->gap($gap, $hunk->heading));
                }
                // The first line that changed; a hunk that is all context, its first line.
                $stop = \array_find_key($hunk->lines, static fn (DiffLine $line): bool => ' ' !== $line->origin) ?? 0;

                continue;
            }
            $shown = \array_values(\array_filter(\array_unique([$row['line'] ?? -1, $row['left'] ?? -1, $row['right'] ?? -1]), static fn (int $l): bool => $l >= 0));
            for ($segment = 0; $segment < $heights->height($i); ++$segment) {
                $rows[] = new ReviewRow(RowKind::Code, diff: $row, segment: $segment, stop: 0 === $segment && \in_array($stop, $shown, strict: true));
            }
            foreach ($shown as $l) {
                foreach (self::keys($hunk->lines[$l]) as $key) {
                    \array_push($rows, ...$this->threads($placed[$key] ?? []));
                    unset($placed[$key]);
                }
            }
        }

        // A thread on a line the diff does not show — outdated, or outside
        // every hunk — is still said, after the diff.
        return [...$rows, ...$this->threads($orphans)];
    }

    /**
     * Each thread under the line it names, as `side:number`; the ones whose
     * line the diff does not show apart. A thread that kept its line's text
     * follows it to the nearest line here with that text, when its own has another.
     *
     * @param list<Thread> $threads
     *
     * @return array{array<string, list<Thread>>, list<Thread>}
     */
    private static function place(DiffDocument $diff, array $threads): array
    {
        if ([] === $threads) {
            return [[], []];
        }
        /** @var array<string, array<int, string>> $texts by side, then by line number */
        $texts = [Side::Old->value => [], Side::New->value => []];
        foreach ($diff->hunks as $hunk) {
            foreach ($hunk->lines as $line) {
                if (null !== $line->oldNo) {
                    $texts[Side::Old->value][$line->oldNo] = \trim($line->text);
                }
                if (null !== $line->newNo) {
                    $texts[Side::New->value][$line->newNo] = \trim($line->text);
                }
            }
        }
        $placed = [];
        $orphans = [];
        foreach ($threads as $thread) {
            $anchor = $thread->anchor;
            $line = self::lineOf($texts[$anchor->side->value], $anchor->line, $anchor->lineText);
            if (null === $line || $thread->outdated) {
                $orphans[] = $thread;

                continue;
            }
            $placed[$anchor->side->value.':'.$line][] = $thread;
        }

        return [$placed, $orphans];
    }

    /** @param array<int, string> $texts the side's lines, trimmed, by number */
    private static function lineOf(array $texts, int $line, ?string $text): ?int
    {
        if (!\array_key_exists($line, $texts) || null === $text || \trim($text) === $texts[$line]) {
            return \array_key_exists($line, $texts) ? $line : null;
        }
        $same = \array_keys($texts, \trim($text), strict: true);
        \usort($same, static fn (int $a, int $b): int => \abs($a - $line) <=> \abs($b - $line));

        return $same[0] ?? $line;
    }

    /** @return list<string> the sides and numbers $line is shown as */
    private static function keys(DiffLine $line): array
    {
        return [
            ...(null === $line->oldNo ? [] : [Side::Old->value.':'.$line->oldNo]),
            ...(null === $line->newNo ? [] : [Side::New->value.':'.$line->newNo]),
        ];
    }

    /** How many lines nobody changed stand between $previous — or the file's start — and $hunk. */
    private static function unmodified(?DiffHunk $previous, DiffHunk $hunk): int
    {
        // With no old line of its own a hunk names the one it comes after.
        $above = static fn (DiffHunk $h): int => 0 === $h->oldCount ? $h->oldStart : $h->oldStart - 1;

        return \max(0, $above($hunk) - (null === $previous ? 0 : $above($previous) + $previous->oldCount));
    }

    private function gap(int $lines, string $heading): string
    {
        $said = $lines > 0 ? ' '.$this->translator->trans('%count% unmodified line|%count% unmodified lines', ['%count%' => $lines]) : '';

        return '⋯'.$said.('' === $heading ? '' : '  '.AnsiText::oneLine($heading));
    }

    /** Why a changed file has no line to show. */
    private function note(ChangedFile $file): string
    {
        return match (true) {
            $file->omitted => $this->translator->trans('Too large to show here'),
            $file->diff->isBinary() => $this->translator->trans('Binary file'),
            ChangedFile::UNCHANGED === $file->status => $this->translator->trans('The lines of this file are not here'),
            'R' === $file->status || 'C' === $file->status => $this->translator->trans('Moved, not edited'),
            'M' === $file->status => $this->translator->trans('Only its mode changed'),
            default => $this->translator->trans('Empty file'),
        };
    }

    /**
     * @param list<Thread> $threads
     *
     * @return list<ReviewRow>
     */
    private function threads(array $threads): array
    {
        $rows = [];
        foreach ($threads as $thread) {
            $state = match (true) {
                $thread->resolved => $this->translator->trans('resolved'),
                $thread->outdated => $this->translator->trans('outdated'),
                default => '',
            };
            $head = Glyphs::COMMENT.' '.($thread->anchor->wholeFile ? $this->translator->trans('File') : 'L'.$thread->anchor->line).('' === $state ? '' : '  '.$state);
            $rows[] = new ReviewRow(RowKind::Talk, '    <hunk>'.MarkupParser::escape($head).'</>', $thread);
            foreach ($thread->comments as $comment) {
                \array_push($rows, ...$this->comment($comment, $thread, '    '.Glyphs::MD_ALERT_BAR.' '));
            }
        }

        return $rows;
    }

    /** @return list<ReviewRow> */
    private function comment(Comment $comment, ?Thread $thread, string $indent): array
    {
        $rows = [new ReviewRow(RowKind::Talk, $indent.'<bright>'.MarkupParser::escape(AnsiText::oneLine($comment->author)).'</>  <dim>'.MarkupParser::escape($comment->when()).'</>', $thread)];
        foreach (\explode("\n", \rtrim($comment->body)) as $paragraph) {
            foreach (AnsiText::wrapProse(AnsiText::oneLine($paragraph), \max(10, $this->width - \mb_strlen($indent))) as $wrapped) {
                $rows[] = new ReviewRow(RowKind::Talk, $indent.MarkupParser::escape($wrapped), $thread);
            }
        }
        $rows[] = new ReviewRow(RowKind::Talk, '', $thread);

        return $rows;
    }
}
