<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Tests\Source;

use PHPUnit\Framework\TestCase;
use Porta\GitPlugin\Process\GitProcessRunner;
use Porta\GitPlugin\Process\ProcessLane;
use Porta\ReviewPlugin\Forge\GitHubSource;
use Porta\ReviewPlugin\Forge\GitLabSource;
use Porta\ReviewPlugin\Local\LocalReviews;
use Porta\ReviewPlugin\Local\LocalSource;
use Porta\ReviewPlugin\Model\Anchor;
use Porta\ReviewPlugin\Model\Review;
use Porta\ReviewPlugin\Source\ReviewSource;
use Porta\ReviewPlugin\Source\Sources;
use Porta\ReviewPlugin\Tests\Support\FakeForge;
use Porta\ReviewPlugin\Tests\Support\UsesFakeForge;
use Porta\Tests\Support\GitBinary;
use Porta\Tests\Support\PreservesPath;
use Porta\Tests\Support\PumpsLoop;
use Porta\Tests\Support\TempProject;

/** Which source a branch's review comes from, decided from the settings, the disk and the remote. */
final class SourcesTest extends TestCase
{
    use GitBinary;
    use PreservesPath;
    use PumpsLoop;
    use UsesFakeForge;

    private TempProject $project;

    /** @var array<string, string> */
    private array $settings = ['provider' => 'auto', 'hosts' => '', 'ghBinary' => '', 'glabBinary' => ''];

    private function sources(string $remote = '', array $files = []): Sources
    {
        $this->skipWithoutGit();
        $this->project = new TempProject(['README' => "x\n", ...$files]);
        $this->project->initGit('feature/tidy');
        $this->project->commitAll('init'); // an unborn HEAD names no branch
        if ('' !== $remote) {
            $this->project->git('remote', 'add', 'origin', $remote);
        }
        $root = $this->project->dir;

        return new Sources(
            $root,
            new GitProcessRunner($root),
            new ProcessLane(),
            new LocalReviews($root),
            fn (string $key): string => $this->settings[$key] ?? '',
            static fn (): string => 'me',
            static fn (string $name): ?string => 'gh' === $name ? '/usr/local/bin/gh-on-path' : null,
        );
    }

    private function resolve(Sources $sources): ?ReviewSource
    {
        $done = false;
        $found = null;
        $sources->resolve(static function (?ReviewSource $source) use (&$done, &$found): void {
            $done = true;
            $found = $source;
        });
        $this->await(static function () use (&$done): bool {
            return $done;
        }, what: 'the source');

        return $found;
    }

    public function testAutoPrefersALocalReviewThenTheRemotesForge(): void
    {
        $local = ['.porta/reviews/r/t/thread.json' => '{"path":"a","line":1}', '.porta/reviews/r/t/1--a.md' => 'x'];

        $this->assertInstanceOf(LocalSource::class, $this->resolve($this->sources('git@github.com:acme/app.git', $local)));

        $sources = $this->sources('git@github.com:acme/app.git', $local);
        $sources->picked = '';
        $this->assertInstanceOf(GitHubSource::class, $this->resolve($sources), 'the user picked the forge over it');

        $this->assertInstanceOf(GitHubSource::class, $this->resolve($this->sources('https://github.com/acme/app.git')));
        $this->assertInstanceOf(GitLabSource::class, $this->resolve($this->sources('git@gitlab.com:g/app.git')));
        $this->assertNull($this->resolve($this->sources('git@gitlab.example.org:g/app.git')), 'a host that merely says gitlab gets no token');
        $this->assertNull($this->resolve($this->sources('git@git.corp.com:g/app.git')), 'a host nobody named');
        $this->assertNull($this->resolve($this->sources()), 'no remote at all');
    }

    /** By which a review that fails to load is told from another one's. */
    public function testEachSourceNamesTheReviewItReads(): void
    {
        foreach (['gitlab gitlab.com' => 'gitlab.com', 'github github.com' => 'github.com'] as $named => $host) {
            $sources = $this->sources('git@'.$host.':g/app.git');
            $this->assertStringStartsWith($named.' g/app ', (string) $this->resolve($sources)?->key());
            $sources->pull = 42;
            $this->assertSame($named.' g/app #42', $this->resolve($sources)?->key());
        }
        $this->settings['provider'] = 'local';
        $this->assertSame('local', $this->resolve($this->sources())?->key());
    }

    public function testSelfHostedForgesAreNamedAndAProviderPinsOne(): void
    {
        $this->settings['hosts'] = ' ghe.corp.com = GitHub , =x, git.corp.com=gitlab';
        $this->assertInstanceOf(GitLabSource::class, $this->resolve($this->sources('git@git.corp.com:g/app.git')));
        $this->assertInstanceOf(GitHubSource::class, $this->resolve($this->sources('git@ghe.corp.com:g/app.git')));

        $this->settings['provider'] = 'gitlab';
        $this->assertInstanceOf(GitLabSource::class, $this->resolve($this->sources('git@github.com:g/app.git')));
        $this->assertNull($this->resolve($this->sources('git@evil.tld:g/app.git')), 'a pin picks the forge, not the host: no token to one nobody named');
        $this->settings['provider'] = 'github';
        $this->assertNull($this->resolve($this->sources('git@evil.tld:g/app.git')), 'GH_ENTERPRISE_TOKEN neither');
        $this->settings['provider'] = 'local';
        $this->assertInstanceOf(LocalSource::class, $this->resolve($this->sources('git@github.com:g/app.git')), 'even with nothing on disk yet');
    }

    public function testTheTransportsAskTheConfiguredCliElseThePathOneAndTheRightApi(): void
    {
        $forge = new FakeForge();
        $this->settings['ghBinary'] = FakeForge::SCRIPT;
        $this->settings['glabBinary'] = FakeForge::SCRIPT;
        $empty = ['data' => ['repository' => ['pullRequests' => ['nodes' => []]]]];
        $forge->answerJson($empty)->answerJson($empty)->answerJson([]);

        foreach (['git@github.com:a/b.git', 'git@ghe.corp.com:a/b.git'] as $remote) {
            $this->settings['hosts'] = 'ghe.corp.com=github';
            $source = $this->resolve($this->sources($remote));
            \assert(null !== $source, description: 'loaded');
            $done = false;
            $source->load(static function (?Review $r) use (&$done): void {
                $done = true;
            });
            $this->await(static function () use (&$done): bool {
                return $done;
            });
        }
        $gitlab = $this->resolve($this->sources('git@gitlab.com:a/b.git'));
        \assert(null !== $gitlab, description: 'loaded');
        $done = false;
        $gitlab->load(static function () use (&$done): void {
            $done = true;
        });
        $this->await(static function () use (&$done): bool {
            return $done;
        });

        $hosts = \array_map(static fn (array $c): string => $c['argv'][5], $forge->calls());
        $this->assertSame(['github.com', 'ghe.corp.com', 'gitlab.com'], $hosts, 'each forge asked on its own host');
    }

    /** `gh` and `glab` refuse a port in `--hostname`; and an SSH remote has its own, or none. */
    public function testAForgeNamedWithItsPortIsAskedOnIt(): void
    {
        $forge = new FakeForge();
        $bin = $forge->dir->path('bin');
        \mkdir($bin);
        \symlink(FakeForge::SCRIPT, $bin.'/curl');
        \putenv('PATH='.$bin.':'.\PORTA_TEST_PRISTINE_PATH);
        \putenv('GITLAB_TOKEN=gl-token');
        $forge->answerJson([])->answerJson([])->answerJson([])->answerJson([])->answerJson([]);
        $this->settings['hosts'] = 'git.corp.com:8443=gitlab, git.corp.com:9443=gitlab, ghe.corp.com:8443=github';
        $this->settings['ghBinary'] = FakeForge::SCRIPT;
        $ask = function (string $remote, string $glab): void {
            $this->settings['glabBinary'] = $glab;
            $done = false;
            $this->resolve($this->sources($remote))?->load(static function () use (&$done): void {
                $done = true;
            });
            $this->await(static function () use (&$done): bool {
                return $done;
            }, what: 'the answer');
        };

        try {
            $ask('https://git.corp.com:8443/g/app.git', FakeForge::SCRIPT);
            $ask('ssh://git@git.corp.com:2222/g/app.git', FakeForge::SCRIPT);
            $ask('git@git.corp.com:g/app.git', glab: '');
            $ask('git@ghe.corp.com:g/app.git', glab: '');
            $ask('https://git.corp.com:9443/g/app.git', FakeForge::SCRIPT);
        } finally {
            \putenv('GITLAB_TOKEN');
        }

        $calls = $forge->calls();
        foreach ([0 => 'git.corp.com:8443', 1 => 'git.corp.com:8443', 3 => 'ghe.corp.com:8443', 4 => 'git.corp.com:9443'] as $i => $host) {
            $this->assertSame($host.' '.$host, $calls[$i]['host']);
            $this->assertNotContains('--hostname', $calls[$i]['argv']);
        }
        $this->assertStringContainsString('url = "https://git.corp.com:8443/api/v4/projects/', $calls[2]['stdin']);
        $this->assertNull($this->resolve($this->sources('git@git.corp.com.evil.tld:g/app.git')), 'a longer name is another host');
    }

    /** Each by its key, which names the server that is asked. */
    public function testOfForgesOnOneHostTheRemoteSaysWhichWhenItCan(): void
    {
        $asked = fn (string $remote): ?string => \explode(' ', (string) $this->resolve($this->sources($remote))?->key())[1] ?? null;
        $ssh = 'ssh://git@git.corp.com:2222/g/app.git';
        $this->settings['hosts'] = 'git.corp.com:8443=gitlab, git.corp.com:9443=gitlab';
        $this->assertSame('git.corp.com:9443', $asked('https://git.corp.com:9443/g/app.git'));
        $this->assertNull($asked('https://git.corp.com/g/app.git'), 'a server nobody named');
        $this->assertNull($asked('https://git.corp.com:7443/g/app.git'), 'nor this one');
        $this->assertSame('git.corp.com:8443', $asked($ssh), 'the first, which an SSH remote cannot tell from the other');

        $this->settings['hosts'] .= ', git.corp.com:443=github';
        $this->assertSame('git.corp.com', $asked('https://git.corp.com:443/g/app.git'), 'the usual port is none');
        $this->assertSame('git.corp.com', $asked($ssh), 'the one on the usual port');
        $this->assertSame('git.corp.com', $asked('https://git.corp.com:7443/g/app.git'), 'named without a port: whatever the remote says');
    }

    public function testWithNoCliTheTokenAndTheApiUrlFollowTheHost(): void
    {
        $forge = new FakeForge();
        $bin = $forge->dir->path('bin');
        \mkdir($bin);
        \symlink(FakeForge::SCRIPT, $bin.'/curl');
        \putenv('PATH='.$bin.':'.\PORTA_TEST_PRISTINE_PATH);
        \putenv('GH_TOKEN=gh-token');
        \putenv('GH_ENTERPRISE_TOKEN=ghe-token');
        \putenv('GITLAB_TOKEN=gl-token');
        // github.com's load; the enterprise load, which finds a pull request, then a comment on it; GitLab's load.
        $forge->answerJson([])->answerFixture('github-pull-request.json')->answerJson([])->answerJson([]);
        $this->settings['hosts'] = 'ghe.corp.com=github';

        try {
            foreach (['git@github.com:a/b.git', 'git@ghe.corp.com:a/b.git', 'git@gitlab.com:a/b.git'] as $remote) {
                // Built for the project it sets up, with $remote as origin; these
                // Sources are the ones without `gh`.
                $this->sources($remote);
                $sources = new Sources(
                    $this->project->dir,
                    new GitProcessRunner($this->project->dir),
                    new ProcessLane(),
                    new LocalReviews($this->project->dir),
                    fn (string $key): string => $this->settings[$key] ?? '',
                    static fn (): string => 'me',
                    static fn (): ?string => null,
                );
                $source = $this->resolve($sources);
                \assert(null !== $source, description: 'loaded');
                $done = false;
                $review = null;
                $source->load(static function (?Review $r) use (&$done, &$review): void {
                    $done = true;
                    $review = $r;
                });
                $this->await(static function () use (&$done): bool {
                    return $done;
                });
                if ($review instanceof Review) {
                    // A comment is the REST API's, not GraphQL's: on an enterprise host, under /api/v3/.
                    $done = false;
                    $source->comment($review, new Anchor('src/A.php', 9), body: 'Why?', onDone: static function () use (&$done): void {
                        $done = true;
                    });
                    $this->await(static function () use (&$done): bool {
                        return $done;
                    });
                }
            }
        } finally {
            \putenv('GH_TOKEN');
            \putenv('GH_ENTERPRISE_TOKEN');
            \putenv('GITLAB_TOKEN');
        }

        $configs = \array_map(static fn (array $c): string => $c['stdin'], $forge->calls());
        $this->assertStringContainsString('url = "https://api.github.com/graphql"', $configs[0]);
        $this->assertStringContainsString('Authorization: Bearer gh-token', $configs[0]);
        $this->assertStringContainsString('url = "https://ghe.corp.com/api/graphql"', $configs[1]);
        $this->assertStringContainsString('Authorization: Bearer ghe-token', $configs[1]);
        $this->assertStringContainsString('url = "https://ghe.corp.com/api/v3/repos/a/b/pulls/12/comments"', $configs[2]);
        $this->assertStringContainsString('Authorization: Bearer ghe-token', $configs[2]);
        $this->assertStringContainsString('url = "https://gitlab.com/api/v4/projects/a%2Fb/merge_requests', $configs[3]);
        $this->assertStringContainsString('PRIVATE-TOKEN: gl-token', $configs[3]);
    }

    public function testAReviewPickedByNameOrAskedForByNumberWinsOverTheProvider(): void
    {
        $local = ['.porta/reviews/r/t/thread.json' => '{"path":"a","line":1}', '.porta/reviews/r/t/1--a.md' => 'x'];
        $this->settings['provider'] = 'github';

        $sources = $this->sources('git@github.com:acme/app.git', $local);
        $this->assertInstanceOf(GitHubSource::class, $this->resolve($sources));
        $sources->picked = 'r';
        $this->assertInstanceOf(LocalSource::class, $this->resolve($sources), 'picked by name');
        $sources->picked = 'gone';
        $this->assertInstanceOf(GitHubSource::class, $this->resolve($sources));

        $this->settings['provider'] = 'local';
        $sources->pull = 42;
        $this->assertInstanceOf(GitHubSource::class, $this->resolve($sources), 'a number is the forge\'s, whatever is on disk or pinned');
        $this->project->git('checkout', '-q', '--detach');
        $this->assertInstanceOf(GitHubSource::class, $this->resolve($sources), 'and needs no branch');
        $this->settings['provider'] = 'github';
        $sources->pull = null;
        $sources->picked = null;
        $this->assertNull($this->resolve($sources), 'a detached HEAD has no review of its own');
    }
}
