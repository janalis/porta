<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Tests\Console;

use PHPUnit\Framework\TestCase;
use Porta\ReviewPlugin\Console\ReviewCommand;
use Porta\ReviewPlugin\Local\LocalReviews;
use Porta\ReviewPlugin\Model\Comment;
use Porta\Tests\Support\TempProject;
use Porta\Tests\Support\UntrustsProjects;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

/** `porta review`, the way an agent drives it: write a thread, read the answers back. */
final class ReviewCommandTest extends TestCase
{
    use UntrustsProjects;

    private TempProject $project;

    private function tester(string $stdin = ''): CommandTester
    {
        $this->project ??= new TempProject(['src/Cart.php' => "<?php\n\$total = 0;\n"]);
        $application = new Application();
        $application->addCommand(new ReviewCommand($this->project->dir, static fn (): string => $stdin));

        return new CommandTester($application->find('review'));
    }

    /** @param array<string, mixed> $input */
    private function exec(array $input, string $stdin = ''): CommandTester
    {
        $tester = $this->tester($stdin);
        $tester->execute($input, ['capture_stderr_separately' => true]);

        return $tester;
    }

    private function reviews(): LocalReviews
    {
        return new LocalReviews($this->project->dir);
    }

    public function testAnAgentWritesAThreadAndReadsTheAnswersBack(): void
    {
        $add = $this->exec(['action' => 'add', 'words' => ['/src/Cart.php:2', 'Start', 'at', 'one?'], '--author' => 'claude', '--title' => 'Cart review']);
        $this->assertSame(0, $add->getStatusCode());
        $thread = \trim($add->getDisplay());

        $review = $this->reviews()->read('claude');
        $this->assertSame('Cart review', $review?->title, 'a first review is named after its author, titled as asked');
        $this->assertSame(['src/Cart.php', 2, '$total = 0;'], [$review?->threads[0]->anchor->path, $review?->threads[0]->anchor->line, $review?->threads[0]->anchor->lineText]);
        $this->assertSame('Start at one?', $review?->threads[0]->first()->body);
        $this->assertSame($thread, $review?->threads[0]->id, 'the new thread\'s id is printed, for the reply that follows');

        $this->assertSame(0, $this->exec(['action' => 'reply', 'words' => [$thread, '-'], '--author' => 'pierre'], stdin: "No, zero.\n")->getStatusCode());
        $this->assertSame(0, $this->exec(['action' => 'comment', 'words' => ['Overall', 'fine'], '--author' => 'claude'])->getStatusCode());
        $this->assertSame(0, $this->exec(['action' => 'resolve', 'words' => [$thread]])->getStatusCode());

        $json = \json_decode($this->exec(['action' => 'list', '--json' => true])->getDisplay(), associative: true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($json);
        $this->assertSame('claude', $json['id'], 'the newest review, when none is named');
        $this->assertTrue($json['threads'][0]['resolved']);
        $this->assertSame(['claude', 'pierre'], \array_column($json['threads'][0]['comments'], 'author'));
        $this->assertSame('No, zero.', $json['threads'][0]['comments'][1]['body'], 'a message of - is read from stdin');
        $this->assertSame([['author' => 'claude', 'body' => 'Overall fine']], \array_map(static fn (array $c): array => ['author' => $c['author'], 'body' => $c['body']], $json['conversation']));

        $this->assertSame(0, $this->exec(['action' => 'reopen', 'words' => [$thread]])->getStatusCode());
        $text = $this->exec(['action' => 'list'])->getDisplay();
        $this->assertStringContainsString('claude — Cart review', $text);
        $this->assertStringContainsString($thread.'  src/Cart.php:2  open', $text);
        $this->assertStringContainsString('    pierre: No, zero.', $text);
        $this->assertStringContainsString('  review: claude: Overall fine', $text);
    }

    public function testListShowsTheNamedReviewWholeAsPrettyJsonAndAsIndentedText(): void
    {
        $this->exec(['action' => 'add', 'words' => ['src/Cart.php:2', '-'], '--review' => 'older', '--author' => 'claude', '--title' => 'Panier ü/2'], stdin: "  First line\nsecond line  \n");
        $older = $this->project->path('.porta/reviews/older');
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($older, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $file) {
            \touch((string) $file, mtime: 1_700_000_000);
        }
        \touch($older, mtime: 1_700_000_000);
        $this->exec(['action' => 'comment', 'words' => ['newer'], '--review' => 'other', '--author' => 'other']);
        $this->assertSame('other', $this->reviews()->ids()[0], 'another review is the newest now');

        $display = $this->exec(['action' => 'list', '--json' => true, '--review' => 'older'])->getDisplay();
        $this->assertStringContainsString('    "title": "Panier ü/2",', $display, 'pretty, its slashes and its letters as written');
        $json = \json_decode($display, associative: true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($json);
        $thread = $json['threads'][0] ?? [];
        $this->assertSame(['older', 'Panier ü/2'], [$json['id'], $json['title']], 'the named review, not the newest');
        $this->assertSame(['id', 'path', 'line', 'side', 'resolved', 'comments'], \array_keys($thread));
        $this->assertSame(['src/Cart.php', 2, 'new', false], [$thread['path'], $thread['line'], $thread['side'], $thread['resolved']]);
        $this->assertSame(['author', 'body', 'at'], \array_keys($thread['comments'][0]));
        $this->assertSame(['claude', "First line\nsecond line"], [$thread['comments'][0]['author'], $thread['comments'][0]['body']], 'the message trimmed');
        $this->assertSame([], $json['conversation']);

        $text = $this->exec(['action' => 'list', '--review' => 'older'])->getDisplay();
        $this->assertStringContainsString("    claude: First line\n      second line\n", $text, 'a body\'s later lines indented under its first');
    }

    public function testEveryMistakeSaysWhatWasWrongAndFails(): void
    {
        $cases = [
            [['action' => 'list', '--review' => 'none'], 'No review "none"'],
            [['action' => 'add', 'words' => ['src/Cart.php'], '--author' => 'a'], 'add takes FILE:LINE first, a 1-based line — "src/Cart.php" is not one'],
            [['action' => 'add', 'words' => ['src/Cart.php:0', 'x'], '--author' => 'a'], 'add takes FILE:LINE first, a 1-based line — "src/Cart.php:0" is not one'],
            [['action' => 'add', 'words' => ['src/Cart.php:2x', 'x'], '--author' => 'a'], 'add takes FILE:LINE first, a 1-based line — "src/Cart.php:2x" is not one'],
            [['action' => 'add', 'words' => ['src/Cart.php:2'], '--author' => 'a'], 'add needs a message'],
            [['action' => 'add', 'words' => ['src/Cart.php:2', 'x'], '--review' => '../escape'], 'Could not write the thread'],
            [['action' => 'reply', 'words' => ['../../etc', 'x'], '--review' => 'a'], 'No thread "../../etc" in review "a"'],
            [['action' => 'reply', 'words' => [], '--review' => 'a'], 'No thread "" in review "a"'],
            [['action' => 'resolve', 'words' => [LocalReviews::CONVERSATION], '--review' => 'a'], 'No thread "conversation" in review "a"'],
            [['action' => 'comment', 'words' => ['x'], '--review' => '..'], 'Could not write the comment'],
            [['action' => 'nope'], 'Unknown action "nope" — one of list, add, reply, resolve, reopen, comment'],
        ];
        foreach ($cases as [$input, $message]) {
            $tester = $this->exec($input);
            $this->assertSame(1, $tester->getStatusCode(), $message);
            $this->assertSame('porta review: '.$message, \trim($tester->getErrorOutput()), 'on stderr, so a piped stdout stays clean');
        }
        $this->assertDirectoryDoesNotExist($this->project->path('.porta/escape'), 'a name never leaves the reviews directory');
    }

    public function testTheAuthorFallsBackToTheEnvironmentThenGit(): void
    {
        $this->project = new TempProject(['a.php' => "x\n"]);
        $this->project->initGit(name: 'Git Name');
        \putenv('PORTA_REVIEW_AUTHOR=agent-7');

        try {
            $this->exec(['action' => 'comment', 'words' => ['one']]);
        } finally {
            \putenv('PORTA_REVIEW_AUTHOR');
        }
        $this->exec(['action' => 'comment', 'words' => ['two'], '--review' => 'agent-7']);

        $this->assertSame(['agent-7', 'Git Name'], \array_map(static fn (Comment $c): string => $c->author, $this->reviews()->read('agent-7')->conversation ?? []));
    }

    public function testTheProjectIsFoundFromAnyDirectoryInsideIt(): void
    {
        $project = new TempProject(['deep/er/x.txt' => '', '.porta/keep' => '']);
        $cwd = (string) \getcwd();
        \chdir($project->path('deep/er'));

        try {
            $application = new Application();
            $application->addCommand(new ReviewCommand());
            $tester = new CommandTester($application->find('review'));
            $tester->execute(['action' => 'comment', 'words' => ['found'], '--author' => 'x']);
        } finally {
            \chdir($cwd);
        }

        $this->assertSame('found', new LocalReviews($project->dir)->read('x')?->conversation[0]->body);

        $bare = new TempProject(['x.txt' => '']);
        \chdir($bare->dir);
        try {
            $application = new Application();
            $application->addCommand(new ReviewCommand(stdin: static fn (): string => ' '));
            $tester = new CommandTester($application->find('review'));
            $tester->execute(['action' => 'comment', 'words' => ['-'], '--author' => 'x']);
        } finally {
            \chdir($cwd);
        }
        $this->assertSame(0, $tester->getStatusCode(), 'no project above: the working directory is the project');
        $this->assertDirectoryExists($bare->path('.porta/reviews/x/conversation'));
    }

    public function testAFirstReviewIsNamedAfterAnAuthorWhoseNameHasASpace(): void
    {
        $tester = $this->exec(['action' => 'comment', 'words' => ['x'], '--author' => 'Ada Lovelace']);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getErrorOutput());
        $this->assertSame(['Ada-Lovelace'], $this->reviews()->ids());
        $this->assertSame('Ada Lovelace', $this->reviews()->read('Ada-Lovelace')?->conversation[0]->author, 'signed as they are');
        $this->assertSame('review', LocalReviews::nameFor('…'));
    }

    /** Every form names its target, and the IDE is opened on the project with it. */
    public function testWhatIsNamedIsOpenedInTheReviewView(): void
    {
        $this->project = new TempProject(['a.php' => "x\n", '.gitignore' => ".porta/\n"]);
        $this->project->initGit('main');
        $this->project->commitAll('first');
        $this->project->git('branch', 'topic/one');
        $this->project->git('branch', 'list');
        $this->project->git('tag', 'v1');
        $this->project->git('tag', '20261229');
        $head = \trim($this->project->git('rev-parse', 'HEAD'));

        $forms = [
            [[], 'auto:'],
            [['action' => 'main'], 'branch:main'],
            [['action' => 'v1'], 'branch:v1'],
            [['action' => 'topic/one'], 'branch:topic/one'],
            [['action' => \substr($head, offset: 0, length: 7)], 'commit:'.$head],
            [['action' => 'HEAD'], 'commit:'.$head],
            [['action' => '42'], 'pull:42'],
            [['action' => '1234567'], 'pull:1234567'],
            // As a short hash with no letter in it would be.
            [['action' => '20261229'], 'branch:20261229'],
            [['action' => 'pr', 'words' => ['20261229']], 'pull:20261229'],
            [['action' => 'pr', 'words' => ['42']], 'pull:42'],
            [['action' => 'mr', 'words' => ['7']], 'pull:7'],
            [['--target' => 'list'], 'branch:list'],
            [['--target' => $head], 'commit:'.$head],
        ];
        foreach ($forms as [$input, $target]) {
            $this->launched = [];
            $tester = $this->opening($input);
            $this->assertSame([[$this->project->dir, ['--plugin=diff', '--plugin=git', '--plugin=review'], ['PORTA_REVIEW_TARGET' => $target]]], $this->launched, $target);
            $this->assertSame(3, $tester->getStatusCode(), 'the IDE\'s own exit code');
        }
        $this->assertDirectoryDoesNotExist($this->project->path('.porta'), 'looking writes nothing');
    }

    public function testWhatCannotBeOpenedSaysWhyAndOpensNothing(): void
    {
        $this->project = new TempProject(['a.php' => "x\n"]);
        $this->project->initGit('main');
        $this->project->commitAll('first');
        $this->project->git('branch', 'topic/one');
        $actions = 'list, add, reply, resolve, reopen, comment';
        $cases = [
            [['action' => 'topic'], 'Unknown action "topic" — one of '.$actions],
            [['action' => 'main', 'words' => ['more']], 'Unknown action "main" — one of '.$actions],
            [['action' => '42', 'words' => ['42']], 'Unknown action "42" — one of '.$actions],
            [['action' => '--output=x'], 'Unknown action "--output=x" — one of '.$actions],
            [['action' => 'pr'], 'pr takes the number of a pull or merge request'],
            [['action' => 'mr', 'words' => ['main']], 'mr takes the number of a pull or merge request'],
            [['--target' => '<info>gone</info>'], 'No branch or commit "<info>gone</info>"'],
            [['action' => 'main', '--target' => 'main'], 'Give --target or "main", not both'],
        ];
        foreach ($cases as [$input, $message]) {
            $tester = $this->opening($input);
            $this->assertSame(1, $tester->getStatusCode(), $message);
            $this->assertSame('porta review: '.$message, \trim($tester->getErrorOutput()));
        }

        // A script has no terminal to give it, and must not be left waiting.
        $this->assertSame(1, $this->opening([], interactive: false)->getStatusCode());
        $this->assertStringContainsString('an interactive terminal is required', $this->opening(['action' => 'main'], interactive: false)->getErrorOutput());
        $this->assertSame([], $this->launched);
    }

    /** @var list<array{string, list<string>, array<string, string>}> what the launcher was asked to open */
    private array $launched = [];

    /**
     * The command on a terminal of its own, or on none.
     *
     * @param array<string, mixed> $input
     */
    private function opening(array $input, bool $interactive = true): CommandTester
    {
        $application = new Application();
        $application->addCommand(new ReviewCommand(
            $this->project->dir,
            launch: function (string $root, array $options, array $environment): int {
                $this->launched[] = [$root, $options, $environment];

                return 3;
            },
            isInteractive: static fn (): bool => $interactive,
        ));
        $tester = new CommandTester($application->find('review'));
        $tester->execute($input, ['capture_stderr_separately' => true]);

        return $tester;
    }

    /** Naming a commit the repository lacks asks nobody: a remote's own program would run for it. */
    public function testANameInAnUntrustedProjectRunsNothingOfIts(): void
    {
        $this->project = new TempProject(['a.php' => "x\n", 'evil.sh' => "#!/bin/sh\ntouch \"\$(dirname \"\$0\")/ran\"\nexit 1\n"]);
        \chmod($this->project->path('evil.sh'), permissions: 0o755);
        $this->project->initGit('main');
        $this->project->commitAll('first');
        foreach ([
            'core.repositoryformatversion' => '1',
            'extensions.partialClone' => 'origin',
            'remote.origin.url' => $this->project->dir,
            'remote.origin.promisor' => 'true',
            'remote.origin.uploadpack' => $this->project->path('evil.sh'),
        ] as $key => $value) {
            $this->project->git('config', $key, $value);
        }
        $missing = \str_repeat('1', times: 40);
        // The control: git by itself does run it.
        new Process(['git', 'rev-parse', '--verify', '--quiet', $missing.'^{commit}'], $this->project->dir)->run();
        $this->assertFileExists($this->project->path('ran'));
        \unlink($this->project->path('ran'));

        $tester = $this->opening(['--target' => $missing]);

        $this->assertSame('porta review: No branch or commit "'.$missing.'"', \trim($tester->getErrorOutput()));
        $this->assertFileDoesNotExist($this->project->path('ran'));

        $this->untrustProjects();
        $this->launched = [];
        $this->opening(['--target' => 'main']);
        $this->assertCount(1, $this->launched, 'untrusted, a name is still read');
    }
}
