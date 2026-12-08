<?php

declare(strict_types=1);

namespace Porta\Filesystem;

use Symfony\Component\Filesystem\Exception\IOException;

/**
 * What a remote project's grep named, landed here as a listing lands it: a
 * placeholder, in folders that are known as the server's — so what opens it,
 * or replaces in it, fetches it first. A search's hits may be stale: one
 * under a change of ours (the file, or a folder above it, removed or moved
 * here) is not brought back, nor one where a FILE stands here in a folder's
 * place, and one that cannot be made is passed over, never the search's end.
 */
final readonly class HitLanding
{
    /**
     * @param \Closure(string): bool              $ours          whether a change of ours to that project-relative path is on its way
     * @param \Closure(string): void              $landDirectory a folder, known as the server's
     * @param \Closure(string, RemoteStamp): void $landFile      a placeholder
     */
    public function __construct(
        private string $root,
        private \Closure $ours,
        private \Closure $landDirectory,
        private \Closure $landFile,
    ) {}

    /**
     * Land each of $relatives not here; whether any was.
     *
     * @param list<string> $relatives project-relative paths
     */
    public function land(array $relatives): bool
    {
        $landed = false;
        foreach (\array_unique($relatives) as $relative) {
            $landed = $this->landOne($relative) || $landed;
        }

        return $landed;
    }

    private function landOne(string $relative): bool
    {
        $folders = self::folders($relative);
        $stale =
            \file_exists($this->root.'/'.$relative)
            || \array_any([...$folders, $relative], $this->ours)
            || \array_any($folders, fn (string $folder): bool => \file_exists($this->root.'/'.$folder) && !\is_dir($this->root.'/'.$folder));
        $landed = !$stale;
        try {
            if ($landed) {
                $this->make($relative, $folders);
            }
        } catch (IOException) {
            $landed = false;
        }

        return $landed;
    }

    /** @param list<string> $folders the folders $relative is in, outermost first */
    private function make(string $relative, array $folders): void
    {
        // Each is the server's, as a listing would say: landed again, one here already is as it was.
        \array_map($this->landDirectory, $folders);
        // A hit is a line: the file holds a byte at least. Its stamp comes with it.
        ($this->landFile)($relative, new RemoteStamp(1, 0));
    }

    /**
     * The folders $relative is in, outermost first: `a`, `a/b` for `a/b/c.php`.
     *
     * @return list<string>
     */
    private static function folders(string $relative): array
    {
        $segments = \explode('/', $relative);
        \array_pop($segments);
        $folders = [];
        $path = '';
        foreach ($segments as $segment) {
            $path = '' === $path ? $segment : $path.'/'.$segment;
            $folders[] = $path;
        }

        return $folders;
    }
}
