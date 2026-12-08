<?php

declare(strict_types=1);

namespace Porta\Search;

use Porta\Support\AsyncProcess;

/**
 * What the grep a project's searches run said it takes — `--null`, `-P` —
 * asked in the background and remembered, and the searches waiting for an
 * answer still out. A search never waits on the loop: it waits here. One
 * instance may serve every engine searching the same project.
 *
 * A question is asked once it can be (a server not reached yet has no one
 * to answer) and settled only by grep's own answer: 1 is no `x` in nothing,
 * the flag taken; 2 a usage error, refused — or what the question says
 * refuses it ({@see ask()}). Anything else — ssh failing, the
 * probe killed or out of time — is no answer: not asked again during that
 * search, asked again by the next. A question that once went unanswered
 * holds no search up again: a slow link would have stalled every one.
 */
final class GrepAnswers
{
    /** @var array<string, bool> by flag, what grep said; a flag not here was not answered */
    private array $takes = [];

    /** @var array<string, bool> the flags asked about whose answer is still out */
    private array $asking = [];

    /** @var array<string, bool> the flags whose question got no answer during this search */
    private array $missed = [];

    /** @var array<string, bool> the flags whose question ever went unanswered: never waited on again */
    private array $unreliable = [];

    /** @var array<string, string> per flag, the one it counts only after, or '': grep's answer to that may make it moot */
    private array $after = [];

    /** @var array<int, array{list<string>, \Closure(): void}> by engine, the flags its search waits on, and the search */
    private array $waiting = [];

    /** Seconds a question may take before it counts as unanswered. */
    private const float TIMEOUT = 5.0;

    /**
     * The environment grep runs in, asked or searching — what is asked is the
     * grep that searches: UTF-8, as the pattern that highlights and replaces
     * reads it; messages in English, which {@see GrepExit} reads; no
     * GREP_OPTIONS, from which BSD grep read `--color=always` into each line.
     * For a server's, the ssh's: its grep is handed no GREP_OPTIONS itself,
     * and the locale where ssh sends it (SendEnv) and the server takes it.
     *
     * @return array<string, string>
     */
    public static function environment(): array
    {
        return [...\array_diff_key(\getenv(), ['GREP_OPTIONS' => true]), 'LC_ALL' => 'C.UTF-8', 'LANGUAGE' => ''];
    }

    public function __construct(
        private readonly string $rootDir,
    ) {}

    /** Whether grep said it takes $flag. */
    public function takes(string $flag): bool
    {
        return $this->takes[$flag] ?? false;
    }

    /**
     * Whether grep may yet say it takes $flag: it said so, or has not said —
     * nor ever left the question unanswered, which no search waits on again.
     */
    public function mayTake(string $flag): bool
    {
        return $this->takes[$flag] ?? !($this->unreliable[$flag] ?? false);
    }

    /** Whether grep has said, either way, whether it takes $flag. */
    public function answered(string $flag): bool
    {
        return \array_key_exists($flag, $this->takes);
    }

    /** A new search: a question that got no answer may be asked again. */
    public function newSearch(): void
    {
        $this->missed = [];
    }

    /** $engine's waiting search is not to run: it was cancelled or replaced. */
    public function drop(object $engine): void
    {
        unset($this->waiting[\spl_object_id($engine)]);
    }

    /**
     * Ask whether grep takes $flag, by running the command $probe builds —
     * built only when it is asked; null is no one to ask yet. A flag that
     * counts only $after another holds no search up once grep cannot take
     * that one: refused, or left unanswered.
     *
     * $refusing are the exit codes that say $flag is not taken: 2, a usage
     * error, unless the question is asked otherwise.
     *
     * @param \Closure(): (list<string>|null) $probe
     * @param list<int>                       $refusing
     */
    public function ask(string $flag, \Closure $probe, string $after = '', array $refusing = [2]): void
    {
        $this->after[$flag] = $after; // '' is no flag: one that may be taken
        if (\array_key_exists($flag, $this->takes) || ($this->asking[$flag] ?? false) || ($this->missed[$flag] ?? false)) {
            return;
        }
        $command = $probe();
        if (null === $command) {
            return;
        }
        $this->asking[$flag] = new AsyncProcess($command, $this->rootDir, timeout: self::TIMEOUT, env: self::environment())->start(onExit: function (int $code) use ($flag, $refusing): void {
            $this->asking[$flag] = false;
            $this->missed[$flag] = 1 !== $code && !\in_array($code, $refusing, strict: true);
            if ($this->missed[$flag]) {
                $this->unreliable[$flag] = true;
            }
            if (!$this->missed[$flag]) {
                $this->takes[$flag] = 1 === $code;
            }
            $this->runAnswered();
        });
        // A grep that cannot even be spawned answers nothing: the search's own fallback takes over.
        $this->missed[$flag] = !$this->asking[$flag];
    }

    /**
     * Run $search for $engine now if none of $flags is still being asked,
     * else once the last of them lands. A newer one from the same engine
     * replaces it.
     *
     * @param list<string>      $flags
     * @param \Closure(): void  $search
     */
    public function whenAnswered(object $engine, array $flags, \Closure $search): void
    {
        $this->waiting[\spl_object_id($engine)] = [$flags, $search];
        $this->runAnswered();
    }

    /** Whether a search waits on $flag: still asked, never left unanswered, nor moot. */
    private function holdsUp(string $flag): bool
    {
        return ($this->asking[$flag] ?? false) && !($this->unreliable[$flag] ?? false) && $this->mayTake($this->after[$flag] ?? '');
    }

    private function runAnswered(): void
    {
        // Read live, not a copy: a search run here may start or drop another.
        foreach (\array_keys($this->waiting) as $id) {
            $waiting = $this->waiting[$id] ?? null;
            if (null === $waiting || \array_any($waiting[0], $this->holdsUp(...))) {
                continue;
            }
            unset($this->waiting[$id]);
            $waiting[1]();
        }
    }
}
