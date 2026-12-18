<?php

declare(strict_types=1);

namespace Porta\Filesystem;

use Porta\Container\AsIdeService;
use Porta\Editor\BufferManager;
use Porta\Event\StatusCellsChanged;
use Porta\I18n\Translator;
use Porta\Search\FileIndex;
use Porta\Search\ProjectSearch;
use Porta\Support\ComposerLayout;
use Porta\Support\Files;
use Porta\Support\JsonFile;
use Porta\Ui\Glyphs;
use Porta\Workbench\Menu\MenuItem;
use Porta\Workbench\Notifier;
use Porta\Workbench\StatusCell;
use Porta\Workbench\StatusSegment;
use Porta\Workbench\StatusTone;
use Psr\EventDispatcher\EventDispatcherInterface;
use Revolt\EventLoop;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A server's project, seen through its local cache.
 *
 * The cache holds the server's tree as far as anyone has looked: a directory
 * is listed the first time the tree shows it, and every file it holds lands as
 * an empty placeholder. A file's content is fetched the first time it is
 * opened. So everything that only lists or stats works on the cache as on any
 * project, and only what reads content waits — once per file.
 *
 * A change goes to the cache at once and to the server behind it, through the
 * {@see ChangeQueue}. A save while the file's upload is still waiting only
 * changes what that upload sends, so ten saves in a row upload once or twice,
 * never ten times; and an upload is refused when the server's copy changed
 * since it was fetched — the next save overwrites, as the editor's own
 * "changed on disk" does.
 *
 * `.porta/` and `.porta.json` stay on this machine: they are where Porta keeps
 * its state and settings for this copy, and the server's are not this
 * machine's to use.
 *
 * A failed call is first asked of the {@see RemoteLink}: while the link is
 * down, the change that failed waits at the head of the queue, what was being
 * read waits with it, and the poll stops asking. A change the server REFUSED
 * stays here, unsent: no listing or fetch overwrites it, and the next save of
 * it tries again.
 */
#[AsIdeService]
#[AsTaggedItem(priority: 240)]
final class RemoteFilesystem implements ProjectFilesystem, StatusSegment
{
    public const float POLL_SECONDS = 3.0;
    /** How many directories one poll re-lists. */
    private const int POLL_BATCH = 2;
    private const string SLOT = 'remote';
    /** What could not be written here: a card of its own, which nothing else said replaces. */
    private const string UNWRITTEN_SLOT = 'remote-unwritten';
    /**
     * What a walk of the whole tree does not descend into: what go-to-file
     * leaves out by default ({@see FileIndex}), and Porta's own state.
     * {@see ProjectSearch::EXCLUDES} plus `.porta`, spelled out rather than
     * read from it: ProjectSearch depends on this class, and reading it here
     * would close a class cycle. A folder added there belongs here too.
     */
    private const array WALK_SKIP = ['.git', 'node_modules', 'vendor', '.idea', '.vscode', '.porta'];
    /** How many polls — half a minute — before a directory the server refused is asked again. */
    private const int RETRY_POLLS = 10;

    /** How many times a folder refused again and again waits twice as long as before, at most: sixteen times RETRY_POLLS, some eight minutes. */
    private const int RETRY_DOUBLINGS = 4;
    /** How many walked entries land per loop turn: the loop renders between them. */
    private const int WALK_CHUNK = 500;

    private readonly RemoteIndex $index;
    private readonly ChangeQueue $queue;
    /** @var array<array-key, bool> directories listed (or being listed) this session: true once a listing of it landed with all it named here (none failed, no newer copy still to come), or it was made here new */
    private array $listed = [];
    private readonly ListingOrder $order;
    private readonly UnwrittenNames $unwrittenNames;
    private readonly ChangeMarks $marks;

    /** @var array<array-key, true> listings in flight */
    private array $listing = [];

    /** @var array<array-key, array{then: \Closure(): void, failed: (\Closure(): void)|null}> fetches in flight: what runs when each lands, or will not */
    private array $fetching = [];
    /** Who else waits for a fetch, each told — {@see watch()}. */
    private readonly FetchWatchers $watchers;
    /** What a search found lands here — {@see found()}. */
    private readonly HitLanding $landing;
    /** @var array<array-key, int> uploads queued and not started, by path — a later save rides the same one */
    private array $uploading = [];
    /** @var array<int, string> what each queued upload will send */
    private array $bytes = [];
    /** @var array<int, true> queued uploads of a path moved over, gone, or copied over from here before they went: what they would send is no longer there */
    private array $dropped = [];
    private int $uploads = 0;
    /**
     * @var array<array-key, bool> paths whose content here was written here, until an upload of it lands — refused,
     *                             still; true while it is new: made here where nothing was, its server unasked — sent
     *                             against nothing ({@see RemoteStamp::absent()}), so one someone made there meanwhile
     *                             is not written over without a word
     */
    private array $written = [];
    /** @var array<array-key, int> path => the number of the last save there, moved with it */
    private array $saves = [];
    private int $saved = 0;
    /** @var array<array-key, RemoteStamp> path => the newer stamp a listing asked a fetch for, so a listing of that stamp does not ask again — forgotten when the fetch is not written here (asked again), an upload of it lands, or something is moved over it or it goes; moved away, it stays at the old name */
    private array $newer = [];
    /** @var array<int, int> upload => the number of the last save it sends */
    private array $saveOf = [];
    /** @var array<array-key, int> path => the number of the last save when its conflict was said: a save after it overwrites what the server has */
    private array $force = [];
    private ?RemoteTransport $transport = null;
    /** The last thing the server refused, until it next answers yes. */
    private ?string $trouble = null;
    /** Whether "no plugin serves this" was said: once is enough. */
    private bool $complained = false;
    /** @var array<array-key, true> directories asked for before a transport was there: the first poll lists them */
    private array $wanted = [];
    /** The vendor dir the server's composer.json moved, as the walk read it; null till then, or where none was moved. */
    private ?string $vendorPath = null;
    private int $polls = 0;
    /** @var array<array-key, int> directories the server refused to list, and the poll that asks again */
    private array $retry = [];
    private readonly string $realRoot;
    private readonly RemoteLink $link;
    /** @var array<array-key, true> empty files a copy of a placeholder made here, until its fetch answers — taken away, while still empty, if refused or not written; a lost link keeps them for the retry — or the project closes, which takes them away */
    private array $stubs = [];
    /** @var array<array-key, string> changes the server refused, and why: here, not there, until saved again */
    private array $unsent = [];

    public function __construct(
        private readonly ProjectLocation $location,
        private readonly string $rootDir,
        private readonly RemoteTransportSource $transports,
        private readonly Notifier $notifier,
        private readonly Translator $translator,
        private readonly BufferManager $buffers,
        private readonly FileIndex $files,
        private readonly EventDispatcherInterface $events,
        private readonly Filesystem $fs = new Filesystem(),
    ) {
        $this->realRoot = Files::canonical($rootDir);
        $this->index = new RemoteIndex($this->realRoot, $fs);
        \array_map($this->index->open(...), \array_filter([null !== $location->remote])); // never for a local project
        $this->queue = new ChangeQueue();
        $this->marks = new ChangeMarks($this->realRoot, $fs);
        \array_map($this->marks->refusedMoves->open(...), \array_filter([null !== $location->remote]));
        // Written here and not sent when the session before ended: still the user's, queued below.
        $this->written = \array_replace([], ...\array_map($this->marks->unsentWrites->open(...), \array_filter([null !== $location->remote]))); // a name of digits kept
        $this->order = new ListingOrder();
        $this->unwrittenNames = new UnwrittenNames();
        $this->watchers = new FetchWatchers();
        $this->landing = new HitLanding($this->realRoot, $this->ours(...), $this->landDirectory(...), $this->landFile(...));
        $host = $location->remote->host ?? '';
        $this->link = new RemoteLink(
            function (string $why) use ($host): void {
                $this->notifier->warn($this->translator->trans('Lost %host% (%why%) — trying again', ['%host%' => $host, '%why%' => $why]), slot: self::SLOT);
            },
            function (array $root) use ($host): void {
                $this->troubled(null);
                $this->notifier->flash($this->translator->trans('Back in touch with %host%', ['%host%' => $host]), seconds: 2.5, slot: self::SLOT);
                // Applied as it is: whatever was changed while the link was
                // down is still queued, which ours() leaves alone.
                $this->reconcile('', $root);
                $this->order->landed('', $this->order->listing());
            },
            $this->cellChanged(...),
        );
        // Nothing is asked of a plugin while the project opens: what is queued now waits for the first transport().
        \array_map($this->queue->wait(...), \array_filter([null !== $location->remote]));
        // Moved, removed or made by the session before and not answered: queued again first, in the order made — what
        // was written since is not theirs to forget (a removal does), and is sent after them by the name it has then.
        // Asked again over nothing written: a removal is sent, not taken for one of a file never sent. Kept aside, not lost.
        [$written, $this->written] = [$this->written, []];
        // A make asked again puts its folder back in the index: a move after it of that folder, or of one it is in,
        // moves it there too, as rename() did, and on with each move after — only that: what stands at the old name
        // since was put there after the move, and stays.
        $remade = [];
        \array_map(
            fn () => $this->marks->unsentChanges->open(
                /** @param array{dir: bool, size: int, mtime: int, fetched: bool}|null $over */
                function (string $from, string $to, ?array $over) use (&$remade): void {
                    \array_map(
                        fn (string $made) => $this->index->move($made, $to.\substr($made, \strlen($from))),
                        \array_filter(RemotePaths::paths(\array_filter($remade)), static fn (string $made): bool => null !== RemoteIndex::moved($made, $from, $to)),
                    );
                    $remade = RemotePaths::movedKeys($remade, $from, $to);
                    $this->index->save();
                    // As rename() does: a make asked again of the old name is listed where the move took it.
                    $this->listed = RemotePaths::movedKeys($this->listed, $from, $to);
                    $this->moveThere($from, $to, $over);
                },
                $this->removeRemote(...),
                function (string $path) use (&$remade): void {
                    $remade[$path] = !$this->index->isFolder($path);
                    $this->mkdirs($path);
                },
                RemotePaths::paths(\array_filter($written)),
            ),
            \array_filter([null !== $location->remote]),
        );
        $this->written = $written;
        // What was written here and never sent by the session before — queued now, before anything this one changes,
        // as a save of it is: against what the server had, before anything is listed, which would take it for the server's.
        $before = RemotePaths::paths($this->written);
        $here = \array_filter(
            $before,
            fn (string $relative): bool => !\in_array(false, [\is_file($this->absolute($relative)), !Files::throughLink($this->realRoot, $this->absolute($relative))], strict: true),
        );
        $this->written = \array_diff_key($this->written, \array_flip(\array_diff($before, $here))); // gone from here since: nothing to send
        // Not one unreadable here, which is not nothing: kept till a session can read it.
        $sent = \array_filter($here, fn (string $relative): bool => \is_readable($this->absolute($relative)));
        // No stamp to check it against — the index lost, or one never fetched, only listed: sent only where the server holds
        // nothing, never over what it has now, unseen since a session long gone. Refused, it is a conflict: saved again, it goes.
        $this->written = \array_replace($this->written, \array_fill_keys(\array_filter($sent, fn (string $relative): bool => null === $this->index->stamp($relative)), value: true));
        $this->marks->unsentWrites->save($this->written);
        \array_map(fn (string $relative) => $this->upload($relative, (string) Files::tryRead($this->absolute($relative))), $sent);
        \array_map($this->queue->resume(...), \array_filter([0 === $this->queue->pending()])); // nothing behind the wait: none
    }

    /** The project is closing: whatever the transport has in flight is not waited for. */
    public function close(): void
    {
        $this->takeAway(\array_keys($this->stubs)); // copies never answered: their files never made there, nor here
        $this->link->close();
        $this->transport?->close();
    }

    #[\Override]
    public function available(string $path, \Closure $then, ?\Closure $failed = null): bool
    {
        $relative = $this->placeholder($path);
        if (null === $relative) {
            return true;
        }
        $this->fetch($relative, $then, $failed);

        return false;
    }

    /**
     * Drop what is here of $path for what the server has: a save of it the
     * server refused, its own copy changed since ({@see conflict()}), is
     * forgotten, and the server's fetched over it — the tab, saved, reloads
     * with it. Out of reach, it is fetched once it is back, or by the next
     * session: the index's stamp is behind theirs — none known, one no
     * listing matches is recorded. Only a conflict is dropped so, and only once $ask says yes: a
     * save on its way, or anything else, is said to have nothing refused.
     *
     * @param \Closure(string): bool $ask the file, project-relative: whether to drop ours
     */
    public function takeTheirs(string $path, \Closure $ask): void
    {
        $relative = (string) $this->relative($path);
        $refused = !\in_array(true, [!\array_key_exists($relative, $this->force), $this->queue->touches($relative)], strict: true);
        \array_map(fn () => $this->notifier->flash($this->translator->trans('%file% has nothing the server refused', ['%file%' => \basename($path)])), \array_filter([!$refused]));
        if (!$refused || !$ask($relative)) {
            return;
        }
        unset($this->force[$relative], $this->unsent[$relative], $this->written[$relative]);
        // No stamp of theirs known — a file new here someone made there meanwhile, or one the index lost —
        // nothing would find theirs newer: one no listing ever matches is, so the next fetches theirs, and a save
        // till then is sent against nothing there — refused. Nothing here is emptied before theirs lands.
        \array_map(fn () => $this->index->file($relative, RemoteStamp::absent(), fetched: true), \array_filter([null === $this->index->stamp($relative)]));
        $this->index->save();
        $this->marks->unsentWrites->save(\array_diff_key($this->written, $this->stubs));
        $this->cellChanged();
        $this->fetch($relative, static function (): void {}); // the reconciler reloads the tab as it lands
    }

    /** $path's project-relative name when what is here of it is a placeholder, its content still on the server; else null. */
    private function placeholder(string $path): ?string
    {
        $relative = $this->relative($path);

        // Empty, and never written here: one written since — even empty, its
        // upload on its way or refused — holds what was written. A placeholder
        // only renamed, refused or not, is still only a placeholder.
        $key = (string) $relative; // '', the root, outside the project: no placeholder

        return $this->index->isPlaceholder($key) && '' === Files::tryRead($path) && !\array_key_exists($key, $this->written) ? $relative : null;
    }

    /**
     * Files the server's grep named — not here, in a folder never listed —
     * land as placeholders, as a listing lands them: what opens one, or
     * replaces in it, fetches it first. See {@see HitLanding}. A local
     * project's hits are its own files: nothing lands.
     *
     * @param list<string> $relatives project-relative paths
     * @param int          $asked     {@see changes()} as the search began: a change of ours since makes a hit there stale
     */
    public function found(array $relatives, int $asked): void
    {
        $syncable = \array_values(\array_filter($this->location->isRemote() ? $relatives : [], RemotePaths::syncable(...)));
        // A hit under a name gone since the search began — the server removed it, or we did — is stale.
        $syncable = \array_values(\array_filter($syncable, fn (string $hit): bool => $hit === $this->marks->whereNow($hit, $asked)));
        if ($this->landing->land($syncable, $this->marks->touched(), $asked)) {
            $this->index->save();
        }
    }

    /** The number of the last change of ours: a search that begins here hands it to {@see found()}. */
    public function changes(): int
    {
        return $this->marks->count();
    }

    /**
     * Tell $done whether $path's content is here: at once when it is, or
     * cannot come now (no server, or out of reach); else once its fetch lands
     * (true) or is refused (false) — beside whoever else waits for it, whose
     * place it never takes. Out of reach mid-fetch, it is not told until the
     * server is back.
     *
     * @param \Closure(bool): void $done
     */
    public function watch(string $path, \Closure $done): void
    {
        $relative = $this->placeholder($path);
        // A placeholder is here only once a server answered: out of reach, not one is coming.
        match (true) {
            null === $relative => $done(true),
            null !== $this->link->down() => $done(false),
            default => $this->watchFetch($relative, $done),
        };
    }

    /**
     * Wait beside whoever waits for $relative: a fetch in flight is not
     * asked again — the latest ask is the one answered, and that must stay
     * theirs.
     *
     * @param \Closure(bool): void $done
     */
    private function watchFetch(string $relative, \Closure $done): void
    {
        $this->watchers->add($relative, $done);
        // In flight: it is whoever asked first's, and answers this watcher too.
        if (!\array_key_exists($relative, $this->fetching)) {
            $this->fetch($relative, static function (): void {});
        }
    }

    #[\Override]
    public function listed(string $dir): bool
    {
        $relative = $this->relative($dir);
        if (null !== $relative && !\array_key_exists($relative, $this->listed)) {
            $this->requestListing($relative);

            return false;
        }

        return true;
    }

    /** Ask the server for $relative's entries, or for later when there is no transport yet. */
    private function requestListing(string $relative): void
    {
        $transport = $this->transport();
        if (\in_array(true, [\array_key_exists($relative, $this->retry), $this->order->goneThere($relative)], strict: true)) {
            return; // refused: asked again when its retry is due — the tree rebuilds every few seconds; gone there: never
        }
        if (null === $transport || $this->queue->touchesAtOrAbove($relative)) {
            // Plugins activate after the tree is first built: asked again by
            // the first poll, once there may be one. A folder a change of ours
            // is going to is not there yet: asked by a poll once it is.
            $this->wanted[$relative] = true;

            return;
        }
        $this->listed[$relative] = false; // asked: landed once it answers
        $this->list($transport, $relative);
    }

    #[\Override]
    public function dumpFile(string $path, string $content): void
    {
        $relative = $this->relative($path);
        $fresh = RemotePaths::fresh($relative, $path, $this->seen(...)); // read before it is written
        $above = RemotePaths::above($this->realRoot, $relative, $this->marks->refusedMoves->isUnmade(...)); // before: the folders this makes
        $this->anew($relative, fn () => $this->fs->dumpFile($path, $content));
        // Made as a mkdir makes them, before the upload would on its way: onto nothing, so not someone's taken for ours —
        // one whose make was refused asked again so: made, it is ours.
        \array_map($this->mkdirs(...), $above);
        if (null !== $relative) {
            $this->written[$relative] = RemotePaths::isNew($this->written, $relative, made: [] !== $fresh); // new until it lands
            $this->upload($relative, $content);
        }
    }

    #[\Override]
    public function mkdir(string $path): void
    {
        $relative = $this->relative($path);
        $made = RemotePaths::toMake($this->realRoot, $relative); // before: what is not here yet is made by this
        $this->anew($relative, fn () => $this->fs->mkdir($path));
        \array_map($this->mkdirs(...), $made);
    }

    #[\Override]
    public function rename(string $from, string $to, bool $overwrite = false): void
    {
        $source = $this->relative($from);
        $target = $this->relative($to);
        RemotePaths::refuseALinkIn($from, null === $source && null !== $target);
        // Read before it is moved over: moved in from outside, what it brings that is not here is new — and
        // over a new file not yet sent, what lands there is new still.
        // Only then: within the project it is the server's own move, and its tree is not walked for nothing.
        $fresh = [
            ...RemotePaths::fresh(null === $source ? $target : null, $from, $this->seen(...)),
            ...\array_filter([(string) $target], fn (string $at): bool => RemotePaths::isNew(
                $this->written,
                $at,
            )),
        ];
        // Out of the project, what is only the server's would be lost as its copy there is removed; into a
        // folder of the user's linked here, it would never be fetched. Only then is it walked. A move replaces
        // the name it lands at, link or not: the folder it lands in is what is asked.
        $walked = !\in_array(false, [\is_string($source), $this->nowhere($target, \dirname($this->absolute((string) $target)))], strict: true);
        \array_map(fn () => RemotePaths::refuseUnfetched($from, $this->unfetched(...)), \array_filter([$walked]));
        // A folder onto the server's folder, which this server cannot replace by a move: refused before
        // anything moves — moved here first, its refusal there left the two apart.
        $unreplaced = !\in_array(false, [\is_string($source), \is_dir($from), $this->index->isFolder((string) $target), !RemotePaths::replacesFolders($this->transport())], strict: true);
        \array_map(
            static fn (): never => throw new IOException(\sprintf('"%s" is a folder on the server, and the server cannot replace a folder by moving one onto it.', $to), path: $to),
            \array_filter([$unreplaced]),
        );
        $this->anew($target, fn () => Moves::whole($this->fs, $from, $to, $overwrite));
        if ($source === $target) {
            return; // renamed to itself, or outside the project both: nothing moved here
        }
        $over = $this->index->get((string) $target); // what the server holds there — outside: nothing
        if (null !== $target) {
            // Moved over — from here or from outside: a save there still queued is of what is no longer
            // there, one from now on goes after the move, and what was refused or forced there went with it.
            $this->drop($target);
            $this->seal($target);
            $this->marks->moving($target, to: null);
            $this->forgetPaths($target);
            $this->forgetListings($target);
            $this->forgetSaid($target); // moved over: new again once back
            $this->index->forget($target);
        }
        if (null !== $source && null !== $target) {
            $this->seal($source); // a save queued goes as it was, before the move; one from now on after it
            $this->marks->moving($source, $target);
            $this->index->move($source, $target);
            $this->index->save();
            $this->listed = RemotePaths::movedKeys($this->listed, $source, $target);
            $this->wanted = RemotePaths::movedKeys($this->wanted, $source, $target);
            // Asked where it is now within half a minute: its refusals start again there.
            $this->retry = RemotePaths::movedRetries($this->retry, $source, $target, $this->polls + self::RETRY_POLLS);
            $this->unsent = RemotePaths::movedKeys($this->unsent, $source, $target);
            $this->force = RemotePaths::movedKeys($this->force, $source, $target);
            $this->written = RemotePaths::movedKeys($this->written, $source, $target);
            $this->saves = RemotePaths::movedKeys($this->saves, $source, $target);
            $this->stubs = RemotePaths::movedKeys($this->stubs, $source, $target);
            $this->order->moved($source, $target); // what the walk could not write in it: said where it is now
            $this->forgetSaid($source); // a listing's to say, where it is now
            // Not $newer: a fetch of it this move overtakes is asked for again under the new name, and a
            // name moved onto later forgets what was asked there, as any target does.
            $this->moveThere($source, $target, $over);

            return;
        }
        // Across the edge of what is synced: to the server it is a file that
        // appeared, or one that went.
        if (null !== $target) {
            // What it replaced goes first: what the new one lacks is not put back by the next listing.
            null === $over ? null : $this->removeRemote($target, $over['dir']);
            $this->uploadTree($target, from: null, fresh: $fresh);
        }
        if (null !== $source) {
            $this->removeRemote($source, \is_dir($to));
        }
    }

    /**
     * The move of $source to $target, made here, sent: $over what the server was known to hold at $target. One the
     * session before kept is tagged new where what moved was to be sent as new and the index knew nothing of it — a
     * file of the server's never fetched is still in it; a stale one, the index lost, was not written new; asked again
     * as the next session opens, nothing is written yet: not asked again while what moved is to be sent as new.
     *
     * @param array{dir: bool, size: int, mtime: int, fetched: bool}|null $over
     */
    private function moveThere(string $source, string $target, ?array $over): void
    {
        $queuedAt = $this->marks->count();
        // Not settled() — a rename moves the server's file, it does not send what the server refused of it: that
        // stays unsent. Only where it makes a move refused before is nothing left unsent — but a save not landed since.
        $replaced = RemotePaths::stampOf($over);
        $move = $this->marks->refusedMoves->move($source, $target, null !== $over, RemotePaths::stampOf($this->index->get($target)), $replaced, function () use ($target, $queuedAt): void {
            $this->unsent = \array_diff_key($this->unsent, \array_diff_key(\array_flip($this->where($target, $queuedAt)), $this->force, $this->written));
        });
        $refused = function (string $why, ?string $now) use ($source, $target): void {
            $this->marks->refusedMoves->refused($source, $target);
            // "Save again to overwrite" was said of what is at the old name, not of what is at this one.
            $this->force = RemotePaths::withoutEach($this->force, \array_values(\array_filter([$now], \is_string(...))));
            $this->keep($target, $now, $why);
        };
        $this->change($target, $move, $refused, $source, [[
            'kind' => 'move',
            'path' => $source,
            'to' => $target,
            'dir' => false,
            'over' => $over,
            'new' => !\in_array(false, [RemotePaths::isNew($this->written, $target), null === $this->index->get($target)], strict: true),
        ]]);
    }

    #[\Override]
    public function remove(string $path): void
    {
        $isDir = \is_dir($path);
        $this->fs->remove($path);
        $relative = $this->relative($path);
        if (null !== $relative) {
            $this->removeRemote($relative, $isDir);
        }
    }

    #[\Override]
    public function copy(string $source, string $target): void
    {
        RemotePaths::refuseIntoItself($source, $target);
        RemotePaths::refuseUncopyable($source, $this->whyNotCopied($source, $target));
        $relative = $this->relative($target);
        $fresh = RemotePaths::fresh($relative, $source, $this->seen(...)); // read before it is made: a merge brings some
        $above = RemotePaths::above($this->realRoot, $relative, $this->marks->refusedMoves->isUnmade(...)); // as dumpFile()'s
        $this->anew($relative, fn () => $this->copyHere($source, $target));
        \array_map($this->mkdirs(...), $above);
        if (null !== $relative) {
            $this->uploadTree($relative, $source, $fresh);
        }
    }

    /**
     * Where the project is, in the status bar — and what a save there does
     * not show by itself: that it has not reached the server yet. A saved
     * buffer looks saved; this is the only place an upload still on its way
     * is visible. The last refusal stays until the server next answers yes.
     */
    #[\Override]
    public function statusCells(): array
    {
        $spec = $this->location->remote;
        if (null === $spec) {
            return [];
        }
        $pending = $this->queue->pending();
        $count = $pending + \count($this->unsent);
        $down = $this->link->down();
        $text = Glyphs::REMOTE.' '.$spec->host.(null === $down ? '' : ' '.Glyphs::OUT_OF_TOUCH).(0 === $count ? '' : ' '.Glyphs::UPLOADING.$count);
        $lines = [
            0 === $pending
                ? $this->translator->trans('This project is on %host%: a file is fetched when you open it, and sent back when you save it', ['%host%' => $spec->host])
                : $this->translator->trans('%count% change on its way to %host%|%count% changes on their way to %host%', ['%count%' => $pending, '%host%' => $spec->host]),
        ];
        if (null !== $down) {
            $lines[] = $this->link->loginRefused()
                ? $this->translator->trans('%host% refused the login: %why% — right-click to try again', ['%host%' => $spec->host, '%why%' => $down])
                : $this->translator->trans('Cannot reach %host%: %why% — trying again', ['%host%' => $spec->host, '%why%' => $down]);
        }
        if ([] !== $this->unsent) {
            $lines[] = $this->translator->trans('%count% change the server refused is only here — save it again to retry|%count% changes the server refused are only here — save them again to retry', [
                '%count%' => \count($this->unsent),
            ]);
        }
        if (null !== $this->trouble && null === $down) {
            $lines[] = $this->trouble;
        }

        return [new StatusCell(
            $text,
            match (true) {
                null !== $down, null !== $this->trouble, [] !== $this->unsent => StatusTone::Accent,
                0 !== $pending => StatusTone::Active,
                default => StatusTone::Subtle,
            },
            fn (): array => [new MenuItem($this->translator->trans('Reconnect Now'), '', $this->reconnect(...), isEnabled: fn (): bool => null !== $this->link->down())],
            \implode("\n", $lines),
        )];
    }

    /**
     * List the root now, rather than when the backoff says: the user asked,
     * or the transport says what stopped it changed — a password was given.
     */
    public function reconnect(): void
    {
        $transport = $this->transport();
        if (null !== $transport) {
            $this->link->reconnect($transport);
        }
    }

    /** Whether the project lives on a server — the container builds this for a local project too. */
    public function isRemote(): bool
    {
        return null !== $this->location->remote;
    }

    /**
     * $argv run on the server, in the project's directory there — or null
     * when the project is not remote, no plugin serves it yet, or its
     * transport cannot run commands: the caller then runs it here, on the
     * cache.
     *
     * @param list<string> $argv
     *
     * @return list<string>|null
     */
    public function remoteCommand(array $argv): ?array
    {
        return $this->transport()?->remoteCommand($argv);
    }

    /**
     * Changes not on the server: on their way — held for a plugin too: not
     * all of one is kept past the session (a copy of a file never fetched) —
     * or refused and kept here.
     */
    #[\Override]
    public function pending(): int
    {
        return $this->queue->pending() + \count($this->unsent);
    }

    /**
     * Re-list a few directories, so a change made on the server shows up:
     * the ones holding an open file, the others in turn in what slots they
     * leave — when they would take them all, every other poll still leaves
     * one ({@see ListingOrder::poll()}). Run on
     * {@see \Porta\Ide}'s timer every {@see POLL_SECONDS}, and once as the
     * loop starts. A local project has no transport, and a slow server gets
     * no second round while the first is still out.
     *
     * Directories the tree asked for before any plugin could reach the server
     * come first, all of them, and alone: they are what the tree is waiting on.
     * A refused one's retry, due, is listed too, but leaves the round to go on
     * (not the walk: that is asked by a poll that listed nothing).
     */
    public function poll(): void
    {
        $transport = $this->transport();
        // While the link is down only its probe asks: a poll would be one
        // more failure — one more login, to a server that may count them.
        if ([] !== $this->listing || null === $transport || null !== $this->link->down()) {
            return;
        }
        ++$this->polls;
        // One gone from here, by whatever means, is not held back: back, it is asked.
        $this->retry = \array_intersect_key($this->retry, \array_flip($this->here(RemotePaths::paths($this->retry))));
        // Nor its refusals, nor those under it, whenever it went — its retry on its way, the link lost: back, it is a first.
        $refused = $this->order->refusedFolders();
        \array_map($this->order->notRefused(...), \array_values(\array_diff($refused, $this->here($refused))));
        $retried = [];
        foreach ($this->retry as $dir => $due) {
            if ($due > $this->polls) {
                continue;
            }
            unset($this->retry[$dir]);
            $this->wanted[$dir] = true;
            $retried[] = (string) $dir;
        }
        // Not one a change of ours is on its way to, or to a folder it is in: a folder made or moved here is not
        // there yet, and what the server says of one removed is out of date before it lands. Asked by a later poll.
        // A make the server refused is kept here, not there: not listed either — but one refused because
        // the name was taken, nothing of ours in it: what is there is shown.
        $unsent = \array_values(\array_filter(RemotePaths::paths($this->unsent), fn (string $path): bool => !$this->marks->refusedMoves->isUnmade($path))); // once a poll, not once a folder
        $onItsWay = fn (string $dir): bool => \in_array(
            true,
            [
                $this->queue->touchesAtOrAbove($dir),
                \array_any($unsent, static fn (string $path): bool => null !== RemoteIndex::moved($dir, $path, $path)),
            ],
            strict: true,
        );
        $later = \array_filter(RemotePaths::paths($this->wanted), $onItsWay);
        // One gone from here since it was asked for — moved or removed — is not the tree's to wait on.
        // Nor one gone there and kept here — its retry due, or asked before its folder's listing said so: refused,
        // it would be said every half minute.
        $wanted = \array_values(\array_filter($this->here(\array_values(\array_diff(RemotePaths::paths($this->wanted), $later))), $this->askable(...)));
        $this->wanted = \array_fill_keys($later, value: true);
        foreach ($wanted as $dir) {
            $this->listed[$dir] ??= false; // asked: landed once it answers — asked again, seen still unless that listing finds some of it not here
            $this->list($transport, $dir);
        }
        // What the tree waits on comes alone; a retry due is one more, not a reason to leave the rest —
        // nor to walk with it out: a walk the transport declines asks the round again, once nothing is.
        if ([] !== \array_diff($wanted, $retried) || ([] === $wanted && $this->walk($transport))) {
            return;
        }
        $dirs = [];
        foreach ($this->buffers->all() as $buffer) {
            $relative = $this->relative($buffer->path);
            if (null !== $relative) {
                $dirs[] = RemotePaths::parent($relative);
            }
        }
        // Nor here: once its change is answered, it is in the rotation again.
        // Nor one the server refused: asked again RETRY_POLLS later, open or not.
        // Nor what this poll asked, nor one gone there and kept here.
        $due = fn (string $dir): bool => !\in_array(
            true,
            [$onItsWay($dir), \array_key_exists($dir, $this->retry), $this->order->goneThere($dir), \in_array($dir, $wanted, strict: true)],
            strict: true,
        );
        // Nor an open file's folder gone from here: back once its parent's listing says so.
        $dirs = \array_values(\array_unique($dirs));
        $here = $this->here($dirs);
        $open = \array_values(\array_filter($here, $due));
        // Nor in the rotation: an open file's folder gone from here is not polled by any turn.
        $rest = \array_values(\array_diff(\array_filter(RemotePaths::paths($this->listed), $due), \array_diff($dirs, $here)));
        foreach ($this->order->poll($open, $rest, self::POLL_BATCH) as $dir) {
            $this->list($transport, $dir);
        }
    }

    /**
     * The vendor dir the server's composer.json moved, relative to the project
     * — what Find in Files leaves out of a grep run there. Null before the
     * session's walk read it, and where nothing was moved.
     */
    public function vendorPath(): ?string
    {
        return $this->vendorPath;
    }

    /**
     * Ask, once a session, for the whole tree — the poll's first round after
     * what the tree was waiting on. Whether it was asked: a transport that
     * cannot walk leaves the poll to its listings.
     *
     * First, whatever the transport: which dir composer.json moved, the
     * SERVER's file to say — this copy holds only what was opened, and may
     * hold an older one. The walk prunes it, and a grep there drops its hits.
     */
    private function walk(RemoteTransport $transport): bool
    {
        if (!$this->order->due($this->queue->pending())) {
            return false;
        }
        $this->order->walking();
        $walks = $transport->walks();
        $asked = $this->marks->count();
        // A transport that declines the walk after all is listed this round still.
        $then = function () use ($transport, $asked, $walks): void {
            if ($walks && !$this->walkSkipping($transport, $asked)) {
                $this->poll();
            }
        };
        $transport->fetch('composer.json', function (RemoteFile|string $composer) use ($transport, $then, $walks): void {
            if (\is_string($composer) && !$walks) {
                // No walk to hold back, so no reason to ask the link why: no
                // composer.json, or none reached, just leaves nothing skipped.
                return;
            }
            if (\is_string($composer)) {
                // No composer.json is an answer; a link that is down is not —
                // nothing more is asked of it, one more login to a server that
                // may count them, until it is back.
                $this->link->failed(
                    $transport,
                    $composer,
                    function (): void {
                        $this->order->walkAgain();
                    },
                    function () use ($then): void {
                        $this->vendorPath = null;
                        $then();
                    },
                );

                return;
            }
            $this->vendorPath = ComposerLayout::from($this->rootDir, JsonFile::decode($composer->bytes))->vendorPath($this->rootDir);
            $then();
        });

        return $walks;
    }

    /** The walk itself, once the server's composer.json said what to prune by path; whether the transport took it. */
    private function walkSkipping(RemoteTransport $transport, int $asked): bool
    {
        $ask = $this->order->walk($this->queue->touchedPaths(), RemotePaths::paths($this->written)); // a save: queued or on its way

        return $transport->walkSkipping('', self::WALK_SKIP, null === $this->vendorPath ? [] : [$this->vendorPath], function (array|string $answer) use ($transport, $asked, $ask): void {
            if (\is_string($answer)) {
                // Asked again: by the next poll once the link is back.
                $this->link->failed(
                    $transport,
                    $answer,
                    function (): void {
                        $this->order->walkAgain();
                    },
                    fn () => $this->cannotRead('', $answer),
                );

                return;
            }
            /** @var list<RemoteEntry> $answer */
            $this->order->walkAnswered();
            $this->landWalked($answer, $asked, $ask);
        });
    }

    /**
     * Land a walk's entries a chunk per loop turn — a project's tree can be
     * tens of thousands of placeholders — then let go-to-file see them. Only
     * adds: what went is a listing's to remove, and a path with a change of
     * ours on its way is left alone, as is one in a folder a listing asked
     * after the walk ($ask) has landed: a file the server made a folder
     * since is not made a file again.
     *
     * @param list<RemoteEntry> $entries
     */
    private function landWalked(array $entries, int $asked, int $ask): void
    {
        foreach (\array_splice($entries, offset: 0, length: self::WALK_CHUNK) as $entry) {
            // Not in a folder a newer listing has seen, nor in one not here as it lands — gone or made a file
            // since, or left by the walk itself: what is under it is as old. Nor at or under what a change of
            // ours was on its way to as the walk was asked ({@see ListingOrder::heldBack()}).
            $skipped = [
                $this->order->newerThan(RemotePaths::parent($entry->name), $ask),
                !\is_dir($this->absolute(RemotePaths::parent($entry->name))),
                !RemotePaths::syncable($entry->name),
                $this->ours($entry->name),
                $this->order->heldBack($entry->name, $ask),
                $this->marks->changedSince($entry->name, $asked),
            ];
            if (\in_array(true, $skipped, strict: true)) {
                continue;
            }
            \array_map(
                function () use ($entry): void {
                    $this->order->failed($entry);
                    $this->notAllHere(RemotePaths::parent($entry->name));
                },
                \array_filter([$this->land($entry->name, $entry)], \is_string(...)),
            );
        }
        $this->index->save();
        if ([] === $entries) {
            // Once, the walk landed — not a card each chunk — what still fails, not in a folder gone since.
            $this->notWritten(\array_values(\array_filter(
                $this->order->takeFailing(),
                fn (string $relative): bool => \is_dir($this->absolute(RemotePaths::parent($relative))),
            )));
            $this->order->walkLanded($ask);
            $this->files->refresh();

            return;
        }
        EventLoop::defer(fn () => $this->landWalked($entries, $asked, $ask));
    }

    /**
     * List $relative on the server. Never twice at once: listed() marks a
     * directory before it asks, and a poll waits for its last round.
     */
    private function list(RemoteTransport $transport, string $relative): void
    {
        $this->listing[$relative] = true;
        $asked = $this->marks->count();
        $ask = $this->order->listing();
        $transport->list($relative, function (array|string $answer) use ($relative, $transport, $asked, $ask): void {
            unset($this->listing[$relative]);
            if ($this->marks->changedSince($relative, $asked)) {
                // Out of date before it landed: the next poll asks again — where it is now, if anywhere.
                $this->wanted += \array_fill_keys($this->where($relative, $asked), value: true);

                return;
            }
            if (\is_string($answer)) {
                // Not seen any more either: refused, it is not the folder seen — gone or changed there, asked
                // again later, not by every poll; lost with the link, it is listed again once the link is back.
                unset($this->listed[$relative]);
                // Not asked again while the link says which — one gone from here meanwhile is not held back: back, it is asked.
                $this->retry += \array_fill_keys($this->here([$relative]), $this->polls + self::RETRY_POLLS);
                $this->link->failed(
                    $transport,
                    $answer,
                    // Either answers later: about the folder where it is then — moved, its new name; gone, none.
                    function () use ($relative, $asked): void {
                        $now = $this->where($relative, $asked);
                        $this->retry = \array_diff_key($this->retry, \array_flip($now)); // not refused: lost — wanted once the link is back
                        $this->wanted += \array_fill_keys($now, value: true); // the first poll once the link is back
                    },
                    function () use ($relative, $answer, $asked): void {
                        // Refused: asked again half a minute from now, shown or not — twice as long each time it is
                        // refused again so, and said the first time only.
                        $where = $this->where($relative, $asked);
                        $now = $this->here($where); // one gone from here meanwhile: nothing to say of it, nor held back once back
                        $this->retry = \array_diff_key($this->retry, \array_flip($where));
                        // One whose make was refused: a folder one may not read, a file — or nothing, which no answer tells
                        // apart from those. Not taken for nothing, then: theirs till made. Kept here, unsent, as any refused
                        // make — not said twice.
                        \array_map(fn (string $at) => $this->refusedAgain($at, $answer), \array_filter($now, fn (string $at): bool => !$this->marks->refusedMoves->isUnmade($at)));
                    },
                );

                return;
            }
            /** @var list<RemoteEntry> $answer */
            $this->troubled(null);
            unset($this->retry[$relative]);
            $this->order->readable($relative);
            $this->listed[$relative] = true; // landed — unless reconcile() finds some of it not here
            $this->order->landed($relative, $ask);
            $this->reconcile($relative, $answer);
        });
    }

    /**
     * Bring directory $dir of the cache in line with the server's listing:
     * new names land as placeholders, a fetched file the server changed is
     * fetched again — the reconciler then reloads its buffer, or warns when
     * it has edits — and a name the server no longer has goes. Anything with
     * a change of ours still on its way is left alone: the server's word on
     * it is about to be out of date. A folder with a change of ours in it
     * stays whole ({@see holdsOurs()}); otherwise it goes, or turns into a
     * file, as far as it is the server's ({@see takeAwayKnown()}).
     *
     * @param list<RemoteEntry> $entries
     */
    private function reconcile(string $dir, array $entries): void
    {
        $local = $this->absolute($dir);
        $seen = [];
        $failed = [];
        $this->index->listedIn($dir, \array_map(static fn (RemoteEntry $entry): string => $entry->name, $entries));
        foreach ($entries as $entry) {
            $relative = RemotePaths::join($dir, $entry->name);
            if (!RemotePaths::isName($entry->name) || !RemotePaths::syncable($relative)) {
                continue;
            }
            $seen[$entry->name] = true;
            if (!$this->ours($relative)) {
                $failed[] = $this->land($relative, $entry);
                $this->index->listed($relative, $entry->stamp); // what it is listed at, after the land: a folder's is never asked
            }
        }
        \array_map(fn () => $this->notAllHere($dir), \array_filter($failed, \is_string(...)));
        $gone = [];
        $unnamed = [];
        // What stands here, and what the index knows here that went unseen: forgotten, or the user's own made
        // later at that name would be taken for the server's.
        foreach (\array_unique([...RemotePaths::names($local), ...$this->index->namesIn($dir)]) as $name) {
            $relative = RemotePaths::join($dir, $name);
            // Not one with a change of ours on its way: gone here, an upload still makes it there.
            $theirs = [!\array_key_exists($name, $seen), RemotePaths::syncable($relative), null !== $this->index->get($relative), !$this->ours($relative), !$this->holdsOurs($relative)];
            if (!\in_array(false, $theirs, strict: true)) {
                $gone[] = $relative;
            }
            $unnamed[] = [true, true, true, true] === \array_slice($theirs, offset: 0, length: 4) ? $relative : null; // one ours refused in it or not
        }
        // A folder there where a make of it was refused: what the make asked for is there.
        $this->unsent = \array_diff_key($this->unsent, \array_flip(\array_filter([$dir], $this->marks->refusedMoves->isUnmade(...))));
        $this->marks->refusedMoves->listed($dir, \array_map(\strval(...), \array_keys($seen)), \array_values(\array_filter($failed, \is_string(...))));
        // Gone there and here: an answer about one, asked before and still on its way, lands nothing.
        $failed = [...$failed, ...$this->takeAwayKnown($gone, fn (array $went) => $this->markGone($gone, $went))];
        // A folder gone there and kept here holds only the user's: asked for, it would be refused each time and said.
        $this->order->keptHere($dir, $this->here(\array_values(\array_filter($unnamed))));
        $this->index->save();
        $this->marks->refusedMoves->save();
        $this->notWritten($failed, $dir);
    }

    /**
     * $entry landed here at $relative; its name if it could not be — a full
     * disk, a name this one refuses. Run in a server's answer, a throw would
     * land in the loop; one entry that cannot be written does not stop the
     * rest, and the next listing of its folder tries it again.
     */
    private function land(string $relative, RemoteEntry $entry): ?string
    {
        return RemotePaths::notWrittenAt($relative, fn () => $entry->isDir ? $this->landDirectory($relative) : $this->landFile($relative, $entry->stamp));
    }

    /**
     * What a listing or a walk could not write here, said — the first few
     * named, what was not said before first: a full disk fails them all.
     * Not by every poll that fails it again: only once a listing of its
     * folder ($dir, which it then knows whole) did not fail it in between, or
     * the folder went. Its card is its own, the notification log
     * keeps it past the card. Not queued again: a listing's
     * are tried by that folder's next listing (open buffers', then the
     * rotation's); a walk's land when their folder is listed — a walk is
     * not taken again, and re-listing every folder it failed in would send
     * a server thousands of listings a poll while the disk stays full. What
     * the walk said in a folder never listed stays said until written,
     * listed, or gone here. A fetch that cannot write is not this: its card
     * answers its "Fetching…" one, in that slot ({@see wroteHere()}).
     *
     * @param list<?string> $failed
     */
    private function notWritten(array $failed, ?string $dir = null): void
    {
        $named = \array_values(\array_filter($failed, \is_string(...)));
        $new = $this->unwrittenNames->say($named, $dir);
        if ([] !== $new) {
            // By name, news first: a server lists in an order of its own, and an ext4 one in hash order.
            $this->notifier->error($this->translator->trans('Could not write %file%', ['%file%' => RemotePaths::firstFew([
                ...RemotePaths::sorted($new),
                ...RemotePaths::sorted(\array_values(\array_diff($named, $new))),
            ])]), slot: self::UNWRITTEN_SLOT);
        }
    }

    /** What was said not written at or under $relative: forgotten, said again once it is back and fails. */
    private function forgetSaid(string $relative): void
    {
        $this->unwrittenNames->forget($relative);
        $this->order->forget($relative);
    }

    /** $relative alone, no longer said not written — nor the walk's to say it could not write. */
    private function unsay(string $relative): void
    {
        $this->unwrittenNames->unsay($relative);
        $this->order->wrote($relative);
    }

    private function landDirectory(string $relative): void
    {
        $path = $this->absolute($relative);
        // Anything here but a folder — a file, a socket, a link: a name, never followed — a folder here is
        // the server's to land in. Nothing marked: the walk's entries under the folder, asked before, are the server's.
        $this->makeRoom($relative, RemotePaths::notAFolder(...), static fn (): null => null);
        $this->fs->mkdir($path);
        // New here, or not ours by any name, it is theirs; another known may be what a refused move brought here.
        \array_map($this->marks->refusedMoves->named(...), \array_filter([$relative], fn (string $folder): bool => \in_array(
            true,
            [!$this->index->isFolder($folder), $this->marks->refusedMoves->isNowhere($folder)],
            strict: true,
        )));
        $this->index->directory($relative);
        $this->unsay($relative); // the server's, here: said again should it fail once more
        $this->order->caughtUp($relative); // a folder now: no copy of a file to come
    }

    /**
     * Room made at $relative for what the server has, where $other says it
     * is taken — the other kind here, a file where the server has a folder
     * or the reverse; for a file, also a name the index knows as a folder,
     * whatever stands there now. A folder holding a change of ours ({@see
     * holdsOurs()}) is refused untouched; otherwise what is the server's in
     * it goes ({@see takeAwayKnown()}), the server's kind is refused if what
     * the index never knew is left. $gone is told what went, even halfway:
     * nothing, when a refusal is said again.
     *
     * @param \Closure(string): bool              $other
     * @param \Closure(list<string>): mixed $gone
     */
    private function makeRoom(string $relative, \Closure $other, \Closure $gone): void
    {
        // A folder above it linked: the user's — refused before anything is taken away, or made, through it.
        RemotePaths::refuseThroughALink($this->realRoot, \dirname($this->absolute($relative)));
        foreach (\array_filter([$this->absolute($relative)], $other) as $path) {
            if ($this->holdsOurs($relative)) {
                throw new IOException('holds a change not on the server', path: $path);
            }
            $this->takeAwayKnown([$relative], $gone); // refused below too: what went of it went
            RemotePaths::refuseLeft($path); // what could not be taken away, too
        }
    }

    /**
     * Each of $relatives taken away as far as it is the server's: each name
     * the index knows, whatever kind stands there now — and the name itself,
     * a stale one where the server has the other kind or nothing — removed,
     * then forgotten, so a removal that fails halfway leaves the index true,
     * and a known name gone from here unseen is forgotten too. What the index
     * never knew — an agent's, a shell's, a Finder's — stays, with the
     * folders that hold it, known still: the next listing takes them away
     * once it is gone. A folder left empty goes, whoever made it: nothing
     * in it is lost. The index is read, and forgotten in, once for all —
     * $relatives are one folder's names, or one name: none under another.
     *
     * @param list<string>                  $relatives
     * @param \Closure(list<string>): mixed $went      told the names forgotten, even halfway
     *
     * @return list<?string> each one that could not be taken away, null for each that could
     */
    private function takeAwayKnown(array $relatives, \Closure $went): array
    {
        // A name the index never knew, in a folder whose listing landed, is the user's: not taken away — a folder
        // of theirs left empty goes, nothing in it lost — and the server's kind refused.
        $known = $this->index->under($relatives) + $this->index->staleUnder($relatives); // a lost index's leftovers: the server's
        $wanted = \array_replace(RemotePaths::wanted($this->realRoot, $relatives, $known), \array_fill_keys($this->index->theUsers($relatives), value: false));
        $failed = [];
        try {
            $failed = \array_map(fn (string $relative): ?string => RemotePaths::notWrittenAt($relative, fn () => RemotePaths::takeAwayKnown(
                $this->realRoot,
                $relative,
                $wanted,
                fn (string $path) => $this->fs->remove($this->absolute($path)),
            )), $relatives);
        } finally {
            $gone = RemotePaths::goneHere($this->realRoot, $known); // what went, even halfway, and what had gone unseen
            $this->index->forgetEach($gone);
            \array_map($this->forgetListings(...), $relatives); // not the server's to list any more
            \array_map($this->order->forget(...), $relatives); // nor a newer copy of what went to come, nor its refusals
            $this->unwrittenNames->forgetUnder($relatives); // what was said under them is not the server's any more
            $went($gone);
        }

        return $failed;
    }

    /**
     * Each of $relatives marked gone where something of it went, or an
     * answer under it is on its way: an answer asked before lands nothing.
     * Not by a refusal said again — nothing went, nothing asked since.
     *
     * @param list<string> $relatives
     * @param list<string> $went
     */
    private function markGone(array $relatives, array $went): void
    {
        $gone = RemotePaths::askedOf($relatives, $went, RemotePaths::paths($this->listing), RemotePaths::paths($this->fetching));
        \array_map(fn (string $relative) => $this->marks->moving($relative, to: null), $gone);
    }

    private function landFile(string $relative, RemoteStamp $stamp): void
    {
        $path = $this->absolute($relative);
        // A folder here, a link, or a folder the index knows: a name known is the server's, whatever stands there now.
        // A folder made a file, gone: a listing of it, or a fetch under it, still on its way lands nothing.
        $this->makeRoom(
            $relative,
            fn (string $path): bool => \in_array(true, [\is_dir($path), \is_link($path), $this->index->isFolder($relative)], strict: true), // a link: known, the server's; else the user's, refused
            function (array $went) use ($relative): void {
                $this->markGone([$relative], $went);
                $this->marks->refusedMoves->noFolder($relative);
            },
        );
        // The server's, now: a listing leaves alone what has a change of ours on its way.
        unset($this->written[$relative]);
        $this->marks->refusedMoves->landed($relative);
        $known = \is_file($path) ? $this->index->stamp($relative) : null;
        if (!\is_file($path)) {
            // touch(), not dumpFile(): a walk lands thousands of these, and
            // an empty file needs no write-then-rename to be whole. Its
            // directory is here: a listing is of one that is, and a walk
            // names a directory before what it holds.
            $this->fs->touch($path);
        }
        $this->unsay($relative); // the server's, here: said again should it fail once more
        if (null !== $known && !$stamp->equals($known)) {
            // Theirs is newer: fetched, and its stamp recorded as it lands.
            // Until then what is here is still of the stamp known, and a save
            // is checked against it. A fetch on its way is not replaced — its
            // asker would never be told: the next listing asks again if what
            // it lands was older than this.
            // A fetch refused, or overtaken, is not asked for again by every listing of the same stamp.
            $again = true === ($this->newer[$relative] ?? null)?->equals($stamp);
            // Behind till a fetch asked for this one is written — one on its way is older. Not again by a listing of a
            // stamp asked for already: refused, it still is; written, under another stamp (an FTP MLSD and its HEAD), it
            // came — unless one found since is still to come: this one, back again, is the latest.
            \array_map(fn (string $at) => $this->order->behind($at, $stamp), \in_array(true, [!$again, $this->order->isBehind($relative)], strict: true) ? [$relative] : []);
            if (!\in_array(true, [\array_key_exists($relative, $this->fetching), $again], strict: true)) {
                $this->newer[$relative] = $stamp; // what this listing asked for: not asked for again by the next
                $this->fetch($relative, static function (): void {});
            }

            return;
        }
        // An empty file is all there is to fetch of one.
        $this->index->file($relative, $stamp, null !== $known || (0 === $stamp->size && 0 === \filesize($path)));
        if (null === $known && \array_key_exists($relative, $this->fetching)) {
            // A placeholder whose fetch was asked before this listing: what it writes may be older than this.
            $this->order->behind($relative, $stamp);

            return;
        }
        $this->order->caughtUp($relative); // what is here is of the stamp listed: ours landed over it, or a name new again
    }

    /**
     * @param \Closure(): void       $then
     * @param (\Closure(): void)|null $failed
     */
    private function fetch(string $relative, \Closure $then, ?\Closure $failed = null): void
    {
        $transport = $this->transport();
        $alreadyFetching = \array_key_exists($relative, $this->fetching);
        if (null === $transport) {
            $this->complain();
            $this->watchers->end($relative, here: false, then: $then, failed: $failed);

            return;
        }
        $this->fetching[$relative] = ['then' => $then, 'failed' => $failed]; // the latest ask is the one answered
        if ($alreadyFetching) {
            return;
        }
        $this->notifier->flash($this->translator->trans('Fetching %file%…', ['%file%' => $relative]), seconds: 2.0, slot: self::SLOT);
        $asked = $this->marks->count();
        $this->marks->refusedMoves->fetch($transport, $relative, function (RemoteFile|string $answer) use ($relative, $transport, $asked): void {
            ['then' => $then, 'failed' => $failed] = $this->fetching[$relative];
            unset($this->fetching[$relative]);
            if (\is_string($answer)) {
                // Once the link is back the file is asked for again, and
                // whoever was waiting for it — a tab, a stand-in — still is.
                // Refused, it never comes: whoever waited is told.
                $this->link->failed($transport, $answer, fn () => $this->fetchNow($relative, $asked, $then, $failed), function () use ($relative, $answer, $then, $failed): void {
                    $this->cannotRead($relative, $answer);
                    $this->watchers->end($relative, here: false, then: $then, failed: $failed);
                });

                return;
            }
            // Only unsent, what was written here stays; a placeholder whose move was refused, nothing written, lands.
            $kept = !\in_array(false, [$this->ours($relative), null === $this->placeholder($this->absolute($relative))], strict: true);
            if (\in_array(true, [$kept, $this->queue->touches($relative), $this->marks->overtaken($relative, $asked), $this->index->isFolder($relative)], strict: true)) {
                // A change of ours is on its way, or made since it was asked — the file, or a folder above
                // it, written, moved or removed — or a listing since landed a folder by that very name (the
                // index's, not the disk's: it may not tell cases apart, nor a link from a folder): the server's
                // copy is not the latest — ours, here, is (a
                // placeholder, or nothing at all, is not): the tab opens it, or gives up.
                $this->settle($relative, $then, $failed);

                return;
            }
            // Not written — nor its index, on a full disk — what was here stays as it was, under the stamp
            // it had: a placeholder is fetched when next opened, a copy fetched before is saved against it.
            $this->troubled(null); // the server answered: what fails now is this disk
            $listedFor = $this->newer;
            unset($this->newer[$relative]); // not written: asked for again by the next listing
            $here = $this->wroteHere(
                $relative,
                function () use ($relative, $answer, $listedFor): void {
                    $this->dumpHere($relative, $answer->bytes);
                    $this->index->file($relative, $answer->stamp, fetched: true);
                    $this->index->save(); // on a full disk it fails quietly: kept here, it is saved with the next
                    // Written: the stamp listed for it stays asked for — its own, nothing else's.
                    // What came of what a listing found is what is asked for now: found again, it is not fetched again.
                    $came = $this->order->written($relative, $listedFor[$relative] ?? null, $answer->stamp);
                    $this->newer = \array_filter([$relative => $came]) + \array_intersect_key($listedFor, [$relative => true]) + $this->newer;
                },
            );
            // Not written: what was here stays, under the stamp it had — asked for again, or a copy here
            // behind it would never be. Written, a listing whose stamp a fetch never matches (an FTP MLSD and
            // its HEAD) has asked for it once.
            $this->watchers->end($relative, here: $here, then: $then, failed: $failed); // told, not left waiting
        });
    }

    /**
     * Why a path in $source is not copied to its place under $target, or
     * null: in the project, where it lands through a link of the user's — a
     * copy writes at the name itself, so a link there is passed, at any
     * depth of a folder copied onto: what it points at would be written over,
     * and the server never sent it ({@see dumpHere()}); out of it, where it
     * is not fetched ({@see unfetched()}): its bytes are not here.
     *
     * @return \Closure(string): ?string
     */
    private function whyNotCopied(string $source, string $target): \Closure
    {
        return function (string $path) use ($source, $target): ?string {
            $relative = $this->relative($target.\substr($path, \strlen($source))); // as the root is spelled: /var is /private/var

            $at = $this->absolute((string) $relative); // out of the project: the root, which no link is above

            return \array_key_first(\array_filter([
                'lands through a link' => Files::throughLink($this->realRoot, $at),
                'is not fetched yet' => !\in_array(false, [$this->nowhere($relative, $at), $this->unfetched($path)], strict: true),
            ]));
        };
    }

    /**
     * Whether what lands at $relative lands nowhere a server copy can reach:
     * outside the project, or where $checked is reached through a link of
     * the user's ({@see dumpHere()}).
     */
    private function nowhere(?string $relative, string $checked): bool
    {
        return \in_array(true, [null === $relative, Files::throughLink($this->realRoot, $checked)], strict: true);
    }

    /**
     * $dir holds one of the server's not written here — by a listing of it,
     * or by the walk: not all of it seen, moved out of the project the
     * server's would be removed with what never came. Landed again once a
     * listing writes all of it. One never asked (the reconnect's root, the
     * link lost while it was on its way) is asked as before.
     */
    private function notAllHere(string $dir): void
    {
        $this->listed = \array_replace($this->listed, \array_fill_keys(\array_keys(\array_intersect_key($this->listed, [$dir => true])), value: false));
    }

    /**
     * Whether $path has bytes only the server holds: a placeholder, a file
     * whose newer copy a listing found is not here ({@see ListingOrder::isBehind()}),
     * or a folder the index knows no listing of which has landed this session — never
     * asked, its first still on its way, or one of it not written since
     * ({@see notAllHere()}) — and not made here new. What is in it was never seen here, whatever else (a
     * search hit, a save) landed in it: only a listing says all of it. One
     * landed, asked again, is seen still while that listing is on its way:
     * what the server added since is not (a later listing lands it). One
     * the walk reported, never opened, is asked to be opened first too.
     */
    private function unfetched(string $path): bool
    {
        $relative = (string) $this->relative($path);
        $unseen = !\in_array(true, [!$this->index->isFolder($relative), true === ($this->listed[$relative] ?? null)], strict: true);

        return \in_array(true, [null !== $this->placeholder($path), $unseen, $this->order->isBehind($relative)], strict: true);
    }

    /**
     * The server's $bytes written at $relative here — never through a link of
     * the user's, which dumpFile() follows out of the project: a placeholder
     * swapped for `-> ~/.bashrc` while its fetch was on its way. Throws then.
     */
    private function dumpHere(string $relative, string $bytes): void
    {
        RemotePaths::refuseThroughALink($this->realRoot, $this->absolute($relative));
        $this->fs->dumpFile($this->absolute($relative), $bytes);
    }

    /**
     * Whether $write wrote $relative here; if not, it is said. Run in an
     * answer from the server, a throw would land in the loop and leave
     * whoever waits on that answer — the change queue, a tab — waiting for good.
     */
    private function wroteHere(string $relative, \Closure $write): bool
    {
        return RemotePaths::wrote($write, fn () => $this->notifier->error($this->translator->trans('Could not write %file%', ['%file%' => $relative]), slot: self::SLOT));
    }

    /**
     * Send $bytes as $relative. While an upload of it is queued and not
     * started, a later save only replaces what that upload will send.
     */
    private function upload(string $relative, string $bytes): void
    {
        $this->written += [$relative => false];
        unset($this->stubs[$relative]); // saved here, even empty: the user's, not a copy's stub
        $this->saves[$relative] = ++$this->saved;
        $queued = $this->uploading[$relative] ?? null;
        if (null !== $queued) {
            $this->bytes[$queued] = $bytes;
            $this->saveOf[$queued] = $this->saved;

            return;
        }
        $id = ++$this->uploads;
        $this->uploading[$relative] = $id;
        $this->bytes[$id] = $bytes;
        $this->saveOf[$id] = $this->saved;
        $queuedAt = $this->marks->count(); // a move from now on seals it: its answer follows the file
        $new = RemotePaths::isNew($this->written, $relative);
        $this->change(
            $relative,
            function (RemoteTransport $transport, \Closure $answered) use ($relative, $id, $queuedAt, $new): void {
                if (\array_key_exists($id, $this->dropped)) {
                    unset($this->dropped[$id], $this->bytes[$id], $this->saveOf[$id]);
                    $answered(null);

                    return;
                }
                // Taken on the first try: a save from now on is a new upload,
                // and a try again after the link was lost sends the same bytes.
                $this->uploading = \array_diff($this->uploading, [$id]); // wherever it is
                $bytes = $this->bytes[$id] ?? '';
                $expected = $this->expected($transport, $relative, $queuedAt, $this->saveOf[$id] ?? 0, $new);
                $transport->put($relative, $bytes, $expected, function (RemoteStamp|string|null $answer) use ($relative, $id, $bytes, $expected, $answered, $transport, $queuedAt): void {
                    $this->marks->refusedMoves->answered($relative, $expected, $answer);
                    if (\is_string($answer)) {
                        $answered($answer);

                        return;
                    }
                    unset($this->bytes[$id], $this->saveOf[$id]);
                    $this->uploaded($transport, $relative, $bytes, $answer, $answered, $queuedAt);
                });
            },
            function (string $why, ?string $now) use ($relative, $id): void {
                unset($this->bytes[$id], $this->saveOf[$id]);
                $this->keep($relative, $now, $why);
            },
        );
    }

    /**
     * $relative moved: an upload of it, or of anything under it, that is
     * queued keeps what it will send — it is still the server's next step
     * on the way to this — but a later save there is a new file's. Gone or
     * moved over, it is dropped instead ({@see drop()}), never sealed first:
     * a sealed upload is out of drop()'s reach.
     */
    private function seal(string $relative): void
    {
        $this->uploading = \array_filter($this->uploading, static fn (int|string $path): bool => null === RemoteIndex::moved((string) $path, $relative, $relative), \ARRAY_FILTER_USE_KEY);
    }

    /**
     * The stamp an upload of $relative queued at number $queuedAt is sent
     * against: the server's copy as the index knows it where the file is
     * now — the index entry moves with it — or none to check when it is
     * gone, or when save number $save came after its conflict was said: it
     * is to overwrite. One made before it was said is checked still — the
     * user had not seen it. A file new here is sent against nothing, to a
     * transport that refuses then ({@see RemoteTransport::refusesOverwrite()}).
     */
    private function expected(RemoteTransport $transport, string $relative, int $queuedAt, int $save, bool $new): ?RemoteStamp
    {
        $now = (string) $this->marks->whereNow($relative, $queuedAt); // gone: '', the root, which has no stamp

        return $save > ($this->force[$now] ?? \PHP_INT_MAX) ? null : $this->againstNothing($transport, $relative, $queuedAt, $new, $this->index->stamp($now));
    }

    /**
     * {@see RemoteStamp::absent()} for $relative, queued at number $queuedAt,
     * where it is now new here ({@see $written}) and $transport refuses then
     * — gone since, where it was $new as it was queued; else $otherwise.
     */
    private function againstNothing(RemoteTransport $transport, string $relative, int $queuedAt, bool $new, ?RemoteStamp $otherwise = null): ?RemoteStamp
    {
        $now = (string) $this->marks->whereNow($relative, $queuedAt);

        // Gone, with one of ours landed there before it: that one is what it goes over.
        $gone = !\in_array(false, [$new, $this->marks->refusedMoves->neverSent($relative)], strict: true);
        // Nor over what a refused move left there: someone else's.
        $new = \in_array(true, [RemotePaths::isNew(['' => $gone] + $this->written, $now), $this->marks->refusedMoves->isTaken($relative, $otherwise)], strict: true);

        return RemotePaths::against($new, $transport, $otherwise);
    }

    /**
     * Where what was at $relative when number $asked was asked is now: its
     * name — moved since, its new one — or none once gone.
     *
     * @return list<string>
     */
    private function where(string $relative, int $asked): array
    {
        return \array_values(\array_filter([$this->marks->whereNow($relative, $asked)], static fn (?string $at): bool => null !== $at));
    }

    /**
     * A fetch of $relative overtaken: what is here now is what the asker
     * gets — the file, or nothing. A placeholder moved there since is asked
     * for only once nothing of ours is on its way, anywhere: a move still
     * queued — of it, or of a folder above it — would have the server answer
     * with what it holds before the move. Otherwise the asker gives up, and
     * asks again by opening it again.
     *
     * @param \Closure(): void       $then
     * @param (\Closure(): void)|null $failed
     */
    private function settle(string $relative, \Closure $then, ?\Closure $failed): void
    {
        $path = $this->absolute($relative);
        $again = null !== $this->placeholder($path) && !$this->ours($relative) && 0 === $this->queue->pending();
        $again ? $this->fetch($relative, $then, $failed) : $this->watchers->end($relative, \is_file($path) && null === $this->placeholder($path), $then, $failed);
    }

    /**
     * Ask again, once the link is back, for $relative, asked at number
     * $asked — unless it moved or went meanwhile: then it is settled as an
     * overtaken fetch is ({@see settle()}). Asked at the old name it would
     * land there; at the new one, before the server has made the move, it
     * is not there yet.
     *
     * @param \Closure(): void       $then
     * @param (\Closure(): void)|null $failed
     */
    private function fetchNow(string $relative, int $asked, \Closure $then, ?\Closure $failed): void
    {
        $relative === $this->marks->whereNow($relative, $asked) ? $this->fetch($relative, $then, $failed) : $this->settle($relative, $then, $failed);
    }

    /**
     * {@see where()}, unless a save of ours was made there after save number
     * $savedAt: a copy landing late is not written over it.
     *
     * @return list<string>
     */
    private function unwritten(string $relative, int $asked, int $savedAt): array
    {
        return \array_values(\array_filter($this->where($relative, $asked), fn (string $at): bool => ($this->saves[$at] ?? 0) <= $savedAt));
    }

    /** Whether $dir may be asked for: not one the server no longer has, kept here ({@see ListingOrder::goneThere()}). */
    private function askable(string $dir): bool
    {
        return !$this->order->goneThere($dir);
    }

    /**
     * @param list<string> $relatives
     *
     * @return list<string> those of $relatives a folder here
     */
    private function here(array $relatives): array
    {
        return \array_values(\array_filter($relatives, fn (string $relative): bool => \is_dir($this->absolute($relative))));
    }

    /** $relative, and all under it, is gone: no listing of it is asked for again. */
    private function forgetListings(string $relative): void
    {
        $this->listed = RemotePaths::without($this->listed, $relative);
        $this->wanted = RemotePaths::without($this->wanted, $relative);
        $this->retry = RemotePaths::without($this->retry, $relative);
    }

    /** $relative, and all under it, is moved over, gone, or copied over from here: an upload there still queued is not sent. */
    private function drop(string $relative): void
    {
        $under = \array_filter($this->uploading, static fn (int|string $path): bool => null !== RemoteIndex::moved((string) $path, $relative, $relative), \ARRAY_FILTER_USE_KEY);
        $this->dropped += \array_fill_keys($under, value: true);
        $this->uploading = \array_diff_key($this->uploading, $under);
    }

    /** A change to $relative refused: kept unsent where it is $now — moved since, under its new name — or, gone, only said. */
    private function keep(string $relative, ?string $now, string $why): void
    {
        null === $now ? $this->cannotChange($relative, $why) : $this->refused($now, $why);
    }

    /**
     * What the server answered an upload of $relative: its new stamp, or a
     * refusal because its copy changed — which it may not have: an upload
     * that landed and lost its answer with the link is tried again, and
     * finds its own bytes there. Those are adopted, not called a conflict.
     *
     * Either follows the file: moved since it was queued at number $queuedAt,
     * it lands or is kept under its new name; removed, a conflict is only
     * said.
     *
     * @param \Closure(?string): void $answered
     */
    private function uploaded(RemoteTransport $transport, string $relative, string $bytes, ?RemoteStamp $answer, \Closure $answered, int $queuedAt): void
    {
        // Where the file is now: moved since, its new name; removed, none.
        if (null !== $answer) {
            $this->marks->refusedMoves->sent($relative);
            \array_map(fn (string $at) => $this->landed($at, $answer), $this->where($relative, $queuedAt));
            $answered(null);

            return;
        }
        $this->check($transport, $relative, $bytes, $answered, $queuedAt);
    }

    /**
     * Whether what the server has at $relative, an upload of which it
     * refused as changed, is $bytes all the same: ours, landed with an
     * answer the link lost — or a conflict.
     *
     * @param \Closure(?string): void $answered
     */
    private function check(RemoteTransport $transport, string $relative, string $bytes, \Closure $answered, int $queuedAt): void
    {
        $transport->fetch($relative, function (RemoteFile|string $there) use ($transport, $relative, $bytes, $answered, $queuedAt): void {
            // Unread: a link lost meanwhile is waited on and the check made again; a server that answers, but not this, is a conflict.
            if (\is_string($there)) {
                $this->link->failed($transport, $there, fn () => $this->check($transport, $relative, $bytes, $answered, $queuedAt), fn () => $this->conflict($relative, $answered, $queuedAt));

                return;
            }
            $now = $this->where($relative, $queuedAt);
            // Ours there: recorded before the queue moves on, so a save of it next is sent against it.
            if ($there->bytes === $bytes) {
                $this->marks->refusedMoves->sent($relative);
                \array_map(fn (string $at) => $this->landed($at, $there->stamp), $now);
                $answered(null);

                return;
            }
            $this->conflict($relative, $answered, $queuedAt);
        });
    }

    /**
     * An upload of $relative, queued at number $queuedAt, refused because the
     * server's copy changed — said where the file is now.
     *
     * @param \Closure(?string): void $answered
     */
    private function conflict(string $relative, \Closure $answered, int $queuedAt): void
    {
        $now = $this->where($relative, $queuedAt);
        // Refused, so kept as any refusal is: the next listing would
        // fetch theirs over the cache, the reconciler would reload the
        // buffer — saved, so clean — and the edit would be gone.
        // Theirs: the queue moves on first — a save of it queued already
        // was made before this was said, and is not sent over theirs.
        $answered(null);
        $warning = $this->translator->trans('%file% changed on the server — save again to overwrite, or Take the Server\'s Copy', ['%file%' => $now[0] ?? $relative]);
        \array_map(
            function (string $at) use ($warning): void {
                $this->force[$at] ??= $this->saved; // the first warning standing: a save since it is to overwrite
                $this->unsent[$at] = $warning;
            },
            $now,
        );
        $this->notifier->warn($warning, slot: self::SLOT);
    }

    /** What is kept per path at and under $relative, which went or was moved over: forgotten with it. */
    private function forgetPaths(string $relative): void
    {
        $this->unsent = RemotePaths::without($this->unsent, $relative);
        $this->force = RemotePaths::without($this->force, $relative);
        $this->written = RemotePaths::without($this->written, $relative);
        $this->saves = RemotePaths::without($this->saves, $relative);
        $this->newer = RemotePaths::without($this->newer, $relative);
        $this->stubs = RemotePaths::without($this->stubs, $relative);
    }

    private function landed(string $relative, RemoteStamp $stamp): void
    {
        $this->troubled(null);
        unset($this->force[$relative], $this->written[$relative], $this->unsent[$relative], $this->newer[$relative]);
        $this->order->caughtUp($relative); // ours, the server's latest now
        $this->index->file($relative, $stamp, fetched: true);
        $this->index->save();
    }

    /**
     * What $make — a write, a make, a copy or a move to $relative — makes
     * where nothing stood, it and the folders above it, holds nothing stale:
     * what is made in it since is the user's. Only what stands once it is
     * done, failed halfway too: a name a folder that cannot be searched hides
     * is not made by it. Not told before the make for that reason — a
     * session killed in the middle of one leaves what it made stale. What the
     * walk could not write there, absent before and standing after as the
     * server has it — a file, a folder — it wrote: over.
     */
    private function anew(?string $relative, \Closure $make): void
    {
        $absent = \array_filter(RemotePaths::toMake($this->realRoot, $relative), fn (string $folder): bool => !RemotePaths::present($this->absolute($folder)));
        // What the walk could not write there, not here before: written by this make if it stands after it.
        $absent = [...$absent, ...\array_filter($this->order->failingUnder($relative), fn (string $path): bool => !RemotePaths::present($this->absolute($path)))];
        try {
            $make();
        } finally {
            $made = \array_filter($absent, fn (string $folder): bool => RemotePaths::present($this->absolute($folder)));
            // Ours, here: the walk's failure of it over — only made as the server has it, a folder over a file is not its.
            \array_map($this->order->wrote(...), \array_filter($made, fn (string $path): bool => \in_array($this->order->failingFolder($path), [null, \is_dir($this->absolute($path))], strict: true)));
            \array_map($this->order->madeHere(...), $made); // there again: asked for
            $cleared = \array_filter(\array_map($this->index->madeAnew(...), $made));
            \array_map($this->index->save(...), \array_filter([[] !== $cleared]));
        }
    }

    private function mkdirs(string $relative): void
    {
        // A directory we made holds what we put in it — one the server had already holds what it has: listed
        // again. Made, only where the index would know a folder the server had: in one whose listing landed.
        // New to the index in one not landed yet: asked, not seen — not listed before its make lands.
        $new = \array_filter([$relative], fn (string $folder): bool => !$this->index->isFolder($folder));
        $made = \array_filter($new, fn (string $folder): bool => true === ($this->listed[RemotePaths::parent($folder)] ?? null));
        // New here, or a make of it refused, made only where nothing is: a make says yes to a folder someone
        // made there since, whose content was never shown. Asked again after the link dropped, plainly: the
        // first may have made it, its answer lost — refused over our own, it would be taken for theirs.
        $strict = \array_filter([$relative], fn (string $folder): bool => \in_array(true, [!$this->index->isFolder($folder), $this->marks->refusedMoves->isUnmade($folder)], strict: true));
        $tries = 0;
        $this->index->directory($relative);
        $this->index->save();
        $this->listed = \array_fill_keys($made, value: true) + $this->listed + \array_fill_keys($new, value: false);
        $queuedAt = $this->marks->count(); // moved before its make answers, it is listed where it is then
        $this->change(
            $relative,
            function (RemoteTransport $transport, \Closure $answered) use ($relative, $queuedAt, $strict, &$tries): void {
                [$transport->mkdir(...), $transport->mkdirOntoNothing(...)][\count($strict) * (int) (0 === $tries++)]($relative, function (?string $error) use (
                    $relative,
                    $answered,
                    $queuedAt,
                    $strict,
                ): void {
                    // Made there — where it is now, not where it was (not what stands at its old name now): sent, and one only asked is listed now, what the server had
                    // in it before it has still. Even with a listing of that name on its way: asked before the make,
                    // or of another folder moved off that name, it may be dropped as out of date.
                    $at = \array_filter($this->where($relative, $queuedAt), static fn (): bool => null === $error);
                    $this->unsent = \array_diff_key($this->unsent, \array_flip($at));
                    // New, it is the server's under its own name — also in a folder a refused move left elsewhere.
                    \array_map($this->marks->refusedMoves->made(...), \array_filter($strict, static fn (): bool => null === $error));
                    $this->wanted += \array_fill_keys(\array_filter($at, fn (string $folder): bool => false === ($this->listed[$folder] ?? null)), value: true);
                    $answered($error);
                });
            },
            function (string $why, ?string $now) use ($relative, $strict): void {
                // Refused, not lost with the link: what is there is shown as the server has it, listed, not taken for empty.
                // Moved here meanwhile, not made there under its new name either: what is there is not ours.
                $marked = [...$strict, ...\array_slice(\array_filter([$now]), offset: 0, length: \count($strict))];
                \array_map($this->marks->refusedMoves->unmade(...), $marked);
                $this->listed = \array_diff_key($this->listed, \array_flip($marked));
                $this->wanted += \array_fill_keys($marked, value: true);
                $this->keep($relative, $now, $why);
            },
            null,
            [['kind' => 'make', 'path' => $relative, 'to' => '', 'dir' => true, 'over' => null, 'new' => false]],
        );
    }

    private function removeRemote(string $relative, bool $isDir): void
    {
        $this->marks->moving($relative, to: null);
        $new = RemotePaths::isNew($this->written, $relative);
        // Removed here: a save of it still queued is not sent over the server's copy unchecked, and
        // what the server refused of it, or is to be overwritten, went with it.
        // A file as it was last fetched or saved: removed only if the server's still is. Not with a change of it, or of a
        // folder it is in, still to land — whose answer the index never gets now; its save waiting is dropped below, so
        // not counted — nor once its conflict was said: removed knowing, as a save then overwrites.
        $landing = $this->queue->landsAt($relative, dropped: (int) \array_key_exists($relative, $this->uploading));
        $expected = [$this->index->stamp($relative), null][(int) \in_array(true, [$isDir, $landing, \array_key_exists($relative, $this->force)], strict: true)];
        // A folder, as its listings this session showed it: removed only if the server's holds only that — not with a
        // change of ours still to leave something in it, whose answer the index never gets now (a save in it still
        // waiting is dropped below, so not counted; a removal or a rename away leaves nothing), nor once a conflict in
        // it was said: removed knowing, as a file is — nor with one of a folder above it still to land: a save queued
        // under it before a rename of it counts under the old name.
        $waiting = \array_filter($this->uploading, static fn (int|string $path): bool => null !== RemoteIndex::moved((string) $path, $relative, $relative), \ARRAY_FILTER_USE_KEY);
        $mine = [
            $this->queue->writesUnder($relative, dropped: \array_map(static fn (): int => 1, $waiting)),
            $this->queue->touchesAtOrAbove(RemotePaths::parent($relative)),
            [] !== \array_diff_key($this->force, RemotePaths::without($this->force, $relative)),
        ];
        $contents = [
            static fn (): null => null,
            fn (): ?ListedContents => ListedContents::of(
                $this->index,
                $this->listed,
                $relative,
                fn (string $path): bool => !\in_array(false, [$this->order->isBehind($path), \array_key_exists($path, $this->fetching)], strict: true),
            ),
        ][(int) ($isDir && !\in_array(true, $mine, strict: true))]();
        $this->drop($relative);
        $this->forgetPaths($relative);
        $this->forgetListings($relative); // no longer there to list
        $this->forgetSaid($relative); // removed: new again once back
        $this->index->forget($relative);
        $this->index->save();
        $this->change(
            $relative,
            $this->marks->refusedMoves->remove($relative, $isDir, $new, $expected, $contents),
            function (string $why) use ($relative): void {
                $this->marks->refusedMoves->notRemoved($relative);
                $this->cannotChange($relative, $why);
            },
            null,
            // Kept past the session — not one never sent, which the server never had.
            \array_values(\array_filter([['kind' => 'remove', 'path' => $relative, 'to' => '', 'dir' => $isDir, 'over' => null, 'new' => false]], static fn (): bool => !$new)),
            writes: [], // leaves nothing there
        );
    }

    /**
     * Copy $source over $target here, a file or a folder with all it holds,
     * over whatever is there however new. A placeholder copied over a file
     * the server holds leaves it as it is: what the copy holds is the
     * server's original, written here as it lands ({@see copyRemote()}) —
     * written now, it would be nothing over what was fetched there, and stay
     * so if the copy were refused. Where the server holds none, no copy
     * lands: refused ({@see RemotePaths::refuseUncopyable()}).
     */
    private function copyHere(string $source, string $target): void
    {
        match (true) {
            \is_dir($source) => $this->copyFolderHere($source, $target),
            null !== $this->placeholder($source) && \is_file($target) => null,
            null !== $this->placeholder($source) => $this->stub($source, $target),
            default => $this->fs->copy($source, $target, overwriteNewerFiles: true),
        };
    }

    /**
     * A placeholder copied where nothing was: made here empty, to be written
     * as the copy lands — and taken away, if still empty, when the read is refused, the write fails or the project closes first. Where no server
     * copy lands it was refused before ({@see RemotePaths::refuseUncopyable()}).
     */
    private function stub(string $source, string $target): void
    {
        $this->fs->copy($source, $target);
        $this->stubs[(string) $this->relative($target)] = true;
    }

    /**
     * A link in a folder copied is left out — unlike a project on the disk,
     * which makes it again: no server is sent one ({@see uploadTree()}), and
     * made here, it would be a file the server never has, dangle or loop.
     * Linked from the top, what it points to is copied, as on the disk.
     */
    private function copyFolderHere(string $source, string $target): void
    {
        $this->fs->mkdir($target);
        foreach (RemotePaths::names($source) as $name) {
            \is_link($source.'/'.$name) ? null : $this->copyHere($source.'/'.$name, $target.'/'.$name);
        }
    }

    /**
     * Send what now sits at $target, a file or a directory with all it holds.
     * $from is the path here it was copied from, in the project or outside
     * it — null for what moved in: then all of it is new there. A
     * placeholder at $from has no content here to send, so the copy's
     * content comes from the server's original.
     *
     * @param list<string> $fresh the paths new here, read before they were made: sent against nothing
     */
    private function uploadTree(string $target, ?string $from, array $fresh = []): void
    {
        $path = $this->absolute($target);
        if (\is_dir($path)) {
            // A folder there already — copied over — is made again: its make may have been refused, the
            // server's removed since, or the index may hold a file there. Seen or not as it was ({@see mkdirs()}).
            $this->mkdirs($target);
            foreach (RemotePaths::names($path) as $name) {
                // A link in it is not sent — no transport makes one, and followed it may dangle or
                // loop. One copied from the top is what it points to; one moved in is refused. Nor is
                // what a link in the copy was left out over: it is as it was.
                $was = null === $from ? null : $from.'/'.$name;
                RemotePaths::linked($path.'/'.$name, $was) ? null : $this->uploadTree(RemotePaths::join($target, $name), $was, $fresh);
            }

            return;
        }
        if (RemotePaths::leftAsItIs($this->written, $this->index, $target, $from)) {
            return;
        }
        // New until it lands. Only a new one is marked: a copy over a placeholder leaves it one till its copy lands.
        $this->written = \array_replace($this->written, \array_fill_keys(\array_intersect([$target], $fresh), value: true));
        // A copy of what was written here is of those bytes — refused or not —
        // never of the server's original (outside the project, or moved in: no placeholder).
        null !== $this->placeholder((string) $from) ? $this->copyOver((string) $this->relative((string) $from), $target) : $this->replace($target, (string) \file_get_contents($path));
    }

    /** $target a copy of placeholder $source: what is there stays, with what was queued or refused of it, until it lands. */
    private function copyOver(string $source, string $target): void
    {
        $this->seal($target); // a save from now on is queued behind this
        $this->copyRemote($source, $target);
    }

    /**
     * Send $bytes, now at $target in place of what was there. A copy of a
     * placeholder does not come here: what was there stays here until its
     * copy lands, and with it what was queued or refused of it.
     */
    private function replace(string $target, string $bytes): void
    {
        // What was queued there is not what is there now. One on its way still lands there — this one
        // is checked against what it left — or is refused over theirs, which this one is too.
        $this->drop($target);
        // What was refused or forced there is not what is there now: its upload's own answer is.
        unset($this->unsent[$target], $this->force[$target]);
        $this->upload($target, $bytes);
    }

    /**
     * A copy of a file never fetched: read the server's original, and write
     * it at $target there and here. Refused there once written here, it is
     * only here: unsent, as a refused save — a listing would otherwise take
     * the server's old stamp as this copy's. Not read, or not written here,
     * it is undone: not sent, its stub taken away.
     */
    private function copyRemote(string $source, string $target): void
    {
        $wrote = false; // by any try: a retry that cannot read the original again leaves what one wrote here
        $queuedAt = $this->marks->count(); // moved or removed before it lands, the copy follows it here
        $savedAt = $this->saved; // saved there since, it lands under that save
        $new = RemotePaths::isNew($this->written, $target);
        $this->change(
            $target,
            function (RemoteTransport $transport, \Closure $answered) use ($source, $target, &$wrote, $queuedAt, $savedAt, $new): void {
                $this->marks->refusedMoves->fetch($transport, $source, function (RemoteFile|string $answer) use ($transport, $target, $answered, &$wrote, $queuedAt, $savedAt, $new): void {
                    if (\is_string($answer)) {
                        $answered($answer);

                        return;
                    }
                    $at = $this->unwritten($target, $queuedAt, $savedAt); // where it is now
                    if (!$this->wroteHere(\implode(', ', $at), fn (): array => \array_map(fn (string $path) => $this->dumpHere($path, $answer->bytes), $at))) {
                        // Undone: not sent — the server would hold what is not here.
                        $this->undoStubs($target, $queuedAt, $savedAt);
                        $answered(null);

                        return;
                    }
                    $this->stubsNoMore($target, $queuedAt); // written
                    $wrote = true;
                    $this->written += \array_fill_keys($at, value: false); // here, till it lands there
                    // Over what is there — a copy over a file — with no stamp to check, so never refused as a
                    // conflict; new here, against nothing: refused, it is checked as a refused save is.
                    $bytes = $answer->bytes;
                    $expected = $this->againstNothing($transport, $target, $queuedAt, $new);
                    $transport->put($target, $bytes, $expected, done: function (RemoteStamp|string|null $stamp) use ($expected, $transport, $target, $bytes, $answered, $queuedAt, $savedAt): void {
                        $this->marks->refusedMoves->answered($target, $expected, $stamp);
                        if (\is_string($stamp)) {
                            $answered($stamp);

                            return;
                        }
                        if (null === $stamp) {
                            $this->check($transport, $target, $bytes, $answered, $queuedAt);

                            return;
                        }
                        $this->marks->refusedMoves->sent($target);
                        // The server's stamp wherever it is — a save there since is checked against it, no longer new — and landed
                        // where none was made.
                        \array_map(fn (string $at) => $this->index->file($at, $stamp, fetched: true), $this->where($target, $queuedAt));
                        $this->written = \array_replace(
                            $this->written,
                            \array_fill_keys(\array_keys(\array_intersect_key($this->written, \array_flip($this->where($target, $queuedAt)))), value: false),
                        );
                        \array_map(fn (string $at) => $this->landed($at, $stamp), $this->unwritten($target, $queuedAt, $savedAt));
                        $answered(null);
                    });
                });
            },
            function (string $why, ?string $now) use ($target, &$wrote, $queuedAt, $savedAt): void {
                // Written here, not there: only here, as a refused save. Else never written: undone, and said
                // — gone since, by the name it had.
                $wrote ? $this->keep($target, $now, $why) : $this->notRead($now ?? $target, $why, $target, $queuedAt, $savedAt);
            },
        );
    }

    /**
     * A copy whose original the server refused to read — not a lost link,
     * that is tried again: nothing will be written in its stub.
     */
    private function notRead(string $at, string $why, string $target, int $queuedAt, int $savedAt): void
    {
        $this->undoStubs($target, $queuedAt, $savedAt);
        $this->cannotRead($at, $why);
    }

    /**
     * A copy undone: the stubs it made here go — where it is now and not
     * saved there since ({@see unwritten()}), and still empty files: one
     * written outside Porta, or a folder made there, is not its stub any more
     * — and none of its names is a stub any more.
     */
    private function undoStubs(string $target, int $queuedAt, int $savedAt): void
    {
        $this->takeAway(\array_keys(\array_intersect_key($this->stubs, \array_flip($this->unwritten($target, $queuedAt, $savedAt)))));
        $this->stubsNoMore($target, $queuedAt);
    }

    /**
     * Each of $stubs that still is one — an empty file — removed, looked at
     * just before: one written outside Porta, a link or a folder made there
     * stays. Not removed, it stays as it is.
     *
     * @param list<array-key> $stubs a file named `0` is an int key
     */
    private function takeAway(array $stubs): void
    {
        \array_map(fn (int|string $stub) => RemotePaths::removeIfEmpty($this->realRoot, $this->absolute((string) $stub), $this->fs), $stubs);
    }

    /** None of the names a copy to $target has had since $queuedAt is a stub of it any more: its fetch answered. */
    private function stubsNoMore(string $target, int $queuedAt): void
    {
        $this->stubs = \array_diff_key($this->stubs, \array_flip($this->where($target, $queuedAt)));
    }

    /**
     * Queue a change for the server. Without a transport there is no server
     * to tell, and the queue moves straight on.
     *
     * $attempt answers null once the server has it — or has answered for
     * good — and a reason when the call failed. Then the queue holds: a link
     * that is down waits at its head and tries $attempt again once it is
     * back; a server that refused it has $refused told why, and the queue
     * moves on. The queue moves on, too, when what ran threw: a stalled
     * queue would keep every later change, and the quit, waiting forever.
     *
     * @param \Closure(RemoteTransport, \Closure(?string): void): void $attempt
     * @param \Closure(string, ?string): void                          $refused why, and where the path is now — null once gone
     * @param string|null                                              $from    a rename's other side, whose folder it changes too
     * @param list<array{kind: 'move'|'remove'|'make', path: string, to: string, dir: bool, over: array{dir: bool, size: int, mtime: int, fetched: bool}|null, new: bool}> $kept
     *                                                                                                                                                       what of it is kept till answered, past the session ({@see UnsentChanges})
     * @param list<string>|null                                        $writes  where it leaves something there: $relative when null — none for a removal
     */
    private function change(string $relative, \Closure $attempt, \Closure $refused, ?string $from = null, array $kept = [], ?array $writes = null): void
    {
        // Marked as it is queued, and again as it is answered: a listing asked
        // before either describes a server this change is about to make, or
        // has made, out of date.
        $touched = null === $from ? [$relative] : [$relative, $from];
        $this->marks->queued($touched);
        $queuedAt = $this->marks->count();
        \array_map(fn (array $change) => $this->marks->unsentChanges->queued($queuedAt, $change), $kept);
        // A rename's source too: what the server says of it is about to be stale.
        $this->queue->add($touched, writes: $writes, run: function (\Closure $next) use ($attempt, $refused, $touched, $relative, $queuedAt): void {
            // The cell counts what is on its way: one fewer once answered.
            $done = function () use ($next, $touched, $queuedAt): void {
                $this->marks->mark($touched);
                $this->marks->unsentChanges->answered($queuedAt);
                $this->marks->refusedMoves->save(); // whatever the answer told
                $this->marks->unsentWrites->save(\array_diff_key($this->written, $this->stubs)); // a copy's stub is not the user's: its copy is lost with the session
                $next();
                $this->cellChanged();
            };
            $transport = $this->transport();
            if (null === $transport) {
                $this->queue->hold(); // run again once a plugin gives the server: let go, what it moved or removed came back

                return;
            }
            $try = null;
            // Told where the path is now: moved or gone since it was queued, a refusal follows it.
            $refused = fn (string $why) => $refused($why, $this->marks->whereNow($relative, $queuedAt));
            $try = function () use ($transport, $attempt, $refused, $done, &$try): void {
                $attempt($transport, function (?string $failure) use ($transport, $refused, $done, &$try): void {
                    if (null === $failure) {
                        $done();

                        return;
                    }
                    $this->link->failed($transport, $failure, $try, static function () use ($refused, $failure, $done): void {
                        try {
                            $refused($failure);
                        } finally {
                            $done();
                        }
                    });
                });
            };
            try {
                $try();
            } catch (\Throwable $error) {
                $done();

                throw $error;
            }
        });
        $this->marks->unsentWrites->save(\array_diff_key($this->written, $this->stubs)); // a copy's stub is not the user's: its copy is lost with the session // a save, a move or a remove of what is unsent: kept as it is now
        $this->cellChanged();
    }

    /** A change the server refused: it stays here, unsent, and is said. */
    private function refused(string $relative, string $why): void
    {
        $this->unsent[$relative] = $why;
        $this->cannotChange($relative, $why);
    }

    /**
     * Whether a change of ours to $relative is on its way or was refused —
     * either way what the server says of it is not to be taken over it.
     */
    private function ours(string $relative): bool
    {
        return $this->queue->touches($relative) || \array_key_exists($relative, $this->unsent);
    }

    /**
     * Whether a change of ours — on its way and still here, or refused — is
     * at or under $relative: removing it would lose it. A removal or a
     * rename away on its way leaves nothing here to lose.
     */
    private function holdsOurs(string $relative): bool
    {
        $here = fn (string $path): bool => RemotePaths::present($this->absolute($path));
        $under = static fn (string $path): bool => null !== RemoteIndex::moved($path, $relative, $relative);

        return \array_any($this->queue->touchedUnder($relative), $here) || \array_any(RemotePaths::paths($this->unsent), $under);
    }

    /** The last thing the server refused, or null once it answered yes: the cell says it, so a change is said. */
    private function troubled(?string $trouble): void
    {
        if ($trouble !== $this->trouble) {
            $this->trouble = $trouble;
            $this->cellChanged();
        }
    }

    /** What the status cell shows moved — the count on its way, the last refusal — whatever else did not. */
    private function cellChanged(): void
    {
        $this->events->dispatch(new StatusCellsChanged());
    }

    /** $dir's listing refused with $error: asked again later — the more so the more it was so in a row — its card said once, the cell each time. */
    private function refusedAgain(string $dir, string $error): void
    {
        $times = $this->order->refused($dir, $error);
        $this->retry[$dir] = $this->polls + (self::RETRY_POLLS << \min($times - 1, self::RETRY_DOUBLINGS));
        $this->troubled($error); // the cell says it each time: another listing's yes cleared it since
        \array_map(fn () => $this->cannotRead($dir, $error), \array_filter([1 === $times]));
    }

    private function cannotRead(string $relative, string $error): void
    {
        $this->troubled($error);
        $this->notifier->error($this->translator->trans('Cannot read %file% from the server: %error%', RemotePaths::about($relative, $error)), slot: self::SLOT);
    }

    private function cannotChange(string $relative, string $error): void
    {
        $this->troubled($error);
        $this->notifier->error($this->translator->trans('Cannot change %file% on the server: %error%', RemotePaths::about($relative, $error)), slot: self::SLOT);
    }

    /** Whether $relative is here, known to the index, or listed but not written here: the server's, maybe — not new. */
    private function seen(string $relative): bool
    {
        return \in_array(true, [RemotePaths::present($this->absolute($relative)), null !== $this->index->get($relative), $this->unwrittenNames->has($relative)], strict: true);
    }

    /**
     * The transport for this project, asked of the plugins until one answers:
     * none may have activated yet, and one may be enabled later.
     */
    private function transport(): ?RemoteTransport
    {
        $spec = $this->location->remote;
        if (null === $this->transport && null !== $spec) {
            $this->transport = $this->transports->remoteTransport($spec);
            $this->transport?->onRetry($this->reconnect(...));
            $this->queue->resume(); // what was changed before there was one, held till now: run again — none yet, held again
        }

        return $this->transport;
    }

    /**
     * Something needed the server and no enabled plugin serves its scheme:
     * the cache is all there is. Said once — the rest is the same news.
     */
    private function complain(): void
    {
        if ($this->complained) {
            return;
        }
        $this->complained = true;
        $this->notifier->error($this->translator->trans('No enabled plugin opens %scheme%:// projects', ['%scheme%' => $this->location->remote->scheme ?? '']));
    }

    /**
     * $path relative to the root, or null when it is not the server's to know
     * of: the project is not remote, or the path is outside it, or in what
     * stays on this machine.
     */
    private function relative(string $path): ?string
    {
        if (!$this->location->isRemote()) {
            return null;
        }
        $root = \array_find([$this->realRoot, $this->rootDir], static fn (string $root): bool => $path === $root || \str_starts_with($path, $root.'/'));

        return match (true) {
            null === $root => null,
            $path === $root => '',
            RemotePaths::syncable($relative = \substr($path, \strlen($root) + 1)) => $relative,
            default => null,
        };
    }

    private function absolute(string $relative): string
    {
        return '' === $relative ? $this->realRoot : $this->realRoot.'/'.$relative;
    }
}
