<?php

declare(strict_types=1);

namespace Porta\Workbench;

use Porta\Container\AsIdeService;
use Porta\Editor\BufferManager;
use Porta\Filesystem\RemoteFilesystem;
use Porta\I18n\Translator;
use Porta\Support\Clocks;
use Psr\Clock\ClockInterface;

/**
 * Take the Server's Copy: the open file's save the server refused, its own
 * copy changed since, dropped for the server's. What is dropped is the user's,
 * so it asks twice, as Quit does: the second press within the window, on the
 * same file, takes it.
 */
#[AsIdeService]
final class ServerCopyTaker
{
    /** Long enough to read the warning, short enough that a later press is a fresh intent. */
    private const float WINDOW_SECONDS = 3.0;

    /** The file the last press warned of, and when. */
    private ?string $warned = null;
    private float $warnedAt = 0.0;

    public function __construct(
        private readonly BufferManager $buffers,
        private readonly RemoteFilesystem $files,
        private readonly Notifier $notifier,
        private readonly Translator $translator,
        private readonly ClockInterface $clock,
    ) {}

    public function take(): void
    {
        $buffer = $this->buffers->active();
        if (null === $buffer) {
            $this->notifier->flash($this->translator->trans('No file is open'));

            return;
        }
        $this->files->takeTheirs($buffer->path, $this->confirmed(...));
    }

    /** Whether there is a server to take a copy from: the project is remote. */
    public function offered(): bool
    {
        return $this->files->isRemote();
    }

    /** Whether $relative was warned of by the press before, within the window; else it is warned of now. */
    private function confirmed(string $relative): bool
    {
        $now = Clocks::seconds($this->clock);
        $confirmed = $relative === $this->warned && ($now - $this->warnedAt) <= self::WINDOW_SECONDS;
        [$this->warned, $this->warnedAt] = [$confirmed ? null : $relative, $now];
        if (!$confirmed) {
            $this->notifier->warn($this->translator->trans('Your copy of %file% is dropped for the server\'s — Take the Server\'s Copy again to confirm', ['%file%' => $relative]));
        }

        return $confirmed;
    }
}
