<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Source;

use Porta\DiffPlugin\DiffDocument;
use Porta\ReviewPlugin\Model\ChangedFile;
use Porta\Support\Text;

/**
 * Splits one `git diff --raw -z --patch` into its files.
 *
 * The raw records come first and name each file exactly — NUL-separated, so a
 * path with a space, an accent or a ` b/` in it needs no guessing — and the
 * patches follow in the same order, one per record: two for a file that turned
 * into another type (its deletion, then its creation), none for an unmerged
 * entry. A patch whose own `diff --git a/x b/x` line names another file is
 * that file's: the record before it had none.
 */
final class DiffParser
{
    /**
     * What every read asks git for, whatever the user's config says of
     * colours, renames, submodules or prefixes.
     */
    public const array OPTIONS = ['--no-color', '--no-ext-diff', '--no-textconv', '--raw', '-z', '--patch', '-M', '--submodule=short', '--src-prefix=a/', '--dst-prefix=b/'];

    private const string PATCH = 'diff --git ';

    /** @return list<ChangedFile> */
    public static function parse(string $raw): array
    {
        // A line of a patch's body starts with a space, +, - or \, so this is always a header.
        $sections = \explode("\n".self::PATCH, "\n".$raw);
        $records = \ltrim(\array_shift($sections), characters: "\n\0");
        if (\str_contains($records, "\0".self::PATCH)) {
            // The first patch follows its records' NUL, not a newline.
            [$records, $first] = \explode("\0".self::PATCH, $records, limit: 2);
            \array_unshift($sections, $first);
        }
        $files = [];
        $at = 0;
        foreach (self::records($records) as [$status, $path, $oldPath]) {
            $count = match ($status) {
                'T' => 2,
                'U' => 0,
                default => self::isOf($sections[$at] ?? '', $path, $oldPath ?? $path) ? 1 : 0,
            };
            $patch = '';
            foreach (\array_slice($sections, $at, $count) as $section) {
                $patch .= self::PATCH.\rtrim($section, characters: "\n")."\n";
            }
            $at += $count;
            $files[] = new ChangedFile($path, $status, self::document($patch), \hash('sha256', $patch), $oldPath);
        }

        return $files;
    }

    /** Whether a patch, less its `diff --git `, is of this file; one git quotes the name of is taken at its place. */
    private static function isOf(string $section, string $path, string $oldPath): bool
    {
        return \str_starts_with($section, '"') || \str_contains(Text::firstLine($section), ' "b/') || \str_starts_with($section, 'a/'.$oldPath.' b/'.$path."\n");
    }

    /**
     * `:100644 100644 bdc955b 8835708 M` NUL path NUL — and one path more for a
     * rename or a copy, whose letter carries how alike the two are.
     *
     * @return list<array{string, string, ?string}> status, path, old path
     */
    private static function records(string $raw): array
    {
        $tokens = \explode("\0", $raw);
        $records = [];
        for ($i = 0, $count = \count($tokens); $i < $count; ++$i) {
            $m = [];
            if (1 !== \preg_match('/^:\d+ \d+ \S+ \S+ ([A-Z])\d*$/', \ltrim($tokens[$i], characters: "\n"), $m)) {
                continue;
            }
            $moved = 'R' === $m[1] || 'C' === $m[1];
            $old = $moved ? $tokens[++$i] ?? '' : null;
            $records[] = [$m[1], $tokens[++$i] ?? '', $old];
        }

        return $records;
    }

    /**
     * A type change's two patches are read as one document: the second one's
     * header lines would otherwise pass for lines of the first one's last hunk.
     */
    private static function document(string $patch): DiffDocument
    {
        $parts = \explode("\n".self::PATCH, $patch);
        if (1 === \count($parts)) {
            return DiffDocument::parse($patch);
        }
        $hunks = \array_map(static fn (string $part): string => \rtrim((string) \strstr($part, needle: '@@ '), characters: "\n"), $parts);

        return DiffDocument::parse(\implode("\n", \array_filter($hunks, static fn (string $hunk): bool => '' !== $hunk)));
    }
}
