<?php

declare(strict_types=1);

namespace Porta\Filesystem;

use Porta\Support\JsonFile;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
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
     * With the index lost — deleted or unreadable, the cache left as it was —
     * what stood here then, and the index has not learnt since: path => true.
     * Only such a name may be a stale one of the server's; any other the
     * index never knew was made since, the user's. Kept beside the index
     * ({@see LOST}) until it learnt them all.
     *
     * @var array<array-key, true>
     */
    private array $stale = [];

    /**
     * What the mark beside the index says — null when there is none: what of
     * it the index does not know may be stale, read back. After a write that
     * failed, what it was to say: only {@see $sure} tells them apart, and an
     * unsure mark is written whole again before the index ever is.
     *
     * @var array<array-key, true>|null
     */
    private ?array $onDisk = null;

    /** Whether {@see $onDisk} is what is there: not when a write failed, or for a mark of before. */
    private bool $sure = true;

    private const string LOST = '.porta/remote-index-lost.json';

    /**
     * Per file, the stamp its folder's last listing this session gave — kept
     * in memory only, and forgotten once anything else is said of it (a
     * fetch, an upload of ours): a listing told against a listing, where a
     * fetch may read another time (an FTP MLSD and its HEAD), or moved. Read only for
     * a name the index knows, which nothing makes known again without
     * saying it anew: one forgotten keeps its stamp unread.
     *
     * @var array<array-key, RemoteStamp>
     */
    private array $listedAt = [];

    /** Whether anything but Porta's own and the Finder's stood here as the index was made: what a lost one leaves. */
    private readonly bool $held;

    /** Where it is kept, in the project: Porta's own. */
    private const string FILE = '.porta/remote-index.json';

    private readonly string $file;

    public function __construct(
        private readonly string $root,
        private readonly Filesystem $fs = new Filesystem(),
    ) {
        $this->file = $root.'/'.self::FILE;
        $this->held = [] !== \array_diff(\array_filter(RemotePaths::names($root), RemotePaths::syncable(...)), ['.DS_Store']);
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

    /** Folder $relative is on the server. */
    public function directory(string $relative): void
    {
        $this->set($relative, ['dir' => true, 'size' => 0, 'mtime' => 0, 'fetched' => false]);
    }

    /** File $relative is at $stamp on the server, and its content is here or ($fetched false) only its placeholder. */
    public function file(string $relative, RemoteStamp $stamp, bool $fetched): void
    {
        $this->set($relative, ['dir' => false, 'size' => $stamp->size, 'mtime' => $stamp->mtime, 'fetched' => $fetched]);
    }

    /**
     * File $relative was listed at $stamp: kept, as {@see listedAt()} says,
     * only where the index holds that stamp — not where the listing found
     * theirs newer than what was fetched, seen here only once it lands: what
     * an earlier listing gave is kept then, still what was seen.
     */
    public function listed(string $relative, RemoteStamp $stamp): void
    {
        $entry = $this->get($relative);
        if ([$stamp->size, $stamp->mtime] === [$entry['size'] ?? null, $entry['mtime'] ?? null]) {
            $this->listedAt[$relative] = $stamp;
        }
    }

    /** The stamp the last listing gave file $relative, nothing said of it since — else null. */
    public function listedAt(string $relative): ?RemoteStamp
    {
        return $this->listedAt[$relative] ?? null;
    }

    /** $from, and everything under it, is now at $to. */
    public function move(string $from, string $to): void
    {
        $this->entries();
        // Not moved with it: a server may rename by copying, every time new — told by size till listed again. What
        // stood at $to is not what is there now; what was at $from is no name the index knows, so unread.
        $this->listedAt = RemotePaths::without($this->listedAt, $to);
        $this->stale = RemotePaths::movedKeys(RemotePaths::without($this->stale, $to), $from, $to); // as stale where it went
        foreach ($this->entries() as $relative => $entry) {
            $moved = self::moved((string) $relative, $from, $to); // a folder named `2024` is an int key
            if (null !== $moved) {
                unset($this->entries[$relative]);
                $this->entries[$moved] = $entry;
            }
        }
    }

    /**
     * Of $relatives, the ones the user's: a name the index never knew — but
     * for one that stood here as the index was lost, a stale one of the
     * server's, from a session before.
     *
     * @param list<string> $relatives
     *
     * @return list<string>
     */
    public function theUsers(array $relatives): array
    {
        return \array_values(\array_filter($relatives, fn (string $relative): bool => null === $this->get($relative) && !\array_key_exists($relative, $this->stale)));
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
        $this->stale = \array_diff_key($this->stale, \array_flip($paths));
    }

    /** $relative, and everything under it, is gone. */
    public function forget(string $relative): void
    {
        $this->entries = \array_filter($this->entries(), static fn (int|string $known): bool => null === self::moved((string) $known, $relative, $relative), \ARRAY_FILTER_USE_KEY);
        $this->stale = RemotePaths::without($this->stale, $relative); // gone: one made there later is the user's
    }

    /**
     * A name — a folder, or a file written, copied or moved there — made at
     * $relative where nothing stood, told once it stands: nothing that stood
     * at or under it as the index was lost stands there now — what is made
     * in it since is the user's. Whether anything stale went: the cue to
     * save.
     */
    public function madeAnew(string $relative): bool
    {
        $this->entries();
        $was = \count($this->stale);
        $this->stale = RemotePaths::without($this->stale, $relative);

        return \count($this->stale) !== $was; // whether there was any: else nothing to save
    }

    /**
     * A listing of $dir landed, naming $names: what stood in it as the index
     * was lost and the server has no more is no stale one of its own now —
     * nor anything under it, which nothing lists again.
     *
     * @param list<string> $names
     */
    public function listedIn(string $dir, array $names): void
    {
        $this->entries();
        $listed = \array_fill_keys(\array_map(static fn (string $name): string => RemotePaths::join($dir, $name), $names), value: true);
        $gone = \array_filter($this->stale, static fn (int|string $path): bool => RemotePaths::parent((string) $path) === $dir && !\array_key_exists($path, $listed), \ARRAY_FILTER_USE_KEY);
        // One pass, each path's folders asked: a listing that drops thousands is not thousands of passes.
        $this->stale = [] === $gone ? $this->stale : \array_filter($this->stale, static fn (int|string $path): bool => !self::isUnder((string) $path, $gone), \ARRAY_FILTER_USE_KEY);
    }

    /**
     * @param list<string> $relatives
     *
     * @return array<array-key, bool> what stood at or under $relatives as the
     *                                index was lost, still unlearnt: path =>
     *                                whether a folder here
     */
    public function staleUnder(array $relatives): array
    {
        $this->entries();
        $tops = \array_fill_keys($relatives, value: true);
        $under = [];
        foreach ([] === $relatives ? [] : \array_keys($this->stale) as $path) {
            $absolute = $this->root.'/'.$path;
            // A link is the user's whatever stands there — one a mark of before named too.
            $under += self::isUnder((string) $path, $tops) && !\is_link($absolute) ? [(string) $path => \is_dir($absolute)] : [];
        }

        return $under;
    }

    /** The project is a remote one, opening: the index read — lost, what stands here taken — before anything is made or moved here. */
    public function open(): void
    {
        $this->entries();
        // Found lost: what stands here said at once, and the index written — a session that never saves leaves
        // the next to go on from it, not to take anew what the user made since.
        \array_map(fn (): bool => $this->markAs(($this->onDisk ?? []) + $this->stale) && $this->write(), \array_filter([
            !$this->sure || [] !== \array_diff_key($this->stale, $this->onDisk ?? []),
        ]));
    }

    /**
     * Whether the mark, $wanted, says more than it does — or is unsure, or
     * wanted and not there: written before the index.
     *
     * @param array<array-key, true>|null $wanted
     */
    private function grew(?array $wanted): bool
    {
        return !$this->sure || [] !== \array_diff_key($this->stale, $this->onDisk ?? []) || (null !== $wanted && null === $this->onDisk);
    }

    /**
     * What the mark is to say once the index is written: what may be stale —
     * nothing, while the index is empty (without it, read back, lost anew) —
     * or, nothing stale and the index knowing something, no mark at all.
     *
     * @return array<array-key, true>|null
     */
    private function wanted(): ?array
    {
        return [] === $this->stale && [] !== $this->entries ? null : $this->stale;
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
        unset($this->stale[$relative]); // learnt: the server's, whatever it was
        // Said otherwise — a fetch's time, an upload of ours — a listing tells its stamp again; said alike, as a walk
        // does, it still is what was listed.
        if (true !== ($this->listedAt[$relative] ?? null)?->equals(new RemoteStamp($entry['size'], $entry['mtime']))) {
            unset($this->listedAt[$relative]);
        }
    }

    /**
     * Write what changed since the last save — nothing, never read: a search
     * of a local project lands no file, and writes no index for it either.
     */
    public function save(): void
    {
        if (null !== $this->entries) {
            // Never an index, read back, knowing less than its mark says may be stale: a name gone from both
            // would be the user's. A mark that grew says all it said and the more first; the index; then the
            // mark as it is now.
            // Before it, only ever written, never taken away; one wanted, never left out.
            $wanted = $this->wanted();
            $safe = !$this->grew($wanted) || $this->markAs(($this->onDisk ?? []) + $this->stale) || null === $wanted;
            $written = $safe && $this->write();
            // Made exact once the index is, whenever it differs: a name the index learnt, then forgot, a mark
            // saying more would make stale again.
            \array_map(fn (): bool => $this->markAs($wanted), \array_filter([$written && $this->onDisk !== $wanted]));
        }
    }

    /** Porta's own, in the project's `.porta/`: never written through a link there. Whether it was. */
    private function write(): bool
    {
        return JsonFile::writeInProject($this->fs, $this->root, $this->file, $this->entries ?? []);
    }

    /**
     * The mark beside the index to say $stale — none, null: whether it does.
     *
     * @param array<array-key, true>|null $stale
     */
    private function markAs(?array $stale): bool
    {
        $said = null === $stale ? $this->unmark() : JsonFile::writeInProject($this->fs, $this->root, $this->root.'/'.self::LOST, RemotePaths::paths($stale));
        $this->onDisk = $stale;
        $this->sure = $said; // failed: said again at the next save

        return $said;
    }

    /** Nothing stale left: whether the mark is gone — a save never throws into the loop. */
    private function unmark(): bool
    {
        // @mago-expect lint:no-empty-catch-clause -- left over, it is tried again at the next save
        try {
            JsonFile::removeInProject($this->fs, $this->root, $this->root.'/'.self::LOST);
        } catch (IOExceptionInterface) {
        }

        return !\file_exists($this->root.'/'.self::LOST);
    }

    /** @return array<array-key, array{dir: bool, size: int, mtime: int, fetched: bool}> */
    private function entries(): array
    {
        if (null !== $this->entries) {
            return $this->entries;
        }
        $this->entries = [];
        $read = JsonFile::read($this->file);
        // @mago-expect analysis:mixed-assignment -- a decoded file: each entry is narrowed below
        foreach ($read ?? [] as $relative => $entry) {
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

        // Gone or unreadable, the cache holding something: lost now, whatever a loss before said — else as marked
        // (an index written empty goes on from its mark), but for what the index knows. A mark there may be
        // stale itself: said again, or removed, at the next save.
        $lost = JsonFile::read($this->root.'/'.self::LOST);
        // A path of digits a mark of before wrote as a number, a path all the same.
        $marked = \array_map(\strval(...), \array_filter(\is_array($lost) ? $lost : [], static fn (mixed $path): bool => \is_string($path) || \is_int($path)));
        // What the mark says, as read — unknown when it was not a list of names, a mark of before.
        $says = \is_array($lost) && \array_is_list($lost) && \count($marked) === \count($lost) ? \array_fill_keys($marked, value: true) : null;
        // Gone (null) or nothing in it read — or written empty, its mark gone or unreadable: lost anew.
        $fresh = [] !== $read ? [] === $this->entries : null === $says;
        $taken = $fresh && $this->held ? \array_fill_keys(RemotePaths::tree($this->root), value: true) : [];
        $this->stale = $fresh ? $taken : \array_diff_key(\array_fill_keys($marked, value: true), $this->entries);
        $there = \file_exists($this->root.'/'.self::LOST);
        $this->onDisk = $there && !$fresh ? $says : null;
        $this->sure = !$fresh && (!$there || null !== $says); // lost anew: marked as it is now, what a mark of before said not

        return $this->entries;
    }
}
