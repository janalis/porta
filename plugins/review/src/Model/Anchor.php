<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Model;

/**
 * Where a line comment points: a path relative to the repository root, a
 * 1-based line on one side of the diff, and — when the source knows it — the
 * text that line had, which is how a local review finds the line again after
 * edits above it. A comment on the whole file is on its first line, where a
 * reader starts, and stays there whatever becomes of that line.
 */
final readonly class Anchor
{
    public function __construct(
        public string $path,
        public int $line,
        public Side $side = Side::New,
        public ?string $lineText = null,
        public bool $wholeFile = false,
    ) {}
}
