<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Console;

use Porta\Plugin\Api\PluginCommand;
use Porta\ReviewPlugin\Local\LocalReviews;
use Porta\ReviewPlugin\Model\Anchor;
use Porta\ReviewPlugin\Model\Comment;
use Porta\ReviewPlugin\Model\Review;
use Porta\ReviewPlugin\Model\Side;
use Porta\ReviewPlugin\Model\Target;
use Porta\ReviewPlugin\Model\Thread;
use Porta\Support\Files;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

/**
 * `porta review` — the Review view from a shell, on what its words name
 * ({@see TargetResolver}); and local reviews from a shell: what an agent runs
 * to leave a review for the user, and to read back what the user answered.
 *
 * An action's name wins over a branch called the same, which `--target` still
 * reaches. The view opens in a Porta of its own on this terminal; without a
 * terminal it is refused, so a script never waits for one.
 *
 * Reviews are the same files the Review view reads and writes ({@see LocalReviews}), so a
 * comment added here shows in an open IDE within the poll's two seconds, and a
 * reply typed there is in the next `list`.
 */
#[AsCommand(
    name: 'review',
    description: 'Review changes in Porta, or write and read local code reviews',
    help: <<<'HELP'
        Opens the Review view on what you name — on nothing, on this branch's review, else on
        what is not committed, else on the last commit:

          <info>porta review</info>                                             this branch, whatever there is to review
          <info>porta review main</info>                                        what this branch has over another
          <info>porta review a1b2c3d</info>                                     one commit
          <info>porta review 42</info>                                          a pull or merge request (also <info>pr 42</info>, <info>mr 42</info>)
          <info>porta review --target=list</info>                               a branch named like one of the actions below

        Local reviews live in <info>.porta/reviews/</info>; the IDE shows them in the Review view
        and on the lines they are about.

          <info>porta review add src/Cart.php:9 "Use array_sum here."</info>   start a thread on a line
          <info>porta review reply t20260929T101500 "Done."</info>              answer a thread
          <info>porta review resolve t20260929T101500</info>                    resolve it (<info>reopen</info> undoes)
          <info>porta review comment "Overall fine."</info>                     comment on the review itself
          <info>porta review list</info>                                        every thread and its answers (<info>--json</info>)

        A message of <info>-</info> is read from stdin. Comments are signed with <info>--author</info>, else
        $PORTA_REVIEW_AUTHOR, else git's user.name. The review is <info>--review</info>, else the newest
        one on disk; a first one is named after its author.
        HELP,
    usages: ['main', '42', 'add src/Cart.php:9 "Use array_sum here." --author=claude', 'reply t20260929T101500 "Done."', 'list --json'],
)]
final class ReviewCommand extends PluginCommand
{
    /** The view, and what it does not run without: a config may have left them out. */
    private const array PLUGINS = ['--plugin=diff', '--plugin=git', '--plugin=review'];

    private const array ACTIONS = ['list', 'add', 'reply', 'resolve', 'reopen', 'comment'];

    /**
     * @param string|null               $root  the project; null finds it from the working directory
     * @param (\Closure(): string)|null $stdin what `-` reads; null reads the real stdin
     * @param (\Closure(string, list<string>, array<string, string>): int)|null $launch opens the IDE on a directory, with these
     *                                                                                  options and variables, and waits for it; null runs this Porta
     * @param (\Closure(): bool)|null $isInteractive whether there is a terminal to open it on; null asks the real one
     */
    public function __construct(
        ?string $root = null,
        private readonly ?\Closure $stdin = null,
        private readonly ?\Closure $launch = null,
        private readonly ?\Closure $isInteractive = null,
    ) {
        parent::__construct($root);
    }

    /** @param list<string> $words */
    public function __invoke(
        OutputInterface $output,
        #[Argument('What to review: a branch, a commit, a pull request\'s number — or list, add, reply, resolve, reopen or comment')]
        ?string $action = null,
        #[Argument('add: FILE:LINE and the message · reply: the thread and the message · resolve/reopen: the thread · comment: the message')]
        array $words = [],
        #[Option('The review to write to or read, by name')]
        ?string $review = null,
        #[Option('Who signs the comment')]
        ?string $author = null,
        #[Option('Name the review — its title in the IDE')]
        ?string $title = null,
        #[Option('list: as JSON, for a program to read')]
        bool $json = false,
        #[Option('Review this branch or commit, whatever it is called')]
        ?string $target = null,
    ): int {
        $errors = self::errors($output);
        $root = $this->projectRoot();
        $exit = \in_array($action, self::ACTIONS, strict: true) ? $this->act($action, $root, $words, $review, $author, $title, $json, $output) : $this->show($root, $action, $words, $target);
        if (\is_string($exit)) {
            $errors->writeln('porta review: '.OutputFormatter::escape($exit));
        }

        return \is_int($exit) ? $exit : self::FAILURE;
    }

    /**
     * Read or write a local review: success, or why not.
     *
     * @param list<string> $words
     */
    private function act(string $action, string $root, array $words, ?string $review, ?string $author, ?string $title, bool $json, OutputInterface $output): int|string
    {
        $reviews = new LocalReviews($root);
        $who = $author ?? self::defaultAuthor($root);
        $id = $review ?? $reviews->ids()[0] ?? LocalReviews::nameFor($who);
        if (null !== $title) {
            $reviews->describe($id, $title);
        }

        $failure = match ($action) {
            'list' => $this->list($reviews, $id, $json, $output),
            'add' => $this->add($reviews, $root, $id, $who, $words, $output),
            'reply' => $this->write($reviews->append($id, $words[0] ?? '', $who, $this->message(\array_slice($words, offset: 1))), 'No thread "'.($words[0] ?? '').'" in review "'.$id.'"'),
            'resolve', 'reopen' => $this->write($reviews->resolve($id, $words[0] ?? '', 'resolve' === $action), 'No thread "'.($words[0] ?? '').'" in review "'.$id.'"'),
            default => $this->write($reviews->append($id, LocalReviews::CONVERSATION, $who, $this->message($words)), failure: 'Could not write the comment'),
        };

        return $failure ?? self::SUCCESS;
    }

    /**
     * Open the Review view on what $what, or $ref, names: the IDE's exit code,
     * or why it did not open.
     *
     * @param list<string> $words
     */
    private function show(string $root, ?string $what, array $words, ?string $ref): int|string
    {
        $targets = new TargetResolver($root);
        $target = match (true) {
            null !== $ref => null === $what ? $targets->ref($ref) : null,
            null === $what => new Target(),
            default => $targets->words($what, $words),
        };
        $interactive = $this->isInteractive ?? static fn (): bool => \stream_isatty(\STDIN) && \stream_isatty(\STDOUT);

        return match (true) {
            null !== $target && $interactive() => ($this->launch ?? self::launchPorta(...))($root, self::PLUGINS, [Target::VARIABLE => (string) $target]),
            null !== $target => 'an interactive terminal is required to open the review — '.\implode(', ', self::ACTIONS).' work without one',
            null !== $ref && null !== $what => 'Give --target or "'.$what.'", not both',
            null !== $ref => 'No branch or commit "'.$ref.'"',
            \in_array($what, TargetResolver::PULL_WORDS, strict: true) => $what.' takes the number of a pull or merge request',
            default => 'Unknown action "'.(string) $what.'" — one of '.\implode(', ', self::ACTIONS),
        };
    }

    /** @param list<string> $words */
    private function add(LocalReviews $reviews, string $root, string $id, string $author, array $words, OutputInterface $output): ?string
    {
        $at = \array_shift($words) ?? '';
        $parts = [];
        if (1 !== \preg_match('/^(.+):(\d+)$/', $at, $parts) || 0 === (int) $parts[2]) {
            return 'add takes FILE:LINE first, a 1-based line — "'.$at.'" is not one';
        }
        $path = \ltrim($parts[1], characters: '/');
        $line = (int) $parts[2];
        $lines = \explode("\n", Files::read($root.'/'.$path));
        $body = $this->message($words);
        $thread = '' === $body ? null : $reviews->open($id, new Anchor($path, $line, Side::New, $lines[$line - 1] ?? null), $author, $body);
        if (null !== $thread) {
            $output->writeln($thread);
        }

        return match (true) {
            '' === $body => 'add needs a message',
            null === $thread => 'Could not write the thread',
            default => null,
        };
    }

    // @mago-expect lint:no-boolean-flag-parameter -- --json IS the choice of format.
    private function list(LocalReviews $reviews, string $id, bool $json, OutputInterface $output): ?string
    {
        $review = $reviews->read($id);
        if (null === $review) {
            return 'No review "'.$id.'"';
        }
        $output->writeln(
            $json
                ? \json_encode(self::asArray($review), \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)
                : self::listing($review),
        );

        return null;
    }

    /** @return list<string> $review as text: its threads with their comments, then the conversation */
    private static function listing(Review $review): array
    {
        $lines = [$review->id.' — '.$review->title];
        foreach ($review->threads as $thread) {
            $lines[] = \sprintf('  %s  %s:%d  %s', $thread->id, $thread->anchor->path, $thread->anchor->line, $thread->resolved ? 'resolved' : 'open');
            foreach ($thread->comments as $comment) {
                $lines[] = '    '.$comment->author.': '.\str_replace("\n", replace: "\n      ", subject: $comment->body);
            }
        }
        foreach ($review->conversation as $comment) {
            $lines[] = '  review: '.$comment->author.': '.$comment->body;
        }

        return $lines;
    }

    // @mago-expect lint:no-boolean-flag-parameter -- the bool is the write's outcome, turned into a sentence.
    private function write(bool $written, string $failure): ?string
    {
        return $written ? null : $failure;
    }

    /** @param list<string> $words the message, or `-` to read it from stdin */
    private function message(array $words): string
    {
        $text = ['-'] === $words ? ($this->stdin ?? static fn (): string => (string) \stream_get_contents(\STDIN))() : \implode(' ', $words);

        return \trim($text);
    }

    /** @return array<string, mixed> */
    private static function asArray(Review $review): array
    {
        $comments = static fn (array $list): array => \array_map(static fn (Comment $c): array => ['author' => $c->author, 'body' => $c->body, 'at' => $c->createdAt], $list);

        return [
            'id' => $review->id,
            'title' => $review->title,
            'threads' => \array_map(static fn (Thread $t): array => [
                'id' => $t->id,
                'path' => $t->anchor->path,
                'line' => $t->anchor->line,
                'side' => $t->anchor->side->value,
                'resolved' => $t->resolved,
                'comments' => $comments($t->comments),
            ], $review->threads),
            'conversation' => $comments($review->conversation),
        ];
    }

    private static function defaultAuthor(string $root): string
    {
        $env = \getenv('PORTA_REVIEW_AUTHOR');
        if (\is_string($env) && '' !== $env) {
            return $env;
        }
        $git = new Process(['git', 'config', 'user.name'], $root);
        $git->run();
        $name = \trim($git->getOutput());

        return '' === $name ? \get_current_user() : $name;
    }
}
