<?php

declare(strict_types=1);

namespace Porta\Filesystem;

use Porta\Support\JsonFile;
use Symfony\Component\Filesystem\Filesystem;

/**
 * What a server said about a remote project's paths: per relative path,
 * whether it is a directory, a file's stamp, and whether the file's content
 * is in the cache or only its placeholder.
 *
 * Kept in the cache's own `.porta/` and read back next session, so a
 * placeholder is never mistaken for an empty file after a restart. A path it
 * does not know was never the server's — something made here, which nothing
 * fetches over.
 *
 * Changes are kept in memory until {@see save()}: a walk of the whole tree
 * records thousands of paths, and writing the file for each would make that
 * quadratic.
 */
final class RemoteIndex
{
    /** @var array<array-key, array{dir: bool, size: int, mtime: int, fetched: bool}>|null null until first asked; a path of digits is an int key */
    private ?array $entries = null;

    /**
     * Whether what is here is all the index says, or the user's: it was read
     * back knowing something, or made where nothing was yet. Lost — deleted
     * or unreadable, the cache left as it was — what it never knew here may
     * be a stale one of the server's, from a session before — and stays so
     * in the sessions after ({@see LOST}), folder by folder as each is
     * listed again.
     */
    private bool $intact;

    /** Kept beside the index while it is lost: whether the root was listed since. */
    private const string LOST = '.porta/remote-index-lost.json';

    /** Whether a listing of the root landed: with the index lost, what it did not know there is the user's since. */
    private bool $rootListed = false;

    /** Where it is kept, in the project: Porta's own. */
    private const string FILE = '.porta/remote-index.json';

    private readonly string $file;

    public function __construct(
        private readonly string $root,
        private readonly Filesystem $fs = new Filesystem(),
    ) {
        $this->file = $root.'/'.self::FILE;
        // Porta's own, and the Finder's, made before anything was here: not what a lost index left.
        $this->intact = [] === \array_diff(\array_filter(RemotePaths::names($root), RemotePaths::syncable(...)), ['.DS_Store']);
    }

    /** @return array{dir: bool, size: int, mtime: int, fetched: bool}|null */
    public function get(string $relative): ?array
    {
        return $this->entries()[$relative] ?? null;
    }

    /** Whether $relative is known as a folder. */
    public function isFolder(string $relative): bool
    {
        return $this->get($relative)['dir'] ?? false;
    }

    /** Whether $relative is a file whose content was never fetched — only its placeholder is here. */
    public function isPlaceholder(string $relative): bool
    {
        $entry = $this->get($relative);

        return null !== $entry && !$entry['dir'] && !$entry['fetched'];
    }

    /** The stamp $relative was fetched or last uploaded at, or null when its content is not here. */
    public function stamp(string $relative): ?RemoteStamp
    {
        $entry = $this->get($relative);

        return null === $entry || !($entry['fetched'] || $entry['dir']) ? null : new RemoteStamp($entry['size'], $entry['mtime']);
    }

    /**
     * Folder $relative is on the server — $listed once what is in it is
     * known here, by its listing or the walk, or as it was made here new (a
     * folder's `fetched`); a folder known listed stays so.
     */
    public function directory(string $relative, bool $listed = false): void
    {
        $this->set($relative, ['dir' => true, 'size' => 0, 'mtime' => 0, 'fetched' => $listed || $this->isListed($relative)]);
    }

    /** Whether $relative is a folder whose listing landed — kept from a session before too. */
    private function isListed(string $relative): bool
    {
        $entry = $this->get($relative);

        return null !== $entry && $entry['dir'] && $entry['fetched'];
    }

    /** File $relative is at $stamp on the server, and its content is here or ($fetched false) only its placeholder. */
    public function file(string $relative, RemoteStamp $stamp, bool $fetched): void
    {
        $this->set($relative, ['dir' => false, 'size' => $stamp->size, 'mtime' => $stamp->mtime, 'fetched' => $fetched]);
    }

    /** $from, and everything under it, is now at $to. */
    public function move(string $from, string $to): void
    {
        foreach ($this->entries() as $relative => $entry) {
            $moved = self::moved((string) $relative, $from, $to); // a folder named `2024` is an int key
            if (null !== $moved) {
                unset($this->entries[$relative]);
                $this->entries[$moved] = $entry;
            }
        }
    }

    /**
     * Of $relatives, the ones the user's: a name the index never knew —
     * with the index lost, only in a folder whose listing landed since. One
     * in a folder not listed since the index was lost is a stale one of the
     * server's, from a session before.
     *
     * @param list<string> $relatives
     *
     * @return list<string>
     */
    public function theUsers(array $relatives): array
    {
        return \array_values(\array_filter($relatives, fn (string $relative): bool => null === $this->get($relative) && $this->vouchesFor($relative)));
    }

    /** A listing of $dir landed: a name it did not know there, made since, is the user's. Whether that is news, to save. */
    public function listedAt(string $dir): bool
    {
        $news = !$this->intact && !('' === $dir ? $this->rootListed : $this->isListed($dir));
        $this->rootListed = $this->rootListed || '' === $dir;
        \array_map(fn (string $folder) => $this->directory($folder, listed: true), \array_filter([$dir], $this->isFolder(...)));

        return $news;
    }

    /** Whether the index — read, as theUsers() has — knows what is in the folder $relative is in: intact, or listed since it was lost. */
    private function vouchesFor(string $relative): bool
    {
        $slash = \strrpos($relative, needle: '/');

        return $this->intact || (false === $slash ? $this->rootListed : $this->isListed(\substr($relative, offset: 0, length: $slash)));
    }

    /**
     * The names known in the folder $dir — whatever stands there now, or
     * nothing: one gone here unseen is known still, until its folder's
     * listing says it is gone there too.
     *
     * @return list<string>
     */
    public function namesIn(string $dir): array
    {
        $names = [];
        foreach (\array_keys($this->entries()) as $known) {
            $known = (string) $known;
            $slash = \strrpos($known, needle: '/');
            if (('' === $dir && false === $slash) || (false !== $slash && \substr($known, offset: 0, length: $slash) === $dir)) {
                $names[] = false === $slash ? $known : \substr($known, offset: $slash + 1);
            }
        }

        return $names;
    }

    /**
     * @param list<string> $relatives
     *
     * @return array<array-key, bool> what is known at or under any of
     *                                $relatives: path => whether a folder
     *                                (a path of digits is an int key) — the
     *                                index read once
     */
    public function under(array $relatives): array
    {
        if ([] === $relatives) {
            return [];
        }
        $tops = \array_fill_keys($relatives, value: true);
        $under = [];
        foreach ($this->entries() as $known => $entry) {
            if (!self::isUnder((string) $known, $tops)) {
                continue;
            }
            $under[(string) $known] = $entry['dir'];
        }

        return $under;
    }

    /** @param array<array-key, true> $tops Whether $path is one of $tops or under one: its folders asked, each once. */
    private static function isUnder(string $path, array $tops): bool
    {
        // Up to the root, or as far up as dirname goes ('/', a drive): it stops there.
        while ('.' !== $path && '' !== $path && !\array_key_exists($path, $tops) && \dirname($path) !== $path) {
            $path = \dirname($path);
        }

        return \array_key_exists($path, $tops);
    }

    /**
     * Each of $paths alone is gone: what is under it is known still.
     *
     * @param list<string> $paths
     */
    public function forgetEach(array $paths): void
    {
        if ([] === $paths) {
            return; // nothing went: the index is not copied
        }
        $this->entries = \array_diff_key($this->entries(), \array_flip($paths));
    }

    /** $relative, and everything under it, is gone. */
    public function forget(string $relative): void
    {
        $this->entries = \array_filter($this->entries(), static fn (int|string $known): bool => null === self::moved((string) $known, $relative, $relative), \ARRAY_FILTER_USE_KEY);
    }

    /** $relative re-rooted from $from to $to, or null when it is not $from or under it. */
    public static function moved(string $relative, string $from, string $to): ?string
    {
        return $relative === $from || \str_starts_with($relative, $from.'/') ? $to.\substr($relative, \strlen($from)) : null;
    }

    /** @param array{dir: bool, size: int, mtime: int, fetched: bool} $entry */
    private function set(string $relative, array $entry): void
    {
        $this->entries();
        $this->entries[$relative] = $entry;
    }

    /**
     * Write what changed since the last save — nothing, never read: a search
     * of a local project lands no file, and writes no index for it either.
     */
    public function save(): void
    {
        if (null !== $this->entries) {
            // Lost: said beside it first — an index kept knowing something, its mark not, would read back intact.
            $marked = $this->intact || JsonFile::writeInProject($this->fs, $this->root, $this->root.'/'.self::LOST, ['root' => $this->rootListed]);
            // Porta's own, in the project's `.porta/`: never written through a link there.
            \array_map(fn (): bool => JsonFile::writeInProject($this->fs, $this->root, $this->file, $this->entries ?? []), \array_filter([$marked]));
            \array_map(fn () => JsonFile::removeInProject($this->fs, $this->root, $this->root.'/'.self::LOST), \array_filter([$this->intact]));
        }
    }

    /** The walk landed whole: all the server has is known here again, and what the index never knew is the user's. */
    public function walked(): void
    {
        $this->entries();
        $this->intact = true;
    }

    /** @return array<array-key, array{dir: bool, size: int, mtime: int, fetched: bool}> */
    private function entries(): array
    {
        if (null !== $this->entries) {
            return $this->entries;
        }
        $this->entries = [];
        $read = JsonFile::read($this->file) ?? [];
        $lost = JsonFile::read($this->root.'/'.self::LOST);
        // Read back empty, the cache holding something: lost now, whatever a loss before said. Else lost as marked.
        $this->intact = [] === $read ? $this->intact : null === $lost;
        $this->rootListed = $this->rootListed || ([] !== $read && \is_array($lost) && true === ($lost['root'] ?? null));
        // @mago-expect analysis:mixed-assignment -- a decoded file: each entry is narrowed below
        foreach ($read as $relative => $entry) {
            // A path of digits (`2024/`) decodes as an int key, and is a path all the same.
            if (!\is_array($entry)) {
                continue;
            }
            $this->entries[$relative] = [
                'dir' => true === ($entry['dir'] ?? null),
                'size' => \is_int($entry['size'] ?? null) ? $entry['size'] : 0,
                'mtime' => \is_int($entry['mtime'] ?? null) ? $entry['mtime'] : 0,
                'fetched' => true === ($entry['fetched'] ?? null),
            ];
        }

        return $this->entries;
    }
}
