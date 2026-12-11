<?php

declare(strict_types=1);

namespace Porta\Filesystem;

/**
 * A remote project's listings and its walk, numbered as they are asked: what
 * the walk says of a folder whose listing was asked after it, and has landed,
 * is older than what is here now — a file the server made a folder since is
 * not made a file again. And whether the walk, once a session, was asked;
 * what it could not write, until written here or a listing of its folder
 * asked after its answer came lands; which listed folders the poll
 * asks next, in turn; and which the server no longer has, kept here for
 * the user's, are not asked at all.
 */
final class ListingOrder
{
    private int $asks = 0;
    private bool $walked = false;

    /** Whether the walk left something under a change of ours: asked again once none is queued. */
    private bool $again = false;

    /** @var array<int, list<string>> walk => what changes of ours were on their way to as it was asked, until it landed */
    private array $held = [];

    /** @var array<int, list<string>> walk => which of those were saves: its folder's next listing is enough */
    private array $saves = [];

    /** @var array<array-key, int> folder => the number of its listing that landed last */
    private array $landed = [];

    /** @var array<array-key, bool> what the walk could not write => whether the server's is a folder: said as it lands */
    private array $failing = [];

    /** The last number asked as the walk's answer came: a listing asked after was served after it. */
    private int $answered = 0;

    /** The folder the poll's rotation through the folders listed listed last: it goes on after it, by name — what opens or goes skips none. */
    private ?string $rotated = null;

    /** The same, for its turn through the folders of what is open. */
    private ?string $opened = null;

    /** How many polls what is open could have filled, with others to list: every other one of them keeps a slot for the rotation. */
    private int $polls = 0;

    /** @var array<array-key, RemoteStamp> files a listing found newer there => the latest stamp found, till a fetch asked for it is written: their folder is not all here */
    private array $behind = [];

    /** @var array<array-key, array{int, string}> folders the server refused to list => how many times in a row, and why the last */
    private array $refused = [];

    /** @var array<array-key, true> folders the server no longer has, kept here for what the user put in them: not asked for, till a listing of their folder names them again */
    private array $goneThere = [];

    /**
     * What each poll lists, $batch at most: the folders of what is open
     * first, each in turn by name when there are more of them than slots —
     * but every other poll keeps one slot, when there is any other, for the
     * rotation through the rest of $listed, each on after the folder it
     * listed last: every folder in turn, neither starving the other. The caller
     * hands it only what is due: what it leaves out, its slot goes on.
     *
     * @param list<string> $open
     * @param list<string> $listed
     *
     * @return list<string>
     */
    public function poll(array $open, array $listed, int $batch): array
    {
        $rest = \array_values(\array_diff($listed, $open));
        $kept = [] !== $rest && \count($open) >= $batch && 1 === (++$this->polls % 2) ? 1 : 0;
        $next = self::turn($open, $batch - $kept, $this->opened);
        $this->opened = \array_last($next) ?? $this->opened;
        $rotated = self::turn($rest, $batch - \count($next), $this->rotated);
        $this->rotated = \array_last($rotated) ?? $this->rotated;

        return [...$next, ...$rotated];
    }

    /**
     * A listing of $dir landed: of the folders it no longer names, $kept stay
     * here for the user's — asked for, each would be refused, and said, every
     * time. What it says of $dir's names replaces what an earlier one said.
     *
     * @param list<string> $kept
     */
    public function keptHere(string $dir, array $kept): void
    {
        $this->goneThere =
            \array_filter($this->goneThere, static fn (int|string $at): bool => RemotePaths::parent((string) $at) !== $dir, \ARRAY_FILTER_USE_KEY) + \array_fill_keys($kept, value: true);
    }

    /** A listing found the server's $relative at $stamp, newer than what is here: behind till a fetch asked for it is written. */
    public function behind(string $relative, RemoteStamp $stamp): void
    {
        $this->behind[$relative] = $stamp;
    }

    /**
     * A fetch of $relative written here at $fetched, asked for what a
     * listing found at $asked (null: asked by a tab, not a listing): the
     * latest found come if it is that one, or what came is of its stamp —
     * one asked before is otherwise older than what was found since,
     * whatever stamp it lands under. The stamp found, when it came: the
     * one a listing says of it, asked for now.
     */
    public function written(string $relative, ?RemoteStamp $asked, RemoteStamp $fetched): ?RemoteStamp
    {
        $found = $this->behind[$relative] ?? null;
        if (null === $found || !\in_array(true, [true === $asked?->equals($found), $fetched->equals($found)], strict: true)) {
            return null;
        }
        unset($this->behind[$relative]);

        return $found;
    }

    /** A listing found what is here at $relative of the stamp it lists, a folder there, or ours landed over it: not behind. */
    public function caughtUp(string $relative): void
    {
        unset($this->behind[$relative]);
    }

    /**
     * Whether a newer copy of $relative a listing found is not here: its
     * fetch on its way, refused, or not written. One fetched under another
     * stamp than its listing says (an FTP MLSD and its HEAD) is not.
     */
    public function isBehind(string $relative): bool
    {
        return \array_key_exists($relative, $this->behind);
    }

    /** $relative made here where nothing stood: on its way there, not gone there. */
    public function madeHere(string $relative): void
    {
        $this->goneThere = RemotePaths::without($this->goneThere, $relative);
    }

    /** Whether $relative is at or under a folder the server no longer has, kept here: never asked for. */
    public function goneThere(string $relative): bool
    {
        return [] === RemotePaths::withoutEach([$relative => true], RemotePaths::paths($this->goneThere));
    }

    /** A listing asked now: its number. */
    public function listing(): int
    {
        return ++$this->asks;
    }

    /**
     * Whether the whole tree is to be asked for now: not yet this session —
     * or lost with the link since — or, once $pending changes of ours are
     * all answered, again for what it left under one.
     */
    public function due(int $pending): bool
    {
        return !$this->walked || ($this->again && 0 === $pending && [] === $this->held);
    }

    /** The walk is on its way, or about to be: not asked twice. */
    public function walking(): void
    {
        $this->walked = true;
        $this->again = false;
    }

    /** The walk was lost with the link: asked again once it is back. Lost before its answer came, it failed nothing. */
    public function walkAgain(): void
    {
        $this->walked = false;
        $this->held = [];
        $this->saves = [];
    }

    /**
     * A walk asked now, while changes of ours are on their way to $held —
     * $saves of them saves: its number — a listing asked after it numbers
     * higher.
     *
     * @param list<string> $held
     * @param list<string> $saves
     */
    public function walk(array $held, array $saves): int
    {
        $this->held[++$this->asks] = $held;
        $this->saves[$this->asks] = $saves;

        return $this->asks;
    }

    /** The walk numbered $ask landed whole: another may be asked. */
    public function walkLanded(int $ask): void
    {
        unset($this->held[$ask], $this->saves[$ask]);
    }

    /**
     * Whether the walk $ask's $relative is at or under what a change of ours
     * was on its way to as it was asked — moved or removed, made or written
     * since, whatever chunk it lands in: left, and asked again, once nothing
     * of ours is queued and the walk has landed, for what is there then — a
     * move or a remove the server refuses leaves it there. A file saved
     * needs no second walk.
     */
    public function heldBack(string $relative, int $ask): bool
    {
        $held = $this->held[$ask] ?? [];
        $under = \array_any($held, static fn (string $path): bool => \str_starts_with($relative, $path.'/'));
        $at = \in_array($relative, $held, strict: true);
        $this->again = $this->again || $under || ($at && !\in_array($relative, $this->saves[$ask] ?? [], strict: true));

        return $under || $at;
    }

    /** The listing numbered $ask of $dir landed. */
    public function landed(string $dir, int $ask): void
    {
        $this->landed[$dir] = $ask;
    }

    /** The walk's answer came, now. */
    public function walkAnswered(): void
    {
        $this->answered = $this->asks;
    }

    /** The walk could not write $entry. */
    public function failed(RemoteEntry $entry): void
    {
        $this->failing[$entry->name] = $entry->isDir;
    }

    /** Whether what the walk could not write at $relative is a folder on the server; null if it wrote it, or never tried. */
    public function failingFolder(string $relative): ?bool
    {
        return $this->failing[$relative] ?? null;
    }

    /** $relative is written here, by whatever: the walk's failure of it is over. */
    public function wrote(string $relative): void
    {
        unset($this->failing[$relative]);
    }

    /**
     * What the walk could not write at or under $relative — none for null,
     * out of the project: a make there is to say which it wrote.
     *
     * @return list<string>
     */
    public function failingUnder(?string $relative): array
    {
        return \array_values(\array_filter(
            RemotePaths::paths($this->failing),
            static fn (string $path): bool => null !== $relative && null !== RemoteIndex::moved($path, $relative, $relative),
        ));
    }

    /**
     * $from moved here to $to: what the walk could not write under it, it
     * could not write there — but what a listing since said, or no longer
     * has, is over first (all of it, as {@see takeFailing()} would): that
     * listing is of the old name. What was listed at $to is no longer what
     * is there: its listings settle nothing of what moved there.
     */
    public function moved(string $from, string $to): void
    {
        $this->failing = RemotePaths::movedKeys(\array_intersect_key($this->failing, \array_flip($this->stillFailing())), $from, $to);
        $this->landed = RemotePaths::without($this->landed, $to);
        $this->goneThere = RemotePaths::movedKeys($this->goneThere, $from, $to);
        $this->behind = RemotePaths::movedKeys($this->behind, $from, $to); // the server's newer copy is moved there too
    }

    /**
     * The server refused to list $dir, saying $error: how many times in a
     * row it did so — the count started again when it says something else.
     */
    public function refused(string $dir, string $error): int
    {
        [$times, $said] = $this->refused[$dir] ?? [0, $error];
        $this->refused[$dir] = [$said === $error ? $times + 1 : 1, $error];

        return $this->refused[$dir][0];
    }

    /** @return list<string> the folders the server refused to list, in a row till now */
    public function refusedFolders(): array
    {
        return RemotePaths::paths($this->refused);
    }

    /** $dir, and all under it, gone from here: its refusals over — made again, refused, it is a first. */
    public function notRefused(string $dir): void
    {
        $this->refused = RemotePaths::without($this->refused, $dir);
    }

    /** $dir listed: a refusal of it after this is the first again. */
    public function readable(string $dir): void
    {
        unset($this->refused[$dir]);
    }

    /** $relative, and all under it, gone or moved over here: what the walk could not write there is over. */
    public function forget(string $relative): void
    {
        $this->failing = RemotePaths::without($this->failing, $relative);
        $this->behind = RemotePaths::without($this->behind, $relative); // what stands there now is ours
        $this->refused = RemotePaths::without($this->refused, $relative); // made again, its refusal is said again
    }

    /**
     * What the walk could not write, taken as it lands: not what was written
     * since, nor what is in a folder whose listing asked after the walk's
     * answer came has landed — that listing said it, or the server no longer
     * has it. One asked before may never have had it: it ends nothing.
     *
     * @return list<string>
     */
    public function takeFailing(): array
    {
        $failing = $this->stillFailing();
        $this->failing = [];

        return $failing;
    }

    /** @return list<string> */
    private function stillFailing(): array
    {
        return \array_values(\array_filter(RemotePaths::paths($this->failing), fn (string $relative): bool => !$this->newerThan(RemotePaths::parent($relative), $this->answered)));
    }

    /**
     * The next $batch of $folders, by name, after $last, round the list, each once.
     *
     * @param list<string> $folders
     *
     * @return list<string>
     */
    private static function turn(array $folders, int $batch, ?string $last): array
    {
        \sort($folders, \SORT_STRING);
        $after = \array_filter($folders, static fn (string $folder): bool => null !== $last && \strcmp($folder, $last) > 0);
        $round = [...$after, ...\array_diff($folders, $after)];

        return \array_slice($round, offset: 0, length: \max(0, $batch)); // none, not all but some, for a batch the kept slot outgrows
    }

    /** Whether a listing of $dir asked after $ask has landed. */
    public function newerThan(string $dir, int $ask): bool
    {
        return ($this->landed[$dir] ?? 0) > $ask;
    }
}
