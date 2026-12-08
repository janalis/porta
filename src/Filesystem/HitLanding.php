<?php

declare(strict_types=1);

namespace Porta\Filesystem;

use Symfony\Component\Filesystem\Exception\IOException;

/**
 * What a remote project's grep named, landed here as a listing lands it: a
 * placeholder, in folders that are known as the server's — so what opens it,
 * or replaces in it, fetches it first. A search's hits may be stale: one
 * under a change of ours (the file, or a folder above it, removed or moved
 * here — still on its way, or made since the search began) is not brought
 * back, nor one where anything but a folder stands here in a folder's place
 * (a file, a link), and one that cannot be made is passed over, never the
 * search's end.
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
     * Land each of $relatives not here; whether the index changed — a
     * folder made for one that then could not be is in it too.
     *
     * @param list<string>          $relatives project-relative paths
     * @param array<array-key, int> $changedAt path => the number of the last change of ours to that path itself — not to one beside it in its folder
     * @param int                   $asked     that number as the search began
     */
    public function land(array $relatives, array $changedAt, int $asked): bool
    {
        // At the path itself, not beside it: a folder made at the root makes no hit at the root stale.
        $changedSince = static fn (string $relative): bool => ($changedAt[$relative] ?? 0) > $asked;
        $landed = false;
        foreach (\array_unique($relatives) as $relative) {
            $landed = $this->landOne($relative, $changedSince) || $landed;
        }

        return $landed;
    }

    /** @param \Closure(string): bool $changedSince */
    private function landOne(string $relative, \Closure $changedSince): bool
    {
        $folders = self::folders($relative);
        $paths = [...$folders, $relative];
        $stale =
            $this->present($relative)
            || \array_any($paths, $this->ours)
            || \array_any($paths, $changedSince)
            || \array_any($folders, fn (string $folder): bool => \is_link($this->root.'/'.$folder) || ($this->present($folder) && !\is_dir($this->root.'/'.$folder)));
        $changed = !$stale;
        try {
            if ($changed) {
                $this->make($relative, $folders);
            }
        } catch (IOException) {
            // Passed over: what changed is the folders made before it, landed and saved.
            $changed = [] !== $folders;
        }

        return $changed;
    }

    /** Whether something stands at $relative here — a link to nothing too, which touch() would follow out. */
    private function present(string $relative): bool
    {
        return \file_exists($this->root.'/'.$relative) || \is_link($this->root.'/'.$relative);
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
