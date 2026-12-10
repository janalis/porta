<?php

declare(strict_types=1);

namespace Porta\Tests\Support;

use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A disk whose writes fail for any path ending in one of $fail, as a full
 * one does — removes for $failRemove, folders made for $failMkdir.
 */
final class FailingDisk extends Filesystem
{
    /** @var list<string> */
    public array $fail = [];

    #[\Override]
    public function dumpFile(string $filename, $content): void
    {
        $this->full($filename);
        parent::dumpFile($filename, $content);
    }

    #[\Override]
    public function touch(string|iterable $files, ?int $time = null, ?int $atime = null): void
    {
        if (\is_string($files)) {
            $this->full($files);
        }
        parent::touch($files, $time, $atime);
    }

    /** @var list<string> */
    public array $failRemove = [];

    /** @var list<string> */
    public array $failMkdir = [];

    #[\Override]
    public function mkdir(string|iterable $dirs, int $mode = 0o777): void
    {
        if (\is_string($dirs)) {
            $this->full($dirs, $this->failMkdir);
        }
        parent::mkdir($dirs, $mode);
    }

    #[\Override]
    public function remove(string|iterable $files): void
    {
        if (\is_string($files)) {
            $this->full($files, $this->failRemove);
        }
        parent::remove($files);
    }

    /** @param list<string>|null $fail */
    private function full(string $filename, ?array $fail = null): void
    {
        foreach ($fail ?? $this->fail as $end) {
            if (\str_ends_with($filename, $end)) {
                throw new IOException('No space left on device', path: $filename);
            }
        }
    }
}
