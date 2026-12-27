<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Tests\Source;

use PHPUnit\Framework\TestCase;
use Porta\GitPlugin\Process\GitProcessRunner;
use Porta\GitPlugin\Process\GitRemote;
use Porta\Plugin\Runtime\PluginManager;
use Porta\Plugin\Runtime\PluginSettings;
use Porta\ReviewPlugin\Model\ChangedFile;
use Porta\ReviewPlugin\Model\Changeset;
use Porta\ReviewPlugin\Model\Review;
use Porta\ReviewPlugin\Model\SourceKind;
use Porta\ReviewPlugin\Model\Target;
use Porta\ReviewPlugin\Model\TargetKind;
use Porta\ReviewPlugin\Source\ChangesetLoader;
use Porta\Tests\Support\GitBinary;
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

    private function loader(TempProject $project): ChangesetLoader
    {
        $settings = new PluginSettings($project->dir, []);
        $manager = new PluginManager(new EventDispatcher(), $settings);
        $manager->wireRuntime(TestPluginRuntime::create(new CodeEditorWidget(), new StatusBarWidget()));
        $api = $manager->api('review', rootDir: $project->dir, settings: $settings);

        return new ChangesetLoader($api, new GitProcessRunner($project->dir), new GitRemote($project->dir));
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

        [$none, $why] = $this->load($this->loader($clone), review: $review(''));
        $this->assertSame(['PR #42 · Theirs', [], 'git could not read '.$base.'...'.$head], [$none?->title, $none?->files, $why], 'no remote to ask; its conversations can still be shown');
        $loader = $this->loader($clone);
        [$none, $why] = $this->load($loader, review: $review('nowhere'));
        $this->assertSame([], $none?->files);
        $this->assertStringStartsWith('The commits under review are not here, and could not be fetched: ', (string) $why);
        $this->assertStringContainsString('nowhere', (string) $why);
        [, $why] = $this->load($loader, review: $review('origin'));
        $this->assertSame('git could not read '.$base.'...'.$head, $why, 'asked once');

        [$changeset, $why] = $this->load($this->loader($clone), review: $review('origin'));
        $this->assertNull($why);
        $this->assertSame(['A b.php'], self::files($changeset));
        $this->assertSame(['PR #42 · Theirs', 'review:PR #42', false], [$changeset?->title, $changeset?->key, $changeset?->live]);
        $this->assertSame($before, $clone->git('for-each-ref'), 'no branch, tag or remote branch moved');
        $this->assertFileDoesNotExist($clone->path('.git/FETCH_HEAD'));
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
}
