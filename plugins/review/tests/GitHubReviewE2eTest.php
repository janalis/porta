<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Tests;

use PHPUnit\Framework\TestCase;
use Porta\Config\CommandRegistry;
use Porta\Editor\BufferService;
use Porta\Editor\OpenFocus;
use Porta\Ide;
use Porta\ReviewPlugin\Model\Anchor;
use Porta\ReviewPlugin\Model\Target;
use Porta\ReviewPlugin\Model\TargetKind;
use Porta\ReviewPlugin\Tests\Support\FakeForge;
use Porta\ReviewPlugin\Tests\Support\UsesFakeForge;
use Porta\ReviewPlugin\View\ReplyTarget;
use Porta\ReviewPlugin\View\ReviewViewController;
use Porta\ReviewPlugin\Widget\ChangesetWidget;
use Porta\ReviewPlugin\Widget\ReplyBoxWidget;
use Porta\Tests\Support\ClearsPortaLsp;
use Porta\Tests\Support\GitBinary;
use Porta\Tests\Support\PreservesPath;
use Porta\Tests\Support\Probe;
use Porta\Tests\Support\RunsIde;
use Porta\Tests\Support\Services;
use Porta\Tests\Support\TempProject;
use Porta\Tests\Support\Toasts;
use Porta\Tests\Support\UsesBundledPlugins;
use Porta\Tests\Support\Widgets;
use Porta\Workbench\View\ViewRegistry;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;

/**
 * A pull request through a real IDE, with `gh` faked by a script that answers
 * GraphQL reads and records every write — and a real repository under it, so
 * the review's diff (base...head) and the editor's line translation (head to
 * working copy) are git's own answers.
 */
final class GitHubReviewE2eTest extends TestCase
{
    use ClearsPortaLsp;
    use GitBinary;
    use PreservesPath;
    use RunsIde;
    use UsesBundledPlugins;
    use UsesFakeForge;

    private FakeForge $forge;
    private string $base = '';
    private string $head = '';

    /**
     * The branch `feature/tidy` on github.com:acme/app: the base commit, the
     * reviewed head (line 3 rewritten), and a working copy with a line added
     * at the top — so the head's line 3 is the working copy's line 4.
     */
    private function project(string $display = 'gutter', string $resolved = 'false'): TempProject
    {
        $this->skipWithoutGit();
        \putenv('PATH='.\PORTA_TEST_PRISTINE_PATH);
        $project = new TempProject([
            'src/A.php' => "<?php\n\$a = 1;\n\$b = 2;\n\$c = 3;\n",
            'src/B.php' => "<?php\n",
            '.porta.json' => '{"enabledPlugins":["diff","git","review"],"plugins":{"review":{"ghBinary":"'.FakeForge::SCRIPT.'","editorDisplay":"'.$display.'","showResolved":'.$resolved.'}}}',
        ]);
        $project->initGit('feature/tidy');
        $project->git('remote', 'add', 'origin', 'git@github.com:acme/app.git');
        $project->commitAll('base');
        $this->base = $project->git('rev-parse', 'HEAD');
        $project->write('src/A.php', content: "<?php\n\$a = 1;\n\$bee = 2;\n\$c = 3;\n");
        $project->commitAll('head');
        $this->head = $project->git('rev-parse', 'HEAD');
        $project->write('src/A.php', content: "<?php\n// added\n\$a = 1;\n\$bee = 2;\n\$c = 3;\n");

        $this->forge = new FakeForge();
        $this->forge->route('query(', $this->pullRequest([['PRRT_1', 3, false, [['bob', "Why bee?\nIt was b."]]], ['PRRT_2', 4, true, [['carol', 'Fine.']]]]));
        $this->forge->route('mutation(', ['data' => ['ok' => true]]);
        $this->forge->route('pulls/12/comments', ['id' => 1]);

        return $project;
    }

    /**
     * @param list<array{string, int, bool, list<array{string, string}>}> $threads id, line, resolved, comments
     *
     * @return array<string, mixed>
     */
    private function pullRequest(array $threads, int $conversation = 1): array
    {
        $comments = static fn (array $list): array => ['nodes' => \array_map(static fn (array $c): array => [
            'author' => ['login' => $c[0]],
            'body' => $c[1],
            'createdAt' => '2026-09-28T10:00:00Z',
        ], $list)];

        return [
            'data' => [
                'repository' => [
                    'pullRequests' => [
                        'nodes' => [[
                            'id' => 'PR_node',
                            'number' => 12,
                            'title' => 'Tidy the names',
                            'url' => 'https://github.com/acme/app/pull/12',
                            'baseRefOid' => $this->base,
                            'headRefOid' => $this->head,
                            'comments' => $comments(\array_slice(
                                [
                                    ['alice', 'Please review.'],
                                    ['bob',   'On it.'],
                                ],
                                offset: 0,
                                length: $conversation,
                            )),
                            'reviewThreads' => ['nodes' => \array_map(static fn (array $t): array => [
                                'id' => $t[0],
                                'isResolved' => $t[2],
                                'isOutdated' => false,
                                'path' => 'src/A.php',
                                'line' => $t[1],
                                'originalLine' => $t[1],
                                'diffSide' => 'RIGHT',
                                'comments' => $comments($t[3]),
                            ], $threads)],
                        ]],
                    ],
                ],
            ],
        ];
    }

    /** Whether the pull request was read after the first call mentioning $needle. */
    private function readAfter(string $needle): bool
    {
        $seen = false;
        foreach ($this->forge->calls() as $call) {
            $seen = $seen || \str_contains(\implode(' ', $call['argv']), $needle);
            if ($seen && \str_contains($call['stdin'], '"query":"query(')) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> the GraphQL queries and REST paths the fake saw after the reads, in order */
    private function writes(): array
    {
        $writes = [];
        foreach ($this->forge->calls() as $call) {
            $query = (string) (\json_decode($call['stdin'], associative: true, flags: \JSON_THROW_ON_ERROR)['query'] ?? '');
            if (\str_starts_with($query, 'query(')) {
                continue;
            }
            $writes[] = '' === $query ? $call['argv'][3] : (string) \preg_replace('/\(.*/s', replacement: '', subject: \substr($query, offset: \strpos($query, needle: '{') + 2));
        }

        return $writes;
    }

    /** Every git process the plugin started has answered — its runner's lane, reached through the view. */
    private function awaitGitIdle(Ide $ide): void
    {
        $lane = Probe::get(Probe::get(Probe::get(Services::resolve($ide, ViewRegistry::class)->find('review'), property: 'loader'), property: 'git'), property: 'lane');
        $this->await(static fn (): bool => 0 === $lane->inFlight(), what: 'the plugin\'s git');
    }

    /** The review's reload has answered, and the pane it re-reads with it. */
    private function awaitReloaded(Ide $ide): void
    {
        $store = Probe::get(Services::resolve($ide, ViewRegistry::class)->find('review'), property: 'store');
        $this->await(static fn (): bool => !$store->loading, what: 'the review to reload');
        $this->awaitGitIdle($ide);
    }

    /** `Three?`, in the box, on the head's line 4: the working copy's 5th. */
    private function writeOnTheFourthLine(Tui $tui, VirtualTerminal $terminal, Ide $ide): void
    {
        $this->await(static fn (): bool => [] !== Widgets::editor($tui)->decorations->commentMarks, what: 'the review loaded');
        Widgets::editor($tui)->jumpTo(4, utf16Col: 0);
        Services::resolve($ide, CommandRegistry::class)->run('review:comment_line');
        $this->awaitPainted($tui, $terminal, needle: 'New comment on src/A.php:4');
        $tui->handleInput('Three?');
    }

    private function awaitToast(Ide $ide, string $message): void
    {
        $this->await(static fn (): bool => \in_array($message, Toasts::all($ide), strict: true), what: $message);
    }

    public function testTheEditorMarksTheThreadWhereItsLineIsNow(): void
    {
        $project = $this->project();

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide): void {
                    $marks = static fn (): array => Widgets::editor($tui)->decorations->commentMarks;
                    $this->await(static fn (): bool => [] !== $marks(), what: 'the gutter mark');
                    $this->assertSame([3 => 'bob: Why bee?'], $marks(), 'head line 3 is the working copy\'s 4th; the resolved thread is hidden');
                    $this->awaitPainted($tui, $terminal, needle: '✎ PR #12 · 1');

                    // The caret on the marked line: "show conversation" opens the view on it.
                    Widgets::editor($tui)->jumpTo(3, utf16Col: 0);
                    Services::resolve($ide, CommandRegistry::class)->run('review:show_conversation');
                    $this->awaitPainted($tui, $terminal, needle: '+$bee = 2;');
                    $this->assertTrue(Services::resolve($ide, ViewRegistry::class)->find('review')?->isOpen());
                    $this->assertStringContainsString('-$b = 2;', AnsiUtils::stripAnsiCodes($terminal->getOutput()), 'the review\'s own diff, base...head');
                },
                300 => function (Tui $tui, $terminal, Ide $ide): void {
                    // Enter on the thread (the content pane's caret is on it) opens the file there.
                    $tui->setFocus($tui->getById('review-diff'));
                    $tui->handleInput("\r");
                    $this->await(static fn (): bool => true !== Services::resolve($ide, ViewRegistry::class)->find('review')?->isOpen(), what: 'the view to close');
                    $this->assertSame(3, Widgets::editor($tui)->getDocument()->cursorLine, 'the head\'s line 3 is the 4th of the file on disk');

                    Widgets::editor($tui)->jumpTo(0, utf16Col: 0);
                    Services::resolve($ide, CommandRegistry::class)->run('review:show_conversation');
                    $this->awaitToast($ide, message: 'No conversation on this line');

                    Services::resolve($ide, CommandRegistry::class)->run('review:copy_link');
                    $this->awaitToast($ide, message: 'Copied https://github.com/acme/app/pull/12');
                },
            ],
        );
    }

    /** A comment on the whole file is on its first line, though that line is not the reviewed one any more. */
    public function testTheEditorKeepsACommentOnTheWholeFile(): void
    {
        $project = $this->project();
        $review = $this->pullRequest([['PRRT_file', 1, false, [['bob', 'Split this file?']]]]);
        $review['data']['repository']['pullRequests']['nodes'][0]['reviewThreads']['nodes'][0] = [
            ...$review['data']['repository']['pullRequests']['nodes'][0]['reviewThreads']['nodes'][0],
            'subjectType' => 'FILE',
            'line' => null,
            'originalLine' => null,
        ];
        $this->forge->route('query(', $review);
        $project->write('src/A.php', content: "<?php // mine\n");

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide): void {
                    $marks = static fn (): array => Widgets::editor($tui)->decorations->commentMarks;
                    $this->await(static fn (): bool => [] !== $marks(), what: 'the gutter mark');
                    $this->assertSame([0 => 'bob: Split this file?'], $marks());
                    Services::resolve($ide, CommandRegistry::class)->run('review:open');
                    $this->awaitPainted($tui, $terminal, needle: '✎ File');
                    Services::resolve($ide, CommandRegistry::class)->run('review:show_conversation');
                    $tui->setFocus($tui->getById('review-diff'));
                    $tui->handleInput('r');
                    $this->awaitPainted($tui, $terminal, needle: 'Reply to bob on src/A.php');
                    $this->assertStringNotContainsString('src/A.php:1', AnsiUtils::stripAnsiCodes($terminal->getOutput()));
                },
            ],
        );
    }

    public function testRepliesResolvesCommentsAndTheConversationGoToGitHub(): void
    {
        $project = $this->project();

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide): void {
                    Services::resolve($ide, CommandRegistry::class)->run('review:open');
                    $this->awaitPainted($tui, $terminal, needle: 'Tidy the names');
                    // The conversation first: `c` in the list writes to the review.
                    $this->awaitPainted($tui, $terminal, needle: 'Please review.');
                    $tui->handleInput('c');
                    $this->awaitPainted($tui, $terminal, needle: 'Comment on PR #12');
                    $tui->handleInput('Ready');
                    $tui->handleInput("\x1b[13;5u");
                    $this->awaitToast($ide, message: 'Sent');
                },
                300 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide): void {
                    $tui->setFocus($tui->getById('review-files'));
                    $tui->handleInput("\x1b[B"); // the file
                    $this->awaitPainted($tui, $terminal, needle: '+$bee = 2;');
                    $tui->handleInput('r');
                    $this->awaitPainted($tui, $terminal, needle: 'Reply to bob on src/A.php:3');
                    $tui->handleInput('Renamed');
                    $tui->handleInput("\x1b[13;5u");
                    $this->await(fn (): bool => 2 === \count($this->writes()), what: 'the reply');
                },
                400 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide): void {
                    $tui->setFocus($tui->getById('review-files'));
                    $tui->handleInput('x');
                    $this->awaitToast($ide, message: 'Thread resolved');
                    // The toast is the write's answer; the reload it starts re-reads the
                    // diff and puts the cursor back on the thread — after the keys below,
                    // under load, which took the `c` off its line.
                    $this->awaitReloaded($ide);
                    // Tab to the diff, then `c` on a line of it starts a thread there.
                    $tui->handleInput("\t");
                    $this->assertSame($tui->getById('review-diff'), $tui->getFocus());
                    $tui->handleInput(']');
                    $tui->handleInput("\x1b[B"); // from the deleted line to the added one
                    $tui->handleInput('c');
                    $this->awaitPainted($tui, $terminal, needle: 'New comment on src/A.php:3');
                    $tui->handleInput('Nit');
                    $tui->handleInput("\x1b[13;5u");
                    // Typed while the comment is on its way: its answer must not take this with it.
                    $tui->handleInput('x');
                    // The barrier is a read logged AFTER the comment's own call: the reload
                    // a successful write starts, right after the box is cleared.
                    $this->await(fn (): bool => $this->readAfter('pulls/12/comments'), what: 'the reload after the comment');
                    $this->assertSame('Nitx', Widgets::byId($tui, id: 'review-reply', class: ReplyBoxWidget::class)->text(), 'not what was sent, so kept');
                },
                500 => function (Tui $tui, $terminal, Ide $ide): void {
                    $this->assertSame(['addComment', 'addPullRequestReviewThreadReply', 'resolveReviewThread', 'repos/acme/app/pulls/12/comments'], $this->writes());
                    $rest = \array_values(\array_filter(\array_map($this->forge->body(...), \array_keys($this->forge->calls())), static fn (array $b): bool => \array_key_exists(
                        'commit_id',
                        $b,
                    )));
                    $this->assertSame([['body' => 'Nit', 'commit_id' => $this->head, 'path' => 'src/A.php', 'line' => 3, 'side' => 'RIGHT']], $rest);

                    // A refused write says why, and keeps the draft.
                    $this->forge->route('mutation(', ['errors' => [['message' => 'Thread is locked']]]);
                    $tui->setFocus($tui->getById('review-files'));
                    $tui->handleInput('r');
                    $tui->handleInput('Again');
                    $tui->handleInput("\x1b[13;5u");
                    $this->awaitToast($ide, message: 'Thread is locked');
                    $this->assertSame('Again', Widgets::byId($tui, id: 'review-reply', class: ReplyBoxWidget::class)->text());
                },
            ],
        );
    }

    /** Reading the diff again, slowly and twice over, leaves the caret on the thread it was on. */
    public function testAReloadKeepsTheThread(): void
    {
        $project = $this->project();
        // The review's own diff (base...head) answers late; nothing else does.
        $slow = new TempProject(['git' => \sprintf("#!/bin/sh\nfor a in \"\$@\"; do case \"\$a\" in *...*) sleep 1.5 ;; esac; done\nexec %s \"\$@\"\n", \escapeshellarg((string) $this->whichGit()))]);
        \chmod($slow->path('git'), permissions: 0o755);
        \putenv('PATH='.$slow->dir.':'.\PORTA_TEST_PRISTINE_PATH);

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide): void {
                    Services::resolve($ide, CommandRegistry::class)->run('review:open');
                    $this->awaitPainted($tui, $terminal, needle: 'Why bee?');
                    $content = Widgets::byId($tui, id: 'review-diff', class: ChangesetWidget::class);
                    $this->assertTrue($content->showThread('PRRT_1'));
                    $tui->setFocus($content);
                    $tui->handleInput('R');
                    $tui->handleInput('R'); // and a second reload overtakes the first
                    $this->awaitReloaded($ide);

                    $tui->handleInput('r');
                    $this->awaitPainted($tui, $terminal, needle: 'Reply to bob on src/A.php:3');
                },
            ],
        );
    }

    public function testTheSummaryModeWritesTheThreadAfterItsLine(): void
    {
        $project = $this->project('summary');

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, $terminal): void {
                    $this->await(static fn (): bool => [] !== Widgets::editor($tui)->decorations->lineAnnotations, what: 'the summary');
                    $this->assertSame([3 => '✎ bob: Why bee?'], Widgets::editor($tui)->decorations->lineAnnotations);
                    $this->assertSame([], Widgets::editor($tui)->decorations->lineBlocksAt(3));
                },
            ],
        );
    }

    public function testTheInlineModeShowsTheWholeThreadUnderItsLine(): void
    {
        $project = $this->project('inline', resolved: 'true');

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal): void {
                    $editor = Widgets::editor($tui);
                    $this->await(static fn (): bool => [] !== $editor->decorations->lineBlocksAt(3), what: 'the block');
                    $this->assertSame(['✎ bob: Why bee?', '    It was b.'], $editor->decorations->lineBlocksAt(3));
                    $this->assertSame(['✎ carol: Fine.  (resolved)'], $editor->decorations->lineBlocksAt(4), 'shown resolved when asked');
                    $this->assertSame([], $editor->decorations->lineAnnotations);
                    $this->awaitPainted($tui, $terminal, needle: 'It was b.');
                },
            ],
        );
    }

    /**
     * A diff that answers after the editor moved on to another file is
     * dropped: painting it would put the first file's summaries on the second.
     */
    public function testAnOvertakenLineTranslationIsDropped(): void
    {
        $project = $this->project('summary');

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, $terminal, Ide $ide) use ($project): void {
                    $editor = Widgets::editor($tui);
                    $this->await(static fn (): bool => [] !== $editor->decorations->lineAnnotations, what: 'A\'s summary');
                    $buffers = Services::resolve($ide, BufferService::class);

                    $buffers->openFile($project->path('src/B.php'), OpenFocus::Editor);
                    $buffers->openFile($project->path('src/A.php'), OpenFocus::Editor); // a diff starts
                    $buffers->openFile($project->path('src/B.php'), OpenFocus::Editor); // and is overtaken
                    $this->awaitGitIdle($ide);
                    $this->frame($tui);

                    $this->assertStringEndsWith('src/B.php', (string) $editor->getFilePath());
                    $this->assertSame([], $editor->decorations->lineAnnotations, 'A\'s late answer did not paint over B');
                },
            ],
        );
    }

    /** `porta review 12` from another branch: that pull request, asked for by its number, and not this branch's. */
    public function testAPullRequestIsOpenedByItsNumberFromAnyBranch(): void
    {
        $project = $this->project();
        $project->git('checkout', '-q', '-b', 'elsewhere');
        $listed = $this->pullRequest([['PRRT_1', 3, false, [['bob', 'Why bee?']]]]);
        $this->forge = new FakeForge();
        $this->forge->route('pullRequest(number: $number)', ['data' => ['repository' => ['pullRequest' => $listed['data']['repository']['pullRequests']['nodes'][0]]]]);
        \putenv(Target::VARIABLE.'=pull:12');

        try {
            $this->runIde(
                $project,
                $project->path('src/A.php'),
                [
                    200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide): void {
                        $this->awaitPainted($tui, $terminal, needle: 'PR #12 · Tidy the names');
                        $this->awaitPainted($tui, $terminal, needle: 'Why bee?');
                        $asked = \json_decode($this->forge->calls()[0]['stdin'], associative: true, flags: \JSON_THROW_ON_ERROR);
                        $this->assertSame(12, $asked['variables']['number'] ?? null);
                    },
                ],
            );
        } finally {
            \putenv(Target::VARIABLE);
        }
    }

    /** A read that fails while a reply is typed takes neither the words nor the keys; sent once it is back, it is still that reply. */
    public function testAReplyOutlivesAFailedRefresh(): void
    {
        $project = $this->project();

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide): void {
                    Services::resolve($ide, CommandRegistry::class)->run('review:open');
                    $this->awaitPainted($tui, $terminal, needle: 'Why bee?');
                    $tui->handleInput("\x1b[B"); // the file
                    $tui->handleInput('r');
                    $this->awaitPainted($tui, $terminal, needle: 'Reply to bob on src/A.php:3');

                    $reply = Widgets::byId($tui, id: 'review-reply', class: ReplyBoxWidget::class);
                    $this->forge->route('query(', ['errors' => [['message' => 'The network is down']]]);
                    Services::resolve($ide, CommandRegistry::class)->run('review:refresh');
                    $this->awaitReloaded($ide);
                    $this->assertSame($reply, $tui->getFocus(), 'nothing typed yet, and the box is still there to type in');
                    $tui->handleInput('Half');
                    Services::resolve($ide, CommandRegistry::class)->run('review:refresh');
                    $this->awaitReloaded($ide);
                    $tui->handleInput(' done');
                    $this->assertSame('Half done', $reply->text());
                    $tui->handleInput("\x1b[13;5u");
                    $this->awaitToast($ide, message: 'The network is down');
                    $this->assertSame([], $this->writes());

                    // Nor does the thread being gone take the words, while there are any.
                    $this->forge->route('query(', $this->pullRequest([]));
                    Services::resolve($ide, CommandRegistry::class)->run('review:refresh');
                    $this->awaitReloaded($ide);
                    $this->assertSame([$reply, 'Half done'], [$tui->getFocus(), $reply->text()]);

                    $this->forge->route('query(', $this->pullRequest([['PRRT_1', 3, false, [['bob', 'Why bee?']]]]));
                    Services::resolve($ide, CommandRegistry::class)->run('review:refresh');
                    $this->awaitReloaded($ide);
                    $tui->handleInput("\x1b[13;5u");
                    $this->await(fn (): bool => [] !== $this->writes(), what: 'the reply');
                    $this->assertSame(['addPullRequestReviewThreadReply'], $this->writes());
                },
            ],
        );
    }

    /** Asked for in an open view, a pull request still being read is not said to be missing. */
    public function testAPullRequestBeingReadIsNotAnError(): void
    {
        $project = $this->project();
        $this->forge->route('query(', ['errors' => [['message' => 'The network is down']]]);

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide): void {
                    Services::resolve($ide, CommandRegistry::class)->run('review:open');
                    $this->awaitPainted($tui, $terminal, needle: 'Local changes');
                    $this->awaitReloaded($ide);
                    $view = Services::resolve($ide, ViewRegistry::class)->find('review');
                    $this->assertInstanceOf(ReviewViewController::class, $view);
                    $store = Probe::get($view, property: 'store');
                    $said = [];

                    Services::resolve($ide, CommandRegistry::class)->run('review:refresh');
                    $view->openOn(new Target(TargetKind::Pull, '12'));
                    $this->await(static function () use ($view, $store, &$said): bool {
                        if ($store->loading) {
                            $said[] = Probe::get($view, property: 'error');
                        }

                        return !$store->loading;
                    }, what: 'the forge');
                    $this->assertSame([null], \array_values(\array_unique($said)));
                    $this->await(static fn (): bool => null !== Probe::get($view, property: 'error'), what: 'the reason');
                    $this->assertSame('The network is down', Probe::get($view, property: 'error'), 'not just that it could not be read');
                },
            ],
        );
    }

    /** A line of the file on disk is another of the commit's: it is looked for there before anything is sent. */
    public function testACommentMeantForTheLocalChangesFindsItsLineInThePullRequestThatLoaded(): void
    {
        $project = $this->project();
        $loaded = $this->pullRequest([['PRRT_1', 3, false, [['bob', 'Why bee?']]]]);
        $down = ['errors' => [['message' => 'The network is down']]];
        $this->forge->route('query(', $down);

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($loaded): void {
                    $run = static fn (string $command) => Services::resolve($ide, CommandRegistry::class)->run($command);
                    $reload = function () use ($run, $ide): void {
                        $run('review:refresh');
                        $this->awaitReloaded($ide);
                    };
                    $write = function (int $line) use ($run, $tui, $terminal): void {
                        Widgets::editor($tui)->jumpTo($line - 1, utf16Col: 0);
                        $run('review:comment_line');
                        $this->awaitPainted($tui, $terminal, needle: 'New comment on src/A.php:'.$line);
                    };
                    $this->awaitReloaded($ide);

                    $write(2); // only the working copy has it
                    $reply = Widgets::byId($tui, id: 'review-reply', class: ReplyBoxWidget::class);
                    $tui->handleInput('Mine');
                    $this->forge->route('query(', $loaded);
                    $reload();
                    $tui->handleInput("\x1b[13;5u");
                    $this->awaitToast($ide, message: 'You have changed this line since PR #12, which has no line to comment on');
                    $this->assertSame([[], 'Mine'], [$this->writes(), $reply->text()]);

                    // Another line of the file on disk: the words were refused for want of a line, and are kept for this one.
                    $view = Services::resolve($ide, ViewRegistry::class)->find('review');
                    $this->assertInstanceOf(ReviewViewController::class, $view);
                    Probe::invoke($view, 'aim', ReplyTarget::line(new Anchor('src/A.php', 5), review: '', onDisk: true), 'another line');
                    $this->assertSame('Mine', $reply->text());

                    $reply->clear();
                    $tui->handleInput("\x1b");
                    $run('review:choose');
                    $this->awaitPainted($tui, $terminal, needle: 'Show which review?');
                    $tui->handleInput("\x1b[B");
                    $tui->handleInput("\r");
                    $this->awaitPainted($tui, $terminal, needle: '+// added');
                    $write(5);
                    $tui->handleInput('Three?');
                    $view->follow();
                    $reload();
                    $target = static fn (): array => [
                        Probe::get($view, property: 'target')->review,
                        Probe::get($view, property: 'target')->anchor->line,
                        Probe::get($view, property: 'target')->onDisk,
                    ];

                    // Another shown while git looks for the line: what it finds is not a line of that one.
                    $tui->handleInput("\x1b[13;5u");
                    $view->openOn(new Target(TargetKind::Local));
                    $this->awaitToast($ide, message: 'This would go to a new local review now — send it again to do that');
                    $this->assertSame(['', 5, true], $target());
                    $view->follow();

                    $tui->handleInput("\x1b[13;5u");
                    $this->awaitToast($ide, message: 'This would go to PR #12 now — send it again to do that');
                    $this->awaitPainted($tui, $terminal, needle: 'New comment on src/A.php:4');
                    $this->assertSame([[], 'Three?'], [$this->writes(), $reply->text()], 'nothing sent, and nothing lost');
                    $tui->handleInput("\x1b[13;5u");
                    $this->awaitToast($ide, message: 'Sent');
                    $sent = \array_find($this->forge->calls(), static fn (array $call): bool => \str_contains($call['stdin'], 'Three?'));
                    $this->assertStringContainsString('"line":4', $sent['stdin'] ?? '', 'line 5 on disk');
                },
            ],
        );
    }

    /** A line of a pull request is nowhere in the file on disk, and one of its own changes is not in another. */
    public function testACommentOnAPullRequestsLineIsNotMovedToAnotherReview(): void
    {
        $project = $this->project();

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide): void {
                    $this->writeOnTheFourthLine($tui, $terminal, $ide);
                    $view = Services::resolve($ide, ViewRegistry::class)->find('review');
                    $this->assertInstanceOf(ReviewViewController::class, $view);
                    $view->openOn(new Target(TargetKind::Local));
                    $this->awaitPainted($tui, $terminal, needle: '+// added');
                    $tui->handleInput("\x1b[13;5u");
                    $this->awaitToast($ide, message: 'Another review is shown now, and this line is not one of its lines');
                    $this->assertSame([], $this->writes());

                    // Refused, and back where they were meant for: a place chosen there begins another comment.
                    $view->follow();
                    Probe::invoke($view, 'comment', 'src/A.php', null, Probe::get($view, property: 'store')->review->threads[0]);
                    $this->assertSame('', Widgets::byId($tui, id: 'review-reply', class: ReplyBoxWidget::class)->text());
                    $tui->handleInput('Three?');
                    $view->openOn(new Target(TargetKind::Local));
                    $this->await(static fn (): bool => true === Probe::get($view, property: 'changeset')?->live, what: 'the local changes');
                    $tui->handleInput("\x1b[13;5u");
                    $this->assertSame('Three?', Widgets::byId($tui, id: 'review-reply', class: ReplyBoxWidget::class)->text());

                    // Refused, the words are still there for the place chosen next: a line of the file on
                    // disk, which stays on the pane while the pull request's own files load.
                    $view->follow();
                    $this->assertTrue(Probe::get($view, property: 'changeset')->live);
                    Probe::invoke($view, 'comment', 'src/A.php', new Anchor('src/A.php', 2), null);
                    $this->assertSame('Three?', Widgets::byId($tui, id: 'review-reply', class: ReplyBoxWidget::class)->text());
                    Probe::invoke($view, 'comment', 'src/A.php', new Anchor('src/A.php', 3), null);
                    $this->assertSame('Three?', Widgets::byId($tui, id: 'review-reply', class: ReplyBoxWidget::class)->text(), 'nor is this one the pull request\'s');

                    // On a line of the review shown they have a place, and do not follow to another review's.
                    $view->openOn(new Target(TargetKind::Local));
                    $this->await(static fn (): bool => true === Probe::get($view, property: 'changeset')?->live, what: 'the local changes again');
                    Probe::invoke($view, 'aim', ReplyTarget::line(new Anchor('src/A.php', 2), review: 'PR #12', onDisk: false), 'elsewhere');
                    Probe::invoke($view, 'comment', 'src/A.php', new Anchor('src/A.php', 2), null);
                    $this->assertSame('Three?', Widgets::byId($tui, id: 'review-reply', class: ReplyBoxWidget::class)->text());
                    Probe::invoke($view, 'aim', ReplyTarget::line(new Anchor('src/A.php', 3), review: 'PR #12', onDisk: false), 'elsewhere');
                    $this->assertSame('', Widgets::byId($tui, id: 'review-reply', class: ReplyBoxWidget::class)->text(), 'once');

                    // Taken out by hand, and others written: those were refused nowhere.
                    $tui->handleInput('Three?');
                    $tui->handleInput("\x1b[13;5u");
                    $tui->handleInput("\x7f\x7f\x7f\x7f\x7f\x7f");
                    for ($left = \strlen(Widgets::byId($tui, id: 'review-reply', class: ReplyBoxWidget::class)->text()); $left > 0; --$left) {
                        $tui->handleInput("\x7f");
                    }
                    $tui->handleInput('Four?');
                    Probe::invoke($view, 'comment', 'src/A.php', new Anchor('src/A.php', 2), null);
                    $this->assertSame('', Widgets::byId($tui, id: 'review-reply', class: ReplyBoxWidget::class)->text());

                    // The pull request has loaded and its files have not: what is on the pane is still the file on disk.
                    $view->follow();
                    Probe::invoke($view, 'comment', 'src/A.php', new Anchor('src/A.php', 5), null);
                    $this->assertSame(['', true], [Probe::get($view, property: 'target')->review, Probe::get($view, property: 'target')->onDisk]);
                },
            ],
        );
    }

    /** One refresh that fails takes nothing off the screen, and nothing written then starts a review of its own. */
    public function testAFailedRefreshLeavesThePullRequestOnScreen(): void
    {
        $project = $this->project();

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($project): void {
                    Services::resolve($ide, CommandRegistry::class)->run('review:open');
                    $this->awaitPainted($tui, $terminal, needle: 'Why bee?');
                    $this->forge->route('query(', ['errors' => [['message' => 'The network is down']]]);
                    Services::resolve($ide, CommandRegistry::class)->run('review:refresh');
                    $this->awaitReloaded($ide);
                    $this->awaitPainted($tui, $terminal, needle: 'The network is down');
                    $screen = AnsiUtils::stripAnsiCodes($terminal->getOutput());
                    $this->assertStringContainsString('Tidy the names', $screen);
                    $this->assertStringContainsString('Why bee?', $screen);
                    $this->assertStringNotContainsString('+// added', $screen, 'not the local changes');

                    $tui->handleInput('c');
                    $this->awaitPainted($tui, $terminal, needle: 'Comment on PR #12');
                    $tui->handleInput('Later');
                    $tui->handleInput("\x1b[13;5u");
                    $this->awaitToast($ide, message: 'The network is down');
                    $this->assertSame([[], []], [$this->writes(), (array) \glob($project->path('.porta/reviews/*'))]);
                    $this->assertNotSame([], Widgets::editor($tui)->decorations->commentMarks, 'nor out of the editor');
                },
            ],
        );
    }

    public function testAReviewClosedBeforeTheLineIsFoundOpensNothing(): void
    {
        $project = $this->project();

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide): void {
                    $editor = Widgets::editor($tui);
                    $this->await(static fn (): bool => [] !== $editor->decorations->commentMarks, what: 'the review loaded');
                    $editor->jumpTo(3, utf16Col: 0);
                    Services::resolve($ide, CommandRegistry::class)->run('review:show_conversation');
                    $this->awaitPainted($tui, $terminal, needle: '+$bee = 2;');
                    $editor->jumpTo(0, utf16Col: 0);
                    $view = Services::resolve($ide, ViewRegistry::class)->find('review');
                    $this->assertInstanceOf(ReviewViewController::class, $view);
                    $tui->setFocus($tui->getById('review-diff'));
                    $tui->handleInput("\r");
                    $this->assertTrue($view->isOpen(), 'git is asked first');
                    $view->close();
                    $this->awaitGitIdle($ide);
                    $this->assertSame(0, $editor->getDocument()->cursorLine);
                },
            ],
        );
    }

    /** Where the lines of a commit that is not here went is not known: no mark rather than one on a wrong line. */
    public function testAHeadThatIsNotHereMarksNothing(): void
    {
        $project = $this->project();
        // Nor is it an option, whatever a forge calls it: this one would write a file.
        $this->head = '--output='.$project->path('pwned');
        $this->forge->route('query(', $this->pullRequest([['PRRT_1', 3, false, [['bob', 'Why bee?']]]]));

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($project): void {
                    $this->awaitPainted($tui, $terminal, needle: '✎ PR #12 · 1');
                    $this->awaitReloaded($ide);
                    $this->assertSame([], Widgets::editor($tui)->decorations->commentMarks);
                    $this->assertFileDoesNotExist($project->path('pwned'));

                    Services::resolve($ide, CommandRegistry::class)->run('review:comment_line');
                    $this->awaitToast($ide, message: 'The commits of PR #12 are not here yet: open the review first');
                },
            ],
        );
    }

    public function testACommentThatGoesOnTheFileInsteadSaysSo(): void
    {
        $project = $this->project();
        $this->forge->route('"line":4', ['message' => 'Validation Failed', 'errors' => [['field' => 'pull_request_review_thread.line', 'message' => 'could not be resolved']]]);

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide): void {
                    $this->writeOnTheFourthLine($tui, $terminal, $ide);
                    $tui->handleInput("\x1b[13;5u");
                    $this->awaitToast($ide, message: 'Sent on the whole file: this line takes no comment');
                    $sent = \array_find($this->forge->calls(), static fn (array $call): bool => \str_contains($call['stdin'], '"subject_type":"file"'));
                    $this->assertStringContainsString('`L4` Three?', $sent['stdin'] ?? '');
                },
            ],
        );
    }

    /** Of the commit it was read in: the forge knows that one too, and where its lines are now. */
    public function testACommentIsOnTheCommitItWasWrittenOnWhateverIsPushedMeanwhile(): void
    {
        $project = $this->project();

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($project): void {
                    $this->writeOnTheFourthLine($tui, $terminal, $ide);
                    $read = $this->head;
                    $this->head = \trim($project->git('commit-tree', 'HEAD^{tree}', '-p', 'HEAD', '-m', 'pushed meanwhile'));
                    $this->assertNotSame($read, $this->head);
                    $this->forge->route('query(', $this->pullRequest([['PRRT_1', 3, false, [['bob', 'Why bee?']]]]));
                    Services::resolve($ide, CommandRegistry::class)->run('review:refresh');
                    $this->awaitReloaded($ide);
                    $view = Services::resolve($ide, ViewRegistry::class)->find('review');
                    $this->assertInstanceOf(ReviewViewController::class, $view);
                    $this->await(fn (): bool => $this->head === Probe::get($view, property: 'read')?->headSha, what: 'the files as pushed');

                    // Rewritten, the pull request may not hold that commit any more.
                    $this->forge->route('"commit_id":"'.$read, ['message' => 'Validation Failed', 'errors' => [['field' => 'commit_id', 'message' => 'is not part of the pull request']]]);
                    $tui->handleInput("\x1b[13;5u");
                    $this->await(static fn (): bool => true === Probe::get($view, property: 'homeless'), what: 'the refusal');
                    $on = fn (string $commit, int $line): array => \array_filter(
                        $this->forge->calls(),
                        static fn (array $call): bool => \str_contains($call['stdin'], '"commit_id":"'.$commit) && \str_contains($call['stdin'], '"line":'.$line),
                    );
                    $this->assertCount(1, $on($read, line: 4));

                    Probe::invoke($view, 'comment', 'src/A.php', new Anchor('src/A.php', 3), null);
                    $this->assertSame('Three?', Widgets::byId($tui, id: 'review-reply', class: ReplyBoxWidget::class)->text(), 'for the line it is on now');
                    $tui->handleInput("\x1b[13;5u");
                    $this->awaitToast($ide, message: 'Sent');
                    $this->assertCount(1, $on($this->head, line: 3));
                },
            ],
        );
    }

    /** The forge numbers the lines of the commit under review, the editor those of the file on disk. */
    public function testACommentFromTheEditorNamesTheReviewedCommitsLine(): void
    {
        $project = $this->project();

        $this->runIde(
            $project,
            $project->path('src/A.php'),
            [
                200 => function (Tui $tui, VirtualTerminal $terminal, Ide $ide) use ($project): void {
                    $this->await(static fn (): bool => [] !== Widgets::editor($tui)->decorations->commentMarks, what: 'the review loaded');
                    Widgets::editor($tui)->jumpTo(1, utf16Col: 0); // the line only the working copy has
                    Services::resolve($ide, CommandRegistry::class)->run('review:comment_line');
                    $this->awaitToast($ide, message: 'You have changed this line since PR #12, which has no line to comment on');
                    $this->assertFalse(Services::resolve($ide, ViewRegistry::class)->find('review')?->isOpen());

                    // Typed and not saved: git would answer for the file on disk.
                    Widgets::editor($tui)->jumpTo(4, utf16Col: 0);
                    $tui->handleInput('x');
                    Services::resolve($ide, CommandRegistry::class)->run('review:comment_line');
                    $this->awaitToast($ide, message: 'Save the file first: its lines are matched to those of PR #12');
                    $tui->handleInput("\x7f");

                    Services::resolve($ide, CommandRegistry::class)->run('review:comment_line');
                    $this->awaitPainted($tui, $terminal, needle: 'New comment on src/A.php:4');
                    $tui->handleInput('Three?');
                    $tui->handleInput("\x1b[13;5u");
                    $this->awaitToast($ide, message: 'Sent');
                    $sent = \array_find($this->forge->calls(), static fn (array $call): bool => \str_contains($call['stdin'], 'Three?'));
                    $this->assertStringContainsString('"line":4', $sent['stdin'] ?? '', 'line 5 on disk');

                    // The local changes chosen, the line only they have is one to comment on, there.
                    Services::resolve($ide, CommandRegistry::class)->run('review:choose');
                    $this->awaitPainted($tui, $terminal, needle: 'Show which review?');
                    $tui->handleInput("\x1b[B");
                    $tui->handleInput("\r");
                    $this->awaitPainted($tui, $terminal, needle: '+// added');
                    Widgets::editor($tui)->jumpTo(1, utf16Col: 0);
                    Services::resolve($ide, CommandRegistry::class)->run('review:comment_line');
                    $this->awaitPainted($tui, $terminal, needle: 'New comment on src/A.php:2');
                    $tui->handleInput('Mine');
                    $tui->handleInput("\x1b[13;5u");
                    $this->await(
                        static fn (): bool => [] !== (array) \glob($project->path('.porta/reviews/*/conversation/*.md')) || [] !== (array) \glob($project->path('.porta/reviews/*/*/*.md')),
                        what: 'a local review',
                    );
                    $this->assertNull(\array_find($this->forge->calls(), static fn (array $call): bool => \str_contains($call['stdin'], 'Mine')), 'not the pull request');
                },
            ],
        );
    }
}
