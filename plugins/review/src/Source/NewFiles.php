<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Source;

use Porta\DiffPlugin\DiffDocument;
use Porta\ReviewPlugin\Model\ChangedFile;

/**
 * Untracked files as the changes they are: every line added. `git diff` leaves
 * them out, and `diff --no-index` would be a process per file — so they are
 * read here, a file too large, or past what one review may read in all, listed
 * without its content rather than left out.
 */
final readonly class NewFiles
{
    private const int MAX_FILE = 1024 * 1024;

    public function __construct(
        private string $root,
        private int $budget = 4 * self::MAX_FILE,
    ) {}

    /**
     * @param list<string> $paths relative to the root
     *
     * @return list<ChangedFile>
     */
    public function read(array $paths): array
    {
        $left = $this->budget;
        $files = [];
        foreach ($paths as $path) {
            // Porta's own notes on the project are no change of the user's.
            if ('' === $path || \str_starts_with($path, '.porta/')) {
                continue;
            }
            $absolute = $this->root.'/'.$path;
            // A link is what it points to, as git has it: never read through.
            $link = \is_link($absolute);
            $size = $link || !\is_file($absolute) ? 0 : (int) \filesize($absolute);
            if ($size > self::MAX_FILE || $size > $left) {
                $files[] = new ChangedFile($path, 'A', DiffDocument::parse(''), $size.':'.(int) \filemtime($absolute), omitted: true);

                continue;
            }
            $left -= $size;
            $text = match (true) {
                $link => (string) \readlink($absolute),
                \is_readable($absolute) && \is_file($absolute) => (string) \file_get_contents($absolute),
                default => '',
            };
            $files[] = new ChangedFile($path, 'A', DiffDocument::parse(self::patch($text)), \hash('xxh128', $text));
        }

        return $files;
    }

    /** $text as git would show a file that is all new. */
    private static function patch(string $text): string
    {
        $ended = \str_ends_with($text, "\n");
        $lines = \explode("\n", $ended ? \substr($text, offset: 0, length: -1) : $text);

        return match (true) {
            '' === $text => '',
            // Git's own test for a binary file: a NUL among its first bytes.
            \str_contains(\substr($text, offset: 0, length: 8000), "\0") => 'Binary files /dev/null and b/file differ',
            default => '@@ -0,0 +1,'.\count($lines)." @@\n+".\implode("\n+", $lines)."\n".($ended ? '' : "\\ No newline at end of file\n"),
        };
    }
}
