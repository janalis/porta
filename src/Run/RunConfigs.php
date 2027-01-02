<?php

declare(strict_types=1);

namespace Porta\Run;

use Porta\Desktop\DesktopSession;
use Porta\Support\Argv;
use Porta\Support\JsonFile;
use Porta\Support\LanguageMap;
use Porta\Support\ProjectPaths;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Discovers runnable tasks for the "Run" menu: the current PHP or RHP file, composer
 * scripts (from composer.json), and Makefile targets. Pure functions over the
 * filesystem — no process spawning here.
 */
final readonly class RunConfigs
{
    /**
     * @param array<string, array{runCommand?: string}> $languages per-language overrides from {@see \Porta\Config\IdeConfig::$languages}
     */
    public function __construct(
        private string $rootDir,
        #[Autowire('%env(json:PORTA_LANGUAGES)%')]
        private array $languages = [],
        private DesktopSession $desktop = new DesktopSession(active: false, token: ''),
    ) {}

    /**
     * @param string|null $currentFile the file open in the editor, if any
     *
     * @return list<array{label: string, command: list<string>}>
     */
    public function discover(?string $currentFile): array
    {
        $tasks = null === $currentFile ? [] : $this->currentFileTask($currentFile);

        foreach ($this->composerScripts() as $name) {
            $tasks[] = [
                'label' => 'composer '.$name,
                'command' => ['composer', 'run-script', $name],
            ];
        }

        foreach ($this->makeTargets() as $target) {
            $tasks[] = [
                'label' => 'make '.$target,
                'command' => ['make', $target],
            ];
        }

        return $tasks;
    }

    /**
     * The task that runs $file, or none for a file that is no program. PHP
     * runs on the interpreter Porta itself runs under, RHP on the `rhp` of the
     * PATH (a `.rade.rhp` is a template, which only a program renders).
     *
     * @return list<array{label: string, command: list<string>}>
     */
    private function currentFileTask(string $file): array
    {
        $runner = match (true) {
            'php' === ProjectPaths::extension($file) => $this->runner('php', $this->interpreter()),
            'rhp' === LanguageMap::highlightForPath($file) => $this->runner('rhp', ['rhp']),
            default => null,
        };

        return null === $runner ? [] : [['label' => 'Run current file: '.\basename($file), 'command' => [...$runner, $file]]];
    }

    /**
     * The configured `languages.<id>.runCommand` (e.g. `frankenphp php-cli`)
     * split into argv, or $default when unset.
     *
     * @param list<string> $default
     *
     * @return list<string>
     */
    private function runner(string $language, array $default): array
    {
        // The shared quote-aware tokenizer: an interpreter under a path with
        // spaces survives, exactly as it does for the LSP and debug seams.
        $parts = Argv::split($this->languages[$language]['runCommand'] ?? '');

        return [] === $parts ? $default : $parts;
    }

    /**
     * The interpreter Porta runs under, except in the desktop application:
     * that one is Porta's own, and a project runs on the user's PHP.
     *
     * @return list<string>
     */
    private function interpreter(): array
    {
        return $this->desktop->active ? ['php'] : [\PHP_BINARY];
    }

    /**
     * @return list<string> composer script names, in file order
     */
    public function composerScripts(): array
    {
        $file = $this->rootDir.'/composer.json';
        $json = JsonFile::read($file);
        if (null === $json || !\is_array($json['scripts'] ?? null)) {
            return [];
        }

        return \array_values(\array_filter(
            \array_map(\strval(...), \array_keys($json['scripts'])),
            static fn (string $name): bool => '' !== $name,
        ));
    }

    /**
     * @return list<string> Makefile phony/normal target names
     */
    public function makeTargets(): array
    {
        $file = $this->rootDir.'/Makefile';
        if (!\is_file($file)) {
            return [];
        }

        $targets = [];
        foreach (\explode("\n", (string) \file_get_contents($file)) as $line) {
            // "target: deps" at column 0 — skip pattern rules and variables.
            $m = [];
            if (\preg_match('/^([a-zA-Z0-9][a-zA-Z0-9_.-]*)\s*:(?!=)/', $line, $m) && !\in_array($m[1], $targets, strict: true)) {
                $targets[] = $m[1];
            }
        }

        return $targets;
    }
}
