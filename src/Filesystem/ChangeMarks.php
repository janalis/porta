<?php

declare(strict_types=1);

namespace Porta\Filesystem;

use Symfony\Component\Filesystem\Filesystem;

/**
 * Each change of ours to a remote project numbered — as it is queued, and
 * again as the server answers it — and each path it touched, and the folder
 * holding it, marked with that number. What was asked of the server carries
 * the number it was asked at: an answer that lands after a change of ours
 * there describes a server that is gone.
 *
 * A listing that started before a change of ours in its folder put a renamed
 * file back as an empty placeholder and dropped its new name, blanking the
 * open buffer, whose next save then sent the blank over the real file: such
 * a listing is dropped, and the folder listed again ({@see changedSince()}).
 *
 * A move or a remove is kept as it is queued, so an answer about a path asked
 * before one follows the file ({@see whereNow()}): a refusal or a conflict is
 * kept under its new name, or only said once it went; a fetch is not landed at
 * a name it no longer has, nor over a change of ours queued since
 * ({@see overtaken()}). Only what was queued after the ask counts — a rename
 * already on its way when a file under it was asked for does not.
 */
final class ChangeMarks
{
    private int $count = 0;

    /** @var array<array-key, int> path or folder => the number of the last change of ours there */
    private array $changedAt = [];

    /** @var array<array-key, int> path => the number of the last change of ours to that path itself, its folder not counted */
    private array $touchedAt = [];

    /** @var array<array-key, int> path => the number of the last change of ours to it queued — not answered */
    private array $queuedAt = [];

    /** @var list<array{int, string, string|null}> each move as it was queued: its number, from, to — null for a remove */
    private array $moves = [];

    /** The moves the server refused: where it still has what is here under a new name. */
    public readonly RefusedMoves $refusedMoves;

    /** What was written here and has not reached the server: kept for the next session. */
    public readonly UnsentWrites $unsentWrites;

    /** The moves, removals and makes the server has not answered: kept for the next session. */
    public readonly UnsentChanges $unsentChanges;

    public function __construct(string $root, Filesystem $fs)
    {
        $this->refusedMoves = new RefusedMoves($root, $fs);
        $this->unsentWrites = new UnsentWrites($root, $fs);
        $this->unsentChanges = new UnsentChanges($root, $fs);
    }

    /**
     * Number a change of ours, and mark each path it touches and the folder
     * holding it with that number.
     *
     * @param list<string> $relatives
     */
    public function mark(array $relatives): void
    {
        ++$this->count;
        foreach ($relatives as $relative) {
            $this->changedAt[$relative] = $this->count;
            $this->touchedAt[$relative] = $this->count;
            $this->changedAt[self::parent($relative)] = $this->count;
        }
    }

    /**
     * {@see mark()} a change as it is queued.
     *
     * @param list<string> $relatives
     */
    public function queued(array $relatives): void
    {
        $this->mark($relatives);
        foreach ($relatives as $relative) {
            $this->queuedAt[$relative] = $this->count;
        }
    }

    /**
     * $from, and all under it, is moved to $to — or, null, removed — by a
     * change about to be queued: numbered before it, so that change's own
     * answers are not about a path it moved.
     */
    public function moving(string $from, ?string $to): void
    {
        ++$this->count;
        $this->moves[] = [$this->count, $from, $to];
    }

    /** The number of the last change of ours: what is asked now carries it. */
    public function count(): int
    {
        return $this->count;
    }

    /** @return array<array-key, int> path => the number of the last change of ours to that path itself */
    public function touched(): array
    {
        return $this->touchedAt;
    }

    /** Whether $relative, or the folder holding it, saw a change of ours after number $asked — or a folder above it moved or went. */
    public function changedSince(string $relative, int $asked): bool
    {
        return \max($this->changedAt[$relative] ?? 0, $this->changedAt[self::parent($relative)] ?? 0) > $asked || $relative !== $this->whereNow($relative, $asked);
    }

    /**
     * Where what was at $relative when number $asked was asked is now — moved
     * with it, or under a folder that moved — or null once removed or moved
     * over.
     */
    public function whereNow(string $relative, int $asked): ?string
    {
        $now = $relative;
        // Only the moves since: found by halves, numbered in order — a long session's thousands are not walked by each answer.
        foreach (\array_slice($this->moves, self::firstAfter($this->moves, $asked)) as [, $from, $to]) {
            $moved = null === $now ? null : RemoteIndex::moved($now, $from, $to ?? $from);
            $now = match (true) {
                null === $moved => $now,
                null === $to => null, // removed, or moved over
                default => $moved,
            };
        }

        return $now;
    }

    /**
     * Whether an answer about $relative asked at number $asked is about what
     * is no longer there: it moved or went since, or a change of ours to it
     * was queued since.
     */
    public function overtaken(string $relative, int $asked): bool
    {
        return $relative !== $this->whereNow($relative, $asked) || ($this->queuedAt[$relative] ?? 0) > $asked;
    }

    /**
     * Where in $moves the first numbered after $asked is: the count of them, none is.
     *
     * @param list<array{int, string, string|null}> $moves
     */
    private static function firstAfter(array $moves, int $asked): int
    {
        [$low, $high] = [0, \count($moves)];
        while ($low < $high) {
            $middle = \intdiv($low + $high, num2: 2);
            [$low, $high] = $moves[$middle][0] > $asked ? [$low, $middle] : [$middle + 1, $high];
        }

        return $low;
    }

    private static function parent(string $relative): string
    {
        $slash = \strrpos($relative, needle: '/');

        return false === $slash ? '' : \substr($relative, offset: 0, length: $slash);
    }
}
