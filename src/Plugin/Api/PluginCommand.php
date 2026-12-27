<?php

declare(strict_types=1);

namespace Porta\Plugin\Api;

use Porta\Install\PortaBinary;
use Porta\Support\ProcessEnvironment;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The base every plugin console command extends — what `porta <name> …` runs
 * when a bundled plugin's manifest names it in `extra.porta.commands`.
 * {@see \Porta\Console\PluginCommands} refuses any other class, so a manifest
 * can only point `porta` at code written for it.
 *
 * It carries what such a command needs and cannot get from core: the project
 * it was run in — no IDE is open to say — and the error stream, so a failure
 * never lands in a stdout a script is reading.
 */
abstract class PluginCommand extends Command
{
    /** @param string|null $root the project; null finds it from the working directory */
    public function __construct(
        private readonly ?string $root = null,
    ) {
        parent::__construct();
    }

    /**
     * The project the command acts on: the nearest directory up from the
     * working directory that holds `.porta` or `.git`, as though the IDE had
     * been opened there — else the working directory itself.
     */
    protected function projectRoot(): string
    {
        if (null !== $this->root) {
            return $this->root;
        }
        $cwd = (string) \getcwd();
        $dir = $cwd;
        while (\dirname($dir) !== $dir && !\file_exists($dir.'/.porta') && !\file_exists($dir.'/.git')) {
            $dir = \dirname($dir);
        }

        // Walked up to the filesystem root without a marker: the working directory itself.
        return \dirname($dir) === $dir ? $cwd : $dir;
    }

    /** Where a failure is said: stderr when there is one, so a piped stdout stays clean. */
    protected static function errors(OutputInterface $output): OutputInterface
    {
        return $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
    }

    /**
     * This Porta on $root, on the terminal this command runs in, until it
     * quits: its exit code. A command takes a launcher of its own from its
     * tests: a real IDE needs a real terminal.
     *
     * Where PHP can, the command BECOMES the IDE and this never returns: as a
     * child it outlived a command that was ended, on a terminal nobody read.
     *
     * @param list<string>          $options     for its command line, `--plugin=…`
     * @param array<string, string> $environment on top of this process's own
     */
    // @codeCoverageIgnoreStart
    protected static function launchPorta(string $root, array $options = [], array $environment = []): int
    {
        $command = [...PortaBinary::command(\PHP_BINARY, PortaBinary::path()), ...$options, $root];
        $environment = [...ProcessEnvironment::forNestedPorta(\getenv()), ...$environment];
        if (\function_exists('pcntl_exec') && \is_executable($command[0])) {
            \pcntl_exec($command[0], \array_slice($command, offset: 1), $environment);
        }
        $pipes = [];
        $process = \proc_open($command, [\STDIN, \STDOUT, \STDERR], $pipes, env_vars: $environment);

        return false === $process ? 1 : \proc_close($process);
    }

    // @codeCoverageIgnoreEnd
}
