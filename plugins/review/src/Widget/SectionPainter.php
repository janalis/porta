<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Widget;

use Porta\DiffPlugin\DiffHighlights;
use Porta\DiffPlugin\Widget\DiffViewRenderer;
use Porta\I18n\Translator;
use Porta\ReviewPlugin\Model\ChangedFile;
use Porta\Support\AnsiText;
use Porta\Ui\Glyphs;
use Porta\Ui\Role;
use Porta\Ui\Theme\Styles;
use Porta\Widget\Render\FieldBox;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Tempest\Highlight\TerminalTheme;

/**
 * Draws the rows of the changeset pane that are on screen. A file's syntax
 * colours are worked out when its first row is drawn and kept for as long as
 * it is near: a changeset of a thousand files opens for the price of the few
 * the screen shows.
 */
final class SectionPainter
{
    /** Files whose colours are kept once they have left the screen. */
    private const int KEPT = 16;

    /** The columns a header's fold mark takes, before the name. */
    public const int MARK_COLS = 3;

    private readonly DiffHighlights $highlights;

    /** @var array<string, array<string, string>> by path, the one drawn longest ago first */
    private array $coloured = [];

    /** @var array<string, DiffViewRenderer> this frame's, by path */
    private array $renderers = [];

    public function __construct(
        private readonly Translator $translator,
        private readonly Styles $styles,
        ?TerminalTheme $theme = null,
    ) {
        $this->highlights = new DiffHighlights($theme);
    }

    /** The theme or the files changed: every colour is worked out again. */
    public function forget(): void
    {
        $this->coloured = [];
        $this->highlights->refreshTheme();
    }

    /** A frame is drawn: let go of the files it did not need. */
    public function settle(): void
    {
        $drawn = \count($this->renderers);
        $this->coloured = \array_slice($this->coloured, -($drawn + self::KEPT), preserve_keys: true);
        $this->renderers = [];
    }

    public function draw(ReviewSection $section, ReviewRow $row, int $width, int $hScroll, bool $wrap): string
    {
        $text = match ($row->kind) {
            RowKind::Header => $this->header($section, $width),
            RowKind::Gap => $this->styles->of(Role::Hunk)->apply(AnsiText::truncate(' '.$row->text, $width, pad: true)),
            RowKind::Code => null === $section->file ? '' : $this->code($section->file, $row, $width, $hScroll, $wrap),
            RowKind::Talk => $this->styles->format($row->text),
            RowKind::Note => $this->styles->of(Role::Dim)->apply(' '.$row->text),
            RowKind::Blank => '',
        };

        return AnsiText::truncate($text, $width, pad: true);
    }

    /** The columns the Viewed box takes at the end of $section's header; 0 where it has none, or no room for one. */
    public function viewedWidth(ReviewSection $section, int $width): int
    {
        if (!$section->isChange()) {
            return 0;
        }
        $wanted = FieldBox::CHECKBOX_WIDTH + 2 + AnsiUtils::visibleWidth($this->translator->trans('Viewed'));

        return $width >= ($wanted + 16) ? $wanted : 0;
    }

    private function header(ReviewSection $section, int $width): string
    {
        $bar = $this->styles->of(Role::HeaderBar);
        $mark = ' '.($section->collapsed ? Glyphs::COLLAPSED : Glyphs::EXPANDED).' ';
        $file = $section->file;
        if (null === $file) {
            $name = $this->styles
                ->of(Role::Emphasis)
                ->withBold()
                ->apply($this->translator->trans('Conversation (%count%)', ['%count%' => \count($section->conversation)]));

            return $bar->apply(AnsiText::truncate($mark.$name, $width, pad: true));
        }
        $viewed = $this->viewedWidth($section, $width);
        $end = !$section->isChange() ? '' : '  '.self::counts($file, $this->styles).'  '.($viewed > 0 ? FieldBox::checkbox($section->viewed).' '.$this->translator->trans('Viewed').' ' : '');
        $room = $width - AnsiUtils::visibleWidth($end);

        return $bar->apply(AnsiText::truncate($mark.$this->name($file), \max(0, $room), pad: true).$end);
    }

    /** The path — its folder dim, its name not — and where it came from. */
    private function name(ChangedFile $file): string
    {
        // Cleaned first: oneLine() can shorten it, and the cut is an offset into it.
        $path = AnsiText::oneLine($file->path);
        $cut = (int) \strrpos('/'.$path, needle: '/');
        $from = null === $file->oldPath ? '' : ' '.Glyphs::RENAME_FROM.' '.AnsiText::oneLine($file->oldPath);

        return (
            $this->styles->of(Role::Dim)->apply(\substr($path, offset: 0, length: $cut))
            .$this->styles
                ->of(Role::Emphasis)
                ->withBold()
                ->apply(\substr($path, $cut))
            .$this->styles->of(Role::Dim)->apply($from)
        );
    }

    /** `+5 -3`, each in its colour. */
    public static function counts(ChangedFile $file, Styles $styles): string
    {
        return $styles->of(Role::Added)->apply('+'.$file->added).' '.$styles->of(Role::Deleted)->apply('-'.$file->deleted);
    }

    private function code(ChangedFile $file, ReviewRow $row, int $width, int $hScroll, bool $wrap): string
    {
        // Never focused and with no cursor of its own: the pane's caret is
        // shaded over the band.
        $this->renderers[$file->path] ??= new DiffViewRenderer(
            $file->diff,
            $this->colours($file),
            $hScroll,
            cursor: -1,
            anchor: null,
            focused: false,
            charSel: null,
            styles: $this->styles,
            expandable: false,
            wrap: $wrap,
        );

        return null === $row->diff ? '' : $this->renderers[$file->path]->segments(-1, $row->diff, $width, $row->segment + 1)[$row->segment] ?? '';
    }

    /** @return array<string, string> */
    private function colours(ChangedFile $file): array
    {
        $key = $file->path."\0".$file->fingerprint;
        $colours = $this->coloured[$key] ?? $this->highlights->of($file->diff, $file->path);
        // Last again: the one drawn most recently is the last to be let go.
        unset($this->coloured[$key]);

        $this->coloured[$key] = $colours;

        return $colours;
    }
}
