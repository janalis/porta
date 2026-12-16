<?php

declare(strict_types=1);

namespace Porta\Filesystem;

use Porta\Support\JsonFile;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Where the server has what is here under another name: a move it refused was
 * made here and not there, so the name it landed at here is someone else's
 * there, or nothing. Unasked, what was done next with the file here was done
 * to theirs — removed with it, renamed with it, moved over.
 *
 * Told and asked as the server answers, in the order of the queue and by the
 * names changes were sent under, never as a change is queued: one queued
 * behind a move still on its way does not know yet whether that move is
 * refused. Told only once the server answered yes: a change whose link was
 * lost is tried again, and asks again.
 *
 * A name a refused move left, or found taken, is nobody's here till it was
 * shown: a listing landed the file, or what is in the folder, or lacks the
 * name — or an upload of ours landed there. Not for a make of it, which says
 * yes to a folder that is there, nor its name in the listing of the folder
 * above, nor a removal refused. A folder there whose content was not shown
 * ({@see $unshown}) is moved with it, but not removed nor moved over.
 *
 * Kept beside the {@see RemoteIndex}, which calls the new name ours in the
 * next session too. Written by {@see save()}, not by each change: a listing
 * lands thousands of names. What a walk or a search lands waits for the next
 * of those: lost, the next session only asks for more than it had to.
 */
final class RefusedMoves
{
    /** @var array<array-key, string|null> path here => the server's name for it, its own where a folder above it is elsewhere; null where it has none, or where what it has there is not here: what a refused move left, or found, at a name nothing landed at since */
    private array $there = [];

    /** @var array<array-key, true> folder here => what the server has in it was not shown yet: theirs may be in it */
    private array $unshown = [];

    /** @var array<array-key, true> file an upload of ours landed at this session, by the server's name for it now */
    private array $sent = [];

    /** @var array<array-key, true> folder made here this session, not moved as itself since: what the server has at that name may be this one, not what is kept from there */
    private array $remade = [];

    /** @var array<array-key, true> folder new here whose make was refused, not listed since: nothing of ours in it */
    private array $unmade = [];

    /** @var array{array<array-key, string|null>, array<array-key, true>} what the file says: {@see $there}, {@see $unshown} */
    private array $saved = [[], []];

    /** Where they are kept, in the project: Porta's own. */
    private const string FILE = '.porta/remote-refused-moves.json';

    public function __construct(
        private readonly string $root,
        private readonly Filesystem $fs,
    ) {}

    /**
     * The project is a remote one, opening: the names the session before left
     * as not ours are not till they are shown in this one. Nor where ours is:
     * this session lists what the server has at both names, ours back at the
     * old one.
     */
    public function open(): void
    {
        $read = JsonFile::read($this->root.'/'.self::FILE) ?? [];
        $there = \is_array($read['there'] ?? null) ? $read['there'] : [];
        $unshown = \is_array($read['unshown'] ?? null) ? $read['unshown'] : [];
        $this->there = \array_map(static fn (int|string $path): ?string => (string) $path === $there[$path] ? (string) $path : null, \array_combine(\array_keys($there), \array_keys($there)));
        $this->unshown = \array_fill_keys(\array_filter($unshown, \is_string(...)), value: true);
        $this->saved = [$this->there, $this->unshown];
    }

    /** Write what changed since the last save; nothing left to tell, no file. One that fails is tried again by the next: a save never throws into the loop. */
    public function save(): void
    {
        $now = [$this->there, $this->unshown];
        if ($now === $this->saved) {
            return;
        }
        // @mago-expect lint:no-empty-catch-clause -- left over, it is tried again at the next save
        try {
            $file = $this->root.'/'.self::FILE;
            $left = [[], []] === $now ? null : ['there' => $this->there, 'unshown' => RemotePaths::paths($this->unshown)];
            null === $left ? JsonFile::removeInProject($this->fs, $this->root, $file) : null;
            $this->saved = null === $left || JsonFile::writeInProject($this->fs, $this->root, $file, $left) ? $now : $this->saved;
        } catch (IOExceptionInterface) {
        }
    }

    /**
     * $source moved to $target, sent from where the server has it. Onto a
     * name it was $seen to hold it is replaced, but not where what it holds
     * there is not what was here ({@see RemotePaths::move()}). Back where the
     * server has it still, there is nothing to send. A folder elsewhere whose
     * content here and there parted since is not moved on: whole, it would
     * leave behind, bring back or take away what parted. $settled is told
     * when what an earlier move left elsewhere is where it is here again.
     * Refused, it may have been made all the same, its answer lost with the
     * link: what is at $target then is of stamp $of, as what was moved — or,
     * tried again, is not what was there before, of stamp $over, null where
     * that cannot be told: a folder ({@see unlessMade()}).
     *
     * @param \Closure(): void $settled
     *
     * @return \Closure(RemoteTransport, \Closure(?string): void): void
     */
    // @mago-expect lint:no-boolean-flag-parameter -- whether the server was known to hold $target: the one fact of it the move needs
    public function move(string $source, string $target, bool $seen, ?RemoteStamp $of, ?RemoteStamp $over, \Closure $settled): \Closure
    {
        $tried = false;

        return function (RemoteTransport $transport, \Closure $answered) use ($source, $target, $seen, $of, $over, $settled, &$tried): void {
            $from = $this->at($source);
            $done = function (?string $why) use ($source, $from, $target, $settled, $answered): void {
                if (null === $why) {
                    $this->moved($source, (string) $from, $target);
                    $from === $source ? null : $settled();
                }
                $answered($why);
            };
            $onto = $seen && !$this->hides($target);
            $again = $tried && $onto === $seen; // onto what is not here, refused: theirs is there still
            $tried = true;
            $made = static fn (RemoteStamp $now): bool => true === $of?->equals($now) || ($again && ($seen ? false : null) === $over?->equals($now));
            match (true) {
                null === $from => $done($source.' is only here: save it, or what is in it, to send it'),
                $from !== $source && ($this->parted($source) || [] !== \array_diff_key($this->remade, RemotePaths::without($this->remade, $from))) => $done($source
                .' is not on the server as it is here: move what is in it'),
                $from === $target => self::ask($transport, $from, static fn (RemoteEntry|string|null $there) => $done($there instanceof RemoteEntry ? null : $from.' is not on the server any more')),
                default => RemotePaths::move($from, $target, $onto)(
                    $transport,
                    static fn (?string $why) => null === $why || $transport->refusesLogin($why) // no more to ask then: one more refused
                        ? $done($why)
                        : self::unlessMade($transport, $from, $target, $made, $why, $done),
                ),
            };
        };
    }

    /** The move of $source to $target refused for good: what is at $target here is where it was there. */
    public function refused(string $source, string $target): void
    {
        $from = $this->at($source);
        $this->remade = $from === $source ? RemotePaths::without($this->remade, $source) : $this->remade; // the one made, itself
        // What it left at its old name is not here any more: not to be removed with its folder, nor moved with it.
        $this->there = [$target => $from, $source => null] + RemotePaths::movedKeys(RemotePaths::without($this->there, $target), $source, $target);
        $this->unshown = RemotePaths::movedKeys(RemotePaths::without($this->unshown, $target), $source, $target);
    }

    /**
     * $relative removed there — unless what the server has at that name is
     * not what was here: nothing is sent, and what was ours, where it still
     * is, comes back with the next listing. A folder that holds such a name
     * is refused: what is there was never shown here, or is all the server
     * has of what is kept here under another name. One $new here, no upload of it
     * landed as it was removed, is sent only if one landed since: what is there
     * else was never shown.
     *
     * @return \Closure(RemoteTransport, \Closure(?string): void): void
     */
    public function remove(string $relative, bool $isDir, bool $new = false): \Closure
    {
        return function (RemoteTransport $transport, \Closure $answered) use ($relative, $isDir, $new): void {
            match (true) {
                $this->elsewhere($relative) => $answered($this->gone($relative)),
                $new && $this->neverSent($relative) => $answered(null),
                $this->hides($relative) => $answered($relative.' is not here as the server has it: not removed'),
                default => $transport->remove($relative, $isDir, function (?string $why) use ($relative, $answered): void {
                    $this->sent = null === $why ? RemotePaths::without($this->sent, $relative) : $this->sent;
                    $answered($why);
                }),
            };
        };
    }

    /** The removal of folder $relative refused for good: gone from here, what is there at the names it held is not here. */
    public function notRemoved(string $relative): void
    {
        $told = $this->there + $this->unshown;
        $under = \array_diff_key($told, RemotePaths::without($told, $relative));
        $this->there = \array_fill_keys(\array_keys($under), value: null) + $this->there;
        $this->unshown = RemotePaths::without($this->unshown, $relative);
    }

    /**
     * Folder $dir listed, $names in it and $failed of them not written here:
     * shown here now, unless some failed — and a name it lacks hides nothing.
     *
     * @param list<string> $names
     * @param list<string> $failed
     */
    public function listed(string $dir, array $names, array $failed): void
    {
        unset($this->unmade[$dir]); // a folder there: listed, shown
        if ([] === $this->there && [] === $this->unshown && [] === $this->sent) {
            return; // nothing was refused: every poll lists
        }
        $has = \array_map(static fn (string $name): string => RemotePaths::join($dir, $name), $names);
        $unseen = \array_diff_key(
            \array_filter($this->there, \is_null(...)) + $this->unshown,
            \array_filter($this->there, static fn (?string $name, int|string $path): bool => null !== $name && $name !== (string) $path, \ARRAY_FILTER_USE_BOTH),
        );
        \array_key_exists($dir, $unseen) ? $this->own($dir) : null;
        $stands = \array_fill_keys(['', ...$has], value: true); // '': of another folder, not lacked by this one
        // Ours is gone, by the server's name: this listing is of what is there at $dir, kept here or not.
        $this->sent = \array_filter($this->sent, static fn (int|string $path): bool => \array_key_exists((string) RemotePaths::childOf($dir, (string) $path), $stands), \ARRAY_FILTER_USE_KEY);
        if ($this->elsewhere($dir)) {
            return; // of what is there at its name here, not of what is here
        }
        $this->unshown = \array_diff_key($this->unshown, [$dir => true]) + ([] === $failed ? [] : \array_fill_keys(\array_keys(\array_intersect_key([$dir => true], $unseen)), value: true));
        // Nor of what is in a folder elsewhere: that is told apart from this name.
        $lacks = fn (int|string $path): bool => (
            \in_array($this->at(RemotePaths::parent((string) $path)), [null, RemotePaths::parent((string) $path)], strict: true)
            && !\array_key_exists((string) RemotePaths::childOf($dir, (string) $path), $stands)
        );
        $this->there = \array_filter($this->there, static fn (?string $name, int|string $path): bool => null !== $name || !$lacks($path), \ARRAY_FILTER_USE_BOTH);
        $this->unshown = \array_filter($this->unshown, fn (int|string $path): bool => $this->elsewhere((string) $path) || !$lacks($path), \ARRAY_FILTER_USE_KEY);
        // Its own name, told apart from a folder not shown: nothing to tell once that one is.
        $this->there = \array_filter(
            $this->there,
            fn (?string $name, int|string $path): bool => $name !== (string) $path || $this->elsewhere(RemotePaths::parent($name)) || $this->inUnshown($name),
            \ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * What is at $relative here, fetched from where the server has it.
     *
     * @param \Closure(RemoteFile|string): void $done
     */
    public function fetch(RemoteTransport $transport, string $relative, \Closure $done): void
    {
        // In a folder there by name only, what is there by this one is what is asked for: shown by this.
        $theirs = $this->byName($relative);
        $from = $theirs ? $relative : $this->at($relative);
        // Asked behind a move then refused, what came is theirs: asked again, from where ours is.
        null === $from
            ? $done(self::onlyHere($relative))
            : $transport->fetch($from, function (RemoteFile|string $answer) use ($transport, $relative, $done, $theirs, $from): void {
                $answer instanceof RemoteFile && $this->byName($relative) ? $this->own($relative) : null;
                $theirs || $from === $this->at($relative) ? $done($answer) : $this->fetch($transport, $relative, $done);
            });
    }

    /** Whether $relative is in a folder whose content was not shown, nothing told of $relative itself. */
    private function byName(string $relative): bool
    {
        return null === $this->at($relative) && !\array_key_exists($relative, $this->there) && $this->inUnshown($relative);
    }

    /** An upload sent to $relative landed there: the user's own, there as it is here. */
    public function sent(string $relative): void
    {
        $this->lost($relative);
        $this->noFolder($relative);
        $this->landed($relative);
        $this->sent[$relative] = true;
    }

    /** Whether no upload of ours landed at $relative this session, that still stands there. */
    public function neverSent(string $relative): bool
    {
        return !\array_key_exists($relative, $this->sent);
    }

    /**
     * An upload to $relative, sent against $expected, answered: refused
     * against nothing — null — someone else's is there, not shown here.
     */
    public function answered(string $relative, ?RemoteStamp $expected, RemoteStamp|string|null $answer): void
    {
        if (null === $answer && true === $expected?->isAbsent() && !$this->elsewhere($relative)) {
            $this->there[$relative] = null;
        }
    }

    /** A make of $relative, new here, was refused: what the server has at its name, if anything, is not ours, nor shown. */
    public function unmade(string $relative): void
    {
        $this->there[$relative] = null; // sent under its own name, and refused there: by none
        $this->unmade[$relative] = true;
    }

    /** Whether $relative is a folder whose make was refused, not listed since: nothing of ours in it to overwrite. */
    public function isUnmade(string $relative): bool
    {
        return \array_key_exists($relative, $this->unmade);
    }

    /** Folder $relative, new here, made there: by its own name — one there already says yes too, where something may be that was not shown. */
    public function made(string $relative): void
    {
        if (\array_key_exists($relative, $this->unmade)) {
            unset($this->unmade[$relative], $this->there[$relative]); // refused before, made only where nothing was: ours
        }
        $this->folder($relative, null === $this->at($relative) ? [$relative => true] : []);
        $this->remade[$relative] = true;
    }

    /** Folder $relative is named by the listing of the one above: there, what is in it not shown where it was not the user's. */
    public function named(string $relative): void
    {
        $this->folder($relative, $this->elsewhere($relative) ? [$relative => true] : []);
    }

    /**
     * Whether what would be sent to $relative, $known there by its stamp, is
     * sent against nothing: what is there is not here — or, not known here
     * any more, is all the server has of what is kept under another name.
     */
    public function isTaken(string $relative, ?RemoteStamp $known): bool
    {
        return $this->elsewhere($relative) || (null === $known && $this->hides($relative));
    }

    /** Whether what the server has at $relative is not what is there here. */
    public function elsewhere(string $relative): bool
    {
        return $relative !== $this->at($relative);
    }

    /** Whether the server has what is at $relative here by no name told. */
    public function isNowhere(string $relative): bool
    {
        return null === $this->at($relative);
    }

    /** The file at $relative here is what the server has there: a listing landed it. */
    public function landed(string $relative): void
    {
        // A file now. Asked by its name first: a walk lands thousands, and a folder it was is told by {@see noFolder()}.
        \array_key_exists($relative, $this->unshown) ? $this->noFolder($relative) : null;
        $this->own($relative);
    }

    /** No folder is at $relative any more: nothing is told of what was in it. */
    public function noFolder(string $relative): void
    {
        $this->there = RemotePaths::without($this->there, $relative);
        $this->unshown = RemotePaths::without($this->unshown, $relative);
    }

    /** What is at $relative here is what the server has there. */
    private function own(string $relative): void
    {
        if ([] === $this->there && [] === $this->unshown) {
            return; // nothing was refused: a walk lands thousands
        }
        unset($this->there[$relative]);
        if ($relative !== $this->at($relative)) {
            $this->there[$relative] = $relative; // not `+=`, which copies all of it for each name landed
        }
    }

    /**
     * $relative on the server is the user's own again, or gone: no longer
     * what a refused move left there — itself, what is in it, or its place
     * in a folder that was left there.
     */
    private function lost(string $relative): void
    {
        $parted = [];
        foreach ($this->there as $here => $name) {
            $within = null === $name ? null : RemoteIndex::moved($relative, $name, (string) $here);
            $parted += null === $within ? [] : [$within => null];
            $this->there[$here] = null === $name || null !== RemoteIndex::moved($name, $relative, $relative) ? null : $name;
        }
        $this->there += $parted;
    }

    /** Whether something under folder $relative is told apart from it: the server's folder does not hold what it holds here. */
    private function parted(string $relative): bool
    {
        $at = (string) $this->at($relative);

        return \array_any($this->there, static fn (?string $name, int|string $path): bool => !\in_array(RemoteIndex::moved((string) $path, $relative, $at), [null, $name], strict: true));
    }

    /** Whether a folder above $relative was not shown, by its name here. */
    private function inUnshown(string $relative): bool
    {
        $folder = RemotePaths::parent($relative);
        while ('' !== $folder && !\array_key_exists($folder, $this->unshown)) {
            $folder = RemotePaths::parent($folder);
        }

        return '' !== $folder;
    }

    /** @param array<array-key, true> $unshown */
    private function folder(string $relative, array $unshown): void
    {
        $in = $this->inUnshown($relative);
        $this->own($relative);
        if ($in || [] !== $unshown) {
            $this->unshown[$relative] = true;
        }
    }

    /** Whether the server has at $relative, or under it, what is not there here — or is here under another name. */
    private function hides(string $relative): bool
    {
        $in = static fn (?string $path): bool => null !== $path && null !== RemoteIndex::moved($path, $relative, $relative);

        return \array_any(RemotePaths::paths($this->unshown), $in) || \array_any([$relative => $this->at($relative)] + $this->there, function (?string $name, int|string $here) use (
            $relative,
            $in,
        ): bool {
            $kept = null === $name ? null : RemoteIndex::moved($relative, $name, (string) $here);

            return $name !== (string) $here && ($in((string) $here) || $in($name) || (null !== $kept && $this->at($kept) === $relative));
        });
    }

    /** $relative, which the server has elsewhere, is gone from here: what it has there, at either name, is not here. */
    private function gone(string $relative): null
    {
        $this->unshown = RemotePaths::without($this->unshown, $relative);
        $this->there = [$relative => null] + RemotePaths::without($this->there, $relative);

        return null;
    }

    /**
     * A move refused for $why, with $from no longer there, and at $target
     * what $is it: made, its answer lost with the link.
     *
     * @param \Closure(RemoteStamp): bool $is
     * @param \Closure(?string): void     $done
     */
    private static function unlessMade(RemoteTransport $transport, string $from, string $target, \Closure $is, string $why, \Closure $done): void
    {
        self::ask($transport, $from, static fn (RemoteEntry|string|null $left) => null === $left
            ? self::ask($transport, $target, static fn (RemoteEntry|string|null $there) => $done($there instanceof RemoteEntry && $is($there->stamp) ? null : $why))
            : $done($why));
    }

    /**
     * $move — or, $size told, only where the server has at $source a file of
     * that size: the upload of it the session before sent, its answer lost.
     * Nothing there, or something else — someone's made since — there is
     * nothing of ours to move: answered as done, and the file goes as new
     * where it is. Why the server cannot be asked is the move's refusal.
     *
     * @param \Closure(RemoteTransport, \Closure(?string): void): void $move
     *
     * @return \Closure(RemoteTransport, \Closure(?string): void): void
     */
    public static function ifSent(\Closure $move, string $source, ?int $size): \Closure
    {
        return (
            null === $size
                ? $move
                : static function (RemoteTransport $transport, \Closure $answered) use ($move, $source, $size): void {
                    self::ask($transport, $source, static fn (RemoteEntry|string|null $there) => match (true) {
                        \is_string($there) => $answered($there),
                        $there instanceof RemoteEntry && !$there->isDir && $size === $there->stamp->size => $move($transport, $answered),
                        default => $answered(null),
                    });
                }
        );
    }

    /**
     * What the server has at $path, as its folder's listing says: null for nothing — or why that cannot be told.
     *
     * @param \Closure(RemoteEntry|string|null): void $told
     */
    private static function ask(RemoteTransport $transport, string $path, \Closure $told): void
    {
        $folder = RemotePaths::parent($path);
        $transport->list($folder, static function (array|string $entries) use ($folder, $path, $told): void {
            $there = \is_string($entries) ? $entries : null;
            /** @var RemoteEntry $entry */
            foreach (\is_array($entries) ? $entries : [] as $entry) {
                $there = RemotePaths::join($folder, $entry->name) === $path ? $entry : $there;
            }
            $told($there);
        });
    }

    /** The server's name for what is at $relative here: the nearest one told, of it or a folder above it — none in a folder not shown. */
    private function at(string $relative): ?string
    {
        // Up its own folders, not through all told: a listing lands thousands of names, and asks of each.
        $hidden = false;
        for ($nearest = $relative; '' !== $nearest && !\array_key_exists($nearest, $this->there); $nearest = RemotePaths::parent($nearest)) {
            $hidden = $hidden || ($nearest !== $relative && \array_key_exists($nearest, $this->unshown));
        }
        $hidden = $hidden || ($nearest !== $relative && \array_key_exists($nearest, $this->unshown));
        $told = '' === $nearest ? '' : $this->there[$nearest];
        $name = null === $told ? null : $told.\substr($relative, \strlen($nearest));

        // In a folder there by its name here only, what is here was not shown; one under another name is ours.
        return $hidden && $name === $relative ? null : $name;
    }

    /** $from went to $target there, as $source did here: what was at $target is gone, and what is still under $from went along. */
    private function moved(string $source, string $from, string $target): void
    {
        $this->there = RemotePaths::movedKeys(RemotePaths::without($this->there, $target), $source, $target);
        $this->unshown = RemotePaths::movedKeys(RemotePaths::without($this->unshown, $target), $source, $target);
        $this->lost($target);
        // Back where it still was, nothing went there.
        $from === $target ? null : $this->went($from, $target, $source);
        $this->own($target);
        // It was elsewhere: what the server has at its name here is someone else's still.
        $this->there += $from === $source || $this->elsewhere($source) ? [] : [$source => null];
    }

    /** $from went from the server to $target: a folder here whose place there it was in holds it no more, but at $source, gone from here too. */
    private function went(string $from, string $target, string $source): void
    {
        $inIt = \array_filter($this->there, static fn (?string $name): bool => null !== $name && $name !== $from && null !== RemoteIndex::moved($name, $from, $from));
        $this->sent = RemotePaths::movedKeys($this->sent, $from, $target); // ours still, by its new name
        $this->lost($from);
        $this->there = \array_map(static fn (?string $name): ?string => RemoteIndex::moved((string) $name, $from, $target), $inIt) + $this->there;
        unset($this->there[$source]);
        // What it left there is gone: its old name hides nothing, nor do those under it.
        $this->there = RemotePaths::without(\array_filter($this->there, \is_null(...)), $from) + \array_filter($this->there, \is_string(...));
        $this->unshown = RemotePaths::without($this->unshown, $from);
    }

    private static function onlyHere(string $relative): string
    {
        return $relative.' is only here: save it to send it';
    }
}
