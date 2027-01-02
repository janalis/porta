<?php

declare(strict_types=1);

use Porta\Plugin\Api\AbstractAnalyzerPlugin;
use Porta\Plugin\Api\BinarySearch;
use Porta\Plugin\Api\PluginApi;
use Porta\Plugin\Api\ServerNotFound;
use Porta\Support\AsyncProcess;
use Porta\Support\Decoded;

/**
 * RHP (github.com/vuenice/rhp), the compiled PHP-family language, through its
 * own `rhp` command line — a Rust binary, so {@see BinarySearch::PathOnly}.
 * No install offer: its latest GitHub release is its oldest, and it is on no
 * package manager for every platform. Opening, colouring and running an
 * `.rhp` file are core's.
 *
 * "Lint Current File" is `rhp lint --check`, whose one JSON report carries the
 * compiler's errors and the style rules both. "Fix Current File" is the same
 * command without `--check`, which rewrites the file in place: it formats, and
 * also writes inferred types in. Two things it does are held back:
 *
 * - renaming to the house casing (`--no-case-change`): over one file it would
 *   leave every caller in the others behind;
 * - reindenting what it could not parse, which it does: a file with a parse
 *   error is linted instead, so the error shows and the text stays.
 *
 * Neither runs code of the project's own — the linter reads the one file it is
 * handed, and starts nothing — so both work in an untrusted project.
 *
 * `rhp lsp` is opt-in until a released rhp has it. Its diagnostics are the same
 * compiler's, so with it on a save does not lint as well: each error would show twice.
 */
return new class('rhp', 'rhp', BinarySearch::PathOnly) extends AbstractAnalyzerPlugin {
    public function activate(PluginApi $api): void
    {
        $this->registerBinarySetting($api);
        $api->registerSetting('autoLint', label: 'Lint on save', kind: 'bool', default: false);
        $api->registerSetting('languageServer', label: 'Language server', kind: 'bool', default: false, hint: 'needs an rhp that has "rhp lsp"');

        $api->registerLanguageServer('rhp', name: 'rhp', resolveCommand: function () use ($api): array|ServerNotFound|null {
            if (!(bool) $api->setting('languageServer')) {
                return null;
            }
            $binary = $this->binary($api);

            return null === $binary ? new ServerNotFound() : [$binary, 'lsp'];
        });

        $api->registerCommand('lint', label: 'RHP: Lint Current File', handler: function () use ($api): void {
            $file = $this->activeRhpFile($api);
            if (null !== $file) {
                $this->analyse($api, $file);
            }
        });
        $api->registerCommand('fix', label: 'RHP: Fix Current File', handler: function () use ($api): void {
            $file = $this->activeRhpFile($api);
            if (null !== $file) {
                $this->fix($api, $file);
            }
        });
        $this->registerToggle($api, id: 'toggle-auto-lint', label: 'RHP: Toggle Lint on Save', settingKey: 'autoLint', phrase: 'rhp lint on save');

        $usable = $this->binaryAvailable($api);
        $api->addMenuItem('lint', $usable);
        $api->addMenuItem('fix', $usable);
        $api->addMenuItem('toggle-auto-lint');

        $api->onFileSaved(function (string $path) use ($api): void {
            if ((bool) $api->setting('autoLint') && !(bool) $api->setting('languageServer') && self::isRhp($path)) {
                $this->analyse($api, $path);
            }
        });
    }

    protected function command(string $binary, string $file): array
    {
        return [$binary, 'lint', '--check', '--format=json', $file];
    }

    /** 1 is "there are findings" and also "no such file"; only the first prints a report. */
    protected function acceptsExitCode(int $code): bool
    {
        return 0 === $code || 1 === $code;
    }

    protected function diagnostics(array $report): array
    {
        $diagnostics = [];
        foreach (self::rowsAt($report, key: 'issues') as $issue) {
            $diagnostics[] = [
                'line' => max(0, (int) ($issue['line'] ?? 1) - 1),
                'column' => max(0, (int) ($issue['column'] ?? 1) - 1),
                // A parse error opens with its own position, in a notation of
                // the compiler's ("0:1:20-19:20"); the row has the position.
                'message' => (string) preg_replace('/^Parse error at [\d:-]+: /', replacement: '', subject: (string) ($issue['message'] ?? '')),
                'code' => (string) ($issue['code'] ?? ''),
                'severity' => match ($issue['level'] ?? '') {
                    'error' => 1,
                    'warning' => 2,
                    'note' => 3,
                    default => 4,
                },
            ];
        }

        return $diagnostics;
    }

    private static function isRhp(string $path): bool
    {
        return str_ends_with($path, '.rhp') || str_ends_with($path, '.rade');
    }

    private function activeRhpFile(PluginApi $api): ?string
    {
        $file = $api->activeFile();
        if (null === $file || !self::isRhp($file)) {
            $api->flash($api->trans('%tool%: open an RHP file first', ['%tool%' => $this->name()]));

            return null;
        }

        return $file;
    }

    /** Lint, when the file parses fix it, and lint what is left — all under one slot. */
    private function fix(PluginApi $api, string $file): void
    {
        // The fix reads the file on disk: over unsaved edits it would fix the
        // last saved text, and that would then replace them.
        $unsaved = array_any($api->openBuffers()->files(), static fn (array $tab): bool => $tab['path'] === $file && $tab['dirty']);
        if ($unsaved) {
            $api->flash($api->trans('%tool%: save %file% before fixing it', ['%tool%' => $this->name(), '%file%' => basename($file)]), seconds: 4.0);
        }
        $binary = $unsaved ? null : $this->acquire($api);
        if (null === $binary) {
            return;
        }

        $before = $this->textBefore($api, $file);
        $this->report($api, $this->command($binary, $file), function (array $diagnostics) use ($api, $file, $binary, $before): void {
            if (in_array('parse-error', array_column($diagnostics, 'code'), strict: true)) {
                $this->release();
                $api->setDiagnostics($file, $diagnostics);
                $api->flash($api->trans('%tool%: %file% has a syntax error, so it was not fixed', ['%tool%' => $this->name(), '%file%' => basename($file)]), seconds: 4.0);

                return;
            }
            $this->report($api, [$binary, 'lint', '--no-case-change', '--format=json', $file], function () use ($api, $file, $binary, $before): void {
                $this->applyFormatted($api, $file, $before);
                $api->flash($api->trans('%tool%: fixed %file%', ['%tool%' => $this->name(), '%file%' => basename($file)]), seconds: 4.0);
                // A fixing run is silent about what it leaves, the names it was told to keep included.
                $this->report($api, $this->command($binary, $file), function (array $left) use ($api, $file): void {
                    $this->release();
                    $api->setDiagnostics($file, $left);
                });
            });
        });
    }

    /**
     * One run that holds the slot: its findings to $then, or the failure said and the slot freed.
     *
     * @param list<string> $command
     * @param Closure(list<array{line: int, message: string, severity?: int, column?: int, code?: string}>): void $then
     */
    private function report(PluginApi $api, array $command, Closure $then): void
    {
        $started = new AsyncProcess($command, $api->projectRoot(), timeout: AsyncProcess::INTERACTIVE_TOOL_TIMEOUT)->start(function (int $code, string $stdout) use ($api, $then): void {
            $report = Decoded::json($stdout);
            if (!$this->acceptsExitCode($code) || null === $report) {
                $this->release();
                $this->flashFailure($api, $code);

                return;
            }
            $then($this->diagnostics($report));
        });
        if (!$started) {
            $this->release();
            $api->flash($api->trans('%tool% could not be started', ['%tool%' => $this->name()]));
        }
    }
};
