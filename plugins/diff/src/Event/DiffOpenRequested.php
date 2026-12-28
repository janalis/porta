<?php

declare(strict_types=1);

namespace Porta\DiffPlugin\Event;

/** `o` or Enter: open the file shown in the editor, at the caret's line (1-based) when it is on one. */
final readonly class DiffOpenRequested
{
    public function __construct(
        public string $path,
        public ?int $line = null,
    ) {}
}
