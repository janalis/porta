<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Tests\Source;

use PHPUnit\Framework\TestCase;
use Porta\DiffPlugin\DiffLine;
use Porta\GitPlugin\Process\GitProcessRunner;
use Porta\GitPlugin\Process\GitRemote;
use Porta\Plugin\Runtime\PluginManager;
use Porta\Plugin\Runtime\PluginSettings;
use Porta\ReviewPlugin\Model\Anchor;
use Porta\ReviewPlugin\Model\ChangedFile;
use Porta\ReviewPlugin\Model\Changeset;
use Porta\ReviewPlugin\Model\Comment;
use Porta\ReviewPlugin\Model\Review;
use Porta\ReviewPlugin\Model\SourceKind;
use Porta\ReviewPlugin\Model\Target;
use Porta\ReviewPlugin\Model\TargetKind;
use Porta\ReviewPlugin\Model\Thread;
use Porta\ReviewPlugin\Source\ChangesetLoader;
use Porta\ReviewPlugin\Source\ThreadContext;
use Porta\Tests\Support\GitBinary;
use Porta\Tests\Support\Probe;
use Porta\Tests\Support\PumpsLoop;
use Porta\Tests\Support\TempProject;
use Porta\Tests\Support\TestPluginRuntime;
use Porta\Widget\CodeEditorWidget;
use Porta\Widget\StatusBarWidget;
use Symfony\Component\EventDispatcher\EventDispatcher;

/** Which range is read for what was asked, by git itself. */
final class ChangesetLoaderTest extends TestCase
{
    use GitBinary;
    use PumpsLoop;

    private TempProject $project;

    /** How often commits arrived. */
    private int $arrived = 0;

    private function loader(TempProject $project): ChangesetLoader
    {
        $settings = new PluginSettings($project->dir, []);
        $manager = new PluginManager(new EventDispatcher(), $settings);
        $manager->wireRuntime(TestPluginRuntime::create(new CodeEditorWidget(), new StatusBarWidget()));
        $api = $manager->api('review', rootDir: $project->dir, settings: $settings);

        return new ChangesetLoader($api, new GitProcessRunner($project->dir), new GitRemote($project->dir), function (): void {
            ++$this->arrived;
        });
    }

    private function repository(): TempProject
    {
        $this->skipWithoutGit();
        $this->project = new TempProject(['a.php' => "<?php\n1;\n"]);
        $this->project->initGit('main');

        return $this->project;
    }

    /** @return array{?Changeset, ?string} */
    private function load(ChangesetLoader $loader, ?Target $target = null, ?Review $review = null): array
    {
        $answer = null;
        $loader->load($target ?? new Target(), $review, static function (?Changeset $changeset, ?string $error) use (&$answer): void {
            $answer = [$changeset, $error];
        });
        $this->await(static function () use (&$answer): bool {
            return null !== $answer;
        }, what: 'the changeset');
        \assert(null !== $answer, description: 'awaited');

        return $answer;
    }

    /** @return list<string> */
    private static function files(?Changeset $changeset): array
    {
        return \array_map(static fn (ChangedFile $f): string => $f->status.' '.$f->path, $changeset->files ?? []);
    }

    public function testWithNothingAskedForItIsTheLocalChangesThenTheLastCommit(): void
    {
        $project = $this->repository();
        $loader = $this->loader($project);

        $project->git('add', '-A');
        [$unborn] = $this->load($loader);
        $this->assertSame(['A a.php'], self::files($unborn), 'before the first commit everything is new');

        $project->commitAll('first: one');
        $project->write('a.php', content: "<?php\n2;\n");
        $project->write('new.php', content: "<?php\n");
        [$local, $error] = $this->load($loader);
        $this->assertNull($error);
        $this->assertSame(['M a.php', 'A new.php'], self::files($local), 'the untracked one with them');
        $this->assertSame(['local', 'Local changes', true], [$local?->key, $local?->title, $local?->live]);

        $hash = $project->commitAll('second');
        [$last] = $this->load($loader);
        $this->assertSame(['M a.php', 'A new.php'], self::files($last), 'a clean tree: the last commit');
        $this->assertSame([$hash.' second', false], [$last?->title, $last?->live]);
        $this->assertSame('commit:'.\trim($project->git('rev-parse', 'HEAD')), $last?->key);
    }

    public function testAnEmptyRepositoryAndNoRepositoryAreSaid(): void
    {
        $this->skipWithoutGit();
        $empty = new TempProject();
        $empty->initGit();
        [$changeset, $error] = $this->load($this->loader($empty));
        $this->assertSame([[], null], [$changeset?->files, $error]);

        [$changeset, $error] = $this->load($this->loader(new TempProject(['a' => ''])));
        $this->assertNull($changeset);
        $this->assertSame('This project is not a git repository', $error);
    }

    public function testACommitAndABranchAreReadByName(): void
    {
        $project = $this->repository();
        $project->commitAll('first');
        $project->git('checkout', '-q', '-b', 'feature');
        $project->write('b.php', content: "<?php\n");
        $project->commitAll('on the branch');
        $project->git('checkout', '-q', 'main');
        $project->write('c.php', content: "<?php\n");
        $project->commitAll('on main meanwhile');
        $project->git('checkout', '-q', 'feature');
        $project->write('dirty.php', content: "<?php\n");
        $loader = $this->loader($project);

        [$branch] = $this->load($loader, new Target(TargetKind::Branch, 'main'));
        $this->assertSame(['A b.php'], self::files($branch), 'from where the two parted, and only what is committed');
        $this->assertSame(['branch:main', 'This branch against main', false], [$branch?->key, $branch?->title, $branch?->live]);

        [$root] = $this->load($loader, new Target(TargetKind::Commit, 'feature~1'));
        $this->assertSame(['A a.php'], self::files($root));

        $project->git('merge', '-q', '--no-edit', 'main');
        [$merge] = $this->load($loader, new Target(TargetKind::Commit, 'HEAD'));
        $this->assertSame(['A c.php'], self::files($merge), 'a merge is what it brought in');

        $this->assertSame([null, 'git could not read nowhere...HEAD'], $this->load($loader, new Target(TargetKind::Branch, 'nowhere')));
        $this->assertSame([null, 'git could not read nowhere'], $this->load($loader, new Target(TargetKind::Commit, 'nowhere')));
    }

    public function testALocalReviewIsReadAgainstItsBase(): void
    {
        $project = $this->repository();
        $base = $project->commitAll('first');
        $project->write('b.php', content: "<?php\n");
        $project->commitAll('second');
        $loader = $this->loader($project);

        [$head] = $this->load($loader, review: new Review(SourceKind::Local, 'agent', 'agent'));
        $this->assertSame([[], true, 'agent', 'review:agent'], [$head?->files, $head?->live, $head?->title, $head?->key], 'nothing uncommitted: no files, and no last commit in their place');
        [$changeset] = $this->load($loader, review: new Review(SourceKind::Local, 'agent', 'Tidy', baseSha: $base));
        $this->assertSame(['A b.php'], self::files($changeset));
        $this->assertSame('agent · Tidy', $changeset?->title);

        // The base is an agent's to write: an option there is a name git does not know.
        $this->assertSame('git could not read --output=pwned', $this->load($loader, review: new Review(SourceKind::Local, 'agent', 'x', baseSha: '--output=pwned'))[1]);
        // And so are the two commits a forge names.
        $this->assertSame('git could not read --output=pwned...HEAD', $this->load($loader, review: new Review(SourceKind::GitHub, '1', 'x', baseSha: '--output=pwned', headSha: 'HEAD'))[1]);
        $this->assertSame([], \glob($project->path('pwned*')), 'and nothing was written');

        [$bare] = $this->load($this->loader(new TempProject()), review: new Review(SourceKind::Local, 'agent', 'x'));
        $this->assertSame([], $bare?->files, 'outside a repository its conversations still have somewhere to go');
    }

    public function testAForgeReviewsMissingCommitsAreFetchedOnceAndNoBranchMoves(): void
    {
        $origin = $this->repository();
        $base = $origin->commitAll('base');
        $base = \trim($origin->git('rev-parse', $base));
        $clone = new TempProject();
        $clone->git('clone', '-q', $origin->dir, '.');
        $origin->git('checkout', '-q', '-b', 'theirs');
        $origin->write('b.php', content: "<?php\n");
        $origin->commitAll('head');
        $head = \trim($origin->git('rev-parse', 'HEAD'));
        $review = static fn (string $remote): Review => new Review(SourceKind::GitHub, '42', 'Theirs', baseSha: $base, headSha: $head, remote: $remote);
        $before = $clone->git('for-each-ref');
        $second = new TempProject();
        $second->git('clone', '-q', $origin->dir, '.');

        [$none, $why] = $this->load($this->loader($clone), review: $review(''));
        $this->assertSame(['PR #42 · Theirs', [], 'git could not read '.$base.'...'.$head], [$none?->title, $none?->files, $why], 'no remote to ask; its conversations can still be shown');
        $loader = $this->loader($clone);
        [$none, $why] = $this->load($loader, review: $review('nowhere'));
        $this->assertSame([], $none?->files);
        $this->assertStringStartsWith('The commits under review are not here, and could not be fetched: ', (string) $why);
        $this->assertStringContainsString('nowhere', (string) $why);
        [, $why] = $this->load($loader, review: $review('origin'));
        $this->assertStringContainsString('nowhere', (string) $why, 'not asked again by itself, and still saying why');
        $this->assertSame(0, $this->arrived);
        $loader->retry();
        $this->assertNull($this->load($loader, review: $review('origin'))[1], 'asked again when the user does');
        $this->assertSame(1, $this->arrived);

        [$changeset, $why] = $this->load($this->loader($second), review: $review('origin'));
        $this->assertNull($why);
        $this->assertSame(['A b.php'], self::files($changeset));
        $this->assertSame(['PR #42 · Theirs', 'review:PR #42', false], [$changeset?->title, $changeset?->key, $changeset?->live]);
        $this->assertSame($before, $clone->git('for-each-ref'), 'no branch, tag or remote branch moved');
        $this->assertFileDoesNotExist($clone->path('.git/FETCH_HEAD'));

        // Commits the remote has not got either: said, and not fetched for ever.
        $gone = new Review(SourceKind::GitHub, '43', 'Gone', baseSha: $base, headSha: \str_repeat('1', times: 40), remote: 'origin');
        $this->assertStringStartsWith('The commits under review are not here', (string) $this->load($this->loader($second), review: $gone)[1]);
    }

    /** Not the working copy's: it may have other code on those lines. */
    public function testTheFilesAForgeReviewTalksAboutAreReadFromItsCommit(): void
    {
        $project = $this->repository();
        $project->write('told.php', content: "<?php\nreviewed();"); // no newline at the end, which git has a line about
        $project->write('.gitattributes', content: "told.php -diff\n");
        $project->write('logo.png', content: "PNG\n\0\x1b[2J\n");
        $project->commitAll('base');
        $base = \trim($project->git('rev-parse', 'HEAD'));
        $project->write('a.php', content: "<?php\n2;\n");
        $project->commitAll('head');
        $head = \trim($project->git('rev-parse', 'HEAD'));
        $project->write('told.php', content: "<?php\n// mine\nother();\n");
        $on = static fn (string $path): Thread => new Thread($path, new Anchor($path, 2), [new Comment('a', 'b')]);
        $review = static fn (string $head): Review => new Review(SourceKind::GitHub, '42', 'Theirs', [$on('a.php'), $on('told.php'), $on('gone.php'), $on('logo.png')], baseSha: $base, headSha: $head);

        [$changeset] = $this->load($this->loader($project), review: $review($head));
        $this->assertSame(['logo.png' => [], 'told.php' => ['<?php', 'reviewed();']], $changeset?->texts);
        \assert(null !== $changeset, description: 'just read');
        $files = ThreadContext::files($project->dir, $changeset, [$on('told.php'), $on('gone.php')]);
        $this->assertSame(['<?php', 'reviewed();'], \array_map(static fn (DiffLine $line): string => $line->text, $files[0]->diff->hunks[0]->lines));
        $this->assertSame([], $files[1]->diff->hunks);

        // With the commit out of reach there are no lines, rather than wrong ones.
        [$missing] = $this->load($this->loader($project), review: $review(\str_repeat('1', times: 40)));
        \assert(null !== $missing, description: 'its conversations are still shown');
        $this->assertSame([], ThreadContext::files($project->dir, $missing, [$on('told.php')])[0]->diff->hunks);
    }

    public function testALineIsFollowedToTheFileOnDisk(): void
    {
        $project = $this->repository();
        $project->commitAll('first');
        $loader = $this->loader($project);
        [$commit] = $this->load($loader, new Target(TargetKind::Commit, 'HEAD'));
        $project->write('a.php', content: "<?php\n// added\n1;\n");
        [$local] = $this->load($loader);
        $now = function (?Changeset $changeset, string $path) use ($loader): ?int {
            \assert(null !== $changeset, description: 'just read');
            $line = null;
            $loader->lineNow($changeset, $path, 2, static function (int $there) use (&$line): void {
                $line = $there;
            });
            $this->await(static function () use (&$line): bool {
                return null !== $line;
            }, what: 'the line');

            return $line;
        };

        $this->assertSame(3, $now($commit, path: 'a.php'));
        $this->assertSame(2, $now($local, path: 'a.php'), 'it is the file on disk');
        $this->assertSame(2, $now($commit, path: 'nowhere.php'), 'git cannot say');
    }

    public function testAnOvertakenAnswerIsDropped(): void
    {
        $project = $this->repository();
        $project->commitAll('first');
        $loader = $this->loader($project);
        $answers = [];
        $loader->load(new Target(TargetKind::Commit, 'HEAD'), null, static function () use (&$answers): void {
            $answers[] = 'overtaken';
        });
        $loader->load(new Target(TargetKind::Branch, 'HEAD'), null, static function () use (&$answers): void {
            $answers[] = 'forgotten';
        });
        $loader->forget();
        $loader->load(new Target(TargetKind::Commit, 'HEAD'), null, static function () use (&$answers): void {
            $answers[] = 'kept';
        });
        $this->await(static function () use (&$answers): bool {
            return [] !== $answers;
        }, what: 'the last answer');
        $this->pump(0.2);

        $this->assertSame(['kept'], $answers);
    }

    /** A number nobody answers to is not shown as something else. */
    public function testAPullRequestThatWasNotFoundIsNotReplacedByTheLocalChanges(): void
    {
        $project = $this->repository();
        $project->commitAll('first');
        $project->write('a.php', content: "<?php\n2;\n");

        $this->assertSame([null, 'Pull or merge request 42 could not be read'], $this->load($this->loader($project), new Target(TargetKind::Pull, '42')));
    }

    /** Commits that came and still make no range — two histories with nothing in common — are not fetched at every refresh. */
    public function testCommitsThatShareNoHistoryAreFetchedOnce(): void
    {
        $origin = $this->repository();
        $origin->commitAll('base');
        $base = \trim($origin->git('rev-parse', 'HEAD'));
        $clone = new TempProject();
        $clone->git('clone', '-q', $origin->dir, '.');
        $origin->git('checkout', '-q', '--orphan', 'other');
        $origin->commitAll('unrelated');
        $head = \trim($origin->git('rev-parse', 'HEAD'));
        $review = new Review(SourceKind::GitHub, '42', 'Theirs', baseSha: $base, headSha: $head, remote: 'origin');
        $loader = $this->loader($clone);

        foreach (['asked', 'and not again'] as $time) {
            $this->assertSame('git could not read '.$base.'...'.$head, $this->load($loader, review: $review)[1], $time);
            $this->assertSame(1, $this->arrived, $time);
        }
    }

    /** A refresh while the commits are on their way waits for them, and does not call them missing. */
    public function testARefreshDuringTheFetchWaitsForIt(): void
    {
        $origin = $this->repository();
        $origin->commitAll('base');
        $base = \trim($origin->git('rev-parse', 'HEAD'));
        $clone = new TempProject();
        $clone->git('clone', '-q', $origin->dir, '.');
        $origin->write('b.php', content: "<?php\n");
        $origin->commitAll('head');
        $review = new Review(SourceKind::GitHub, '42', 'Theirs', baseSha: $base, headSha: \trim($origin->git('rev-parse', 'HEAD')), remote: 'origin');
        // The fetch stands still until it is let go.
        $gate = new TempProject([
            'upload-pack' => "#!/bin/sh\ntouch \"\$(dirname \"\$0\")/asked-\$\$\"\nwhile [ ! -e \"\$(dirname \"\$0\")/go\" ]; do sleep 0.05; done\nexec git-upload-pack \"\$@\"\n",
        ]);
        \chmod($gate->path('upload-pack'), permissions: 0o755);
        $clone->git('config', 'remote.origin.uploadpack', $gate->path('upload-pack'));
        $loader = $this->loader($clone);
        $asked = static fn (): int => \count((array) \glob($gate->path('asked-*')));

        $first = [];
        $loader->load(new Target(), $review, static function (?Changeset $changeset) use (&$first): void {
            $first[] = $changeset;
        });
        $this->await(static fn (): bool => 1 === $asked(), what: 'the fetch to start');
        $second = [];
        $loader->load(new Target(), $review, static function (?Changeset $changeset, ?string $error) use (&$second): void {
            $second[] = [self::files($changeset), $error];
        });
        $this->await(static function () use ($loader): bool {
            $fetching = Probe::get($loader, property: 'fetching');

            return 2 === \count((array) \array_first(\is_array($fetching) ? $fetching : []));
        }, what: 'the second to wait with the first');
        $this->assertSame([], $second, 'nothing said yet');
        \touch($gate->path('go'));
        $this->await(static function () use (&$second): bool {
            return [] !== $second;
        }, what: 'the files');

        $this->assertSame([[['A b.php'], null]], $second);
        $this->assertSame([], $first, 'overtaken');
        $this->assertSame([1, 1], [$asked(), $this->arrived], 'one fetch for both');
    }

    /** Asked for by name they are what is shown, whatever review there is — and on a clean tree nothing is. */
    public function testTheLocalChangesAskedForAreNeverSomethingElse(): void
    {
        $project = $this->repository();
        $project->commitAll('first');
        $loader = $this->loader($project);
        $target = new Target(TargetKind::Local);
        $this->assertTrue($target->isRange());

        [$clean, $error] = $this->load($loader, $target);
        $this->assertSame([[], true, null], [$clean?->files, $clean?->live, $error]);

        $project->write('a.php', content: "<?php\n2;\n");
        [$local] = $this->load($loader, $target, new Review(SourceKind::GitHub, '12', 'Tidy', baseSha: 'a', headSha: 'b'));
        $this->assertSame([['M a.php'], 'local'], [self::files($local), $local?->key]);
    }
}
