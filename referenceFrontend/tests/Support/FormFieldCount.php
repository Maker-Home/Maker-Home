<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * How many fields a form's views write, by the rule `RecordPagesTest` holds (its class header says it
 * whole), and which views are forms that Edit opens. It reads views given as their source by their path
 * under the views' folder, with Blade's comments removed (ViewMarkup::views), and reads no file itself.
 */
final class FormFieldCount
{
    /**
     * The field components, each counting one wherever it stands, whatever it draws.
     *
     * @var list<string>
     */
    public const array FIELDS = ['field', 'choices', 'photo-field', 'repeater', 'who-can-come', 'permissions'];

    /**
     * The tags written by hand that head a group of fields.
     *
     * @var list<string>
     */
    private const array GROUPS = ['legend', 'h2', 'h3', 'h4'];

    /**
     * The types of an input that is no field: a hidden one and the buttons.
     *
     * @var list<string>
     */
    private const array NOT_FIELDS = ['hidden', 'submit', 'button', 'reset', 'image'];

    /** An include, or a tag opening or closing. */
    private const string TOKEN = '/@include(?:When|If)?\s*\(|<(\/?)([a-zA-Z][\w.:\-]*)/';

    /** How far after an include its view's name is looked for. */
    private const int NAME_REACH = 400;

    /**
     * The fields written so far.
     */
    private int $fields = 0;

    /**
     * The groups written so far.
     */
    private int $groups = 0;

    /**
     * The repeaters written so far: the rows a person adds.
     */
    private int $repeaters = 0;

    /**
     * The fields after the first inside one element of the class row.
     */
    private int $shared = 0;

    /**
     * The views read so far, each read once, at its first place.
     *
     * @var list<string>
     */
    private array $seen = [];

    /**
     * @param  array<string, string>  $views  Every view, by its path under the views' folder, its comments removed.
     */
    private function __construct(private readonly array $views) {}

    /**
     * What one form writes, read from its view and every view it includes.
     *
     * @param  array<string, string>  $views  Every view, by its path, its comments removed.
     * @param  string  $path  The form's view.
     * @return array{fields: int, groups: int, rows: int, added: int}
     */
    public static function of(array $views, string $path): array
    {
        $count = new self($views);
        $count->read($path, []);

        return ['fields' => $count->fields, 'groups' => $count->groups, 'rows' => $count->fields - $count->shared, 'added' => $count->repeaters];
    }

    /**
     * Every form an Edit opens: a view, not a component's nor the kit's, that writes `<x-modal-page>`
     * whose `save` says Save, may say Save or cannot be read, or that writes a form with a button that
     * says Save.
     *
     * @param  array<string, string>  $views  Every view, by its path, its comments removed.
     * @return list<string> Their paths, in order.
     */
    public static function editForms(array $views): array
    {
        $found = [];
        foreach ($views as $path => $blade) {
            if (str_starts_with($path, 'components/') || str_starts_with($path, 'kit/')) {
                continue;
            }
            $text = self::source($blade);
            if (preg_match('/<x-modal-page\b/', $text, $modal, PREG_OFFSET_CAPTURE) === 1) {
                $from = $modal[0][1] + strlen($modal[0][0]);
                $attributes = substr($text, $from, self::tagEnd($text, $from) - $from);
                $read = preg_match('/(?<![\w\-])(:?)save="([^"]*)"/', $attributes, $save) === 1;
                if (! $read || str_contains($save[2], 'Save') || ($save[1] === ':' && ! str_contains($save[2], '\''))) {
                    $found[] = $path;
                }
            } elseif (preg_match('/<form\b/', $text) === 1 && preg_match('/<x-button\b[^>]*>\s*Save\s*<\/x-button>/', $text) === 1) {
                $found[] = $path;
            }
        }
        sort($found);

        return $found;
    }

    /**
     * A view's source as it is counted: its `@php` blocks removed, the lines kept.
     *
     * @param  string  $blade  The view's source, its comments removed.
     */
    private static function source(string $blade): string
    {
        return (string) preg_replace_callback('/@php\b(?!\s*\().*?@endphp/s', static fn (array $block): string => str_repeat("\n", substr_count($block[0], "\n")), $blade);
    }

    /**
     * Just past the `>` that ends a tag whose attributes start at `$at`, reading quotes, echoes and
     * brackets whole; the source's length where none ends it.
     *
     * @param  string  $text  The view's source.
     * @param  int  $at  Where the tag's attributes start.
     */
    private static function tagEnd(string $text, int $at): int
    {
        $depth = 0;
        $quote = null;
        $length = strlen($text);
        for ($i = $at; $i < $length; $i++) {
            $char = $text[$i];
            if ($quote !== null) {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === $quote) {
                    $quote = null;
                }
            } elseif ($char === '"' || $char === '\'') {
                $quote = $char;
            } elseif (str_contains('({[', $char)) {
                $depth++;
            } elseif (str_contains(')}]', $char)) {
                $depth = max(0, $depth - 1);
            } elseif ($char === '>' && $depth === 0 && $i > 0 && ! str_contains('-=', $text[$i - 1])) {
                return $i + 1;
            }
        }

        return $length;
    }

    /**
     * Count one view at its place, and each view it includes at its own.
     *
     * @param  string  $path  The view's path.
     * @param  list<\stdClass>  $outer  The elements open around the include that reads it.
     */
    private function read(string $path, array $outer): void
    {
        if (! isset($this->views[$path]) || in_array($path, $this->seen, true)) {
            return;
        }
        $this->seen[] = $path;
        $text = self::source($this->views[$path]);
        /** @var list<\stdClass> $own The elements this view opened that are still open. */
        $own = [];
        preg_match_all(self::TOKEN, $text, $tokens, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($tokens as $token) {
            $end = $token[0][1] + strlen($token[0][0]);
            if (str_starts_with($token[0][0], '@include')) {
                if (preg_match("/'([\\w.\\-]+)'/", substr($text, $end, self::NAME_REACH), $named) === 1) {
                    $this->read(str_replace('.', '/', $named[1]).'.blade.php', [...$outer, ...$own]);
                }

                continue;
            }
            $name = $token[2][0] ?? '';
            $attributes = substr($text, $end, self::tagEnd($text, $end) - $end);
            if (($token[1][0] ?? '') === '/') {
                if ($name === 'fieldset' || $name === 'div') {
                    for ($i = count($own) - 1; $i >= 0; $i--) {
                        if (($own[$i]->is === 'fieldset') === ($name === 'fieldset')) {
                            $own = array_slice($own, 0, $i);
                            break;
                        }
                    }
                }

                continue;
            }
            if (str_starts_with($name, 'x-')) {
                $kit = substr($name, 2);
                if (in_array($kit, self::FIELDS, true)) {
                    $this->one([...$outer, ...$own]);
                    $this->repeaters += $kit === 'repeater' ? 1 : 0;
                } elseif ($kit === 'card' || $kit === 'record-section') {
                    $this->groups++;
                }
            } elseif (in_array($name, ['input', 'select', 'textarea'], true)) {
                $typed = preg_match('/\btype="([a-z\-]+)"/', $attributes, $type) === 1;
                if (! ($name === 'input' && $typed && in_array($type[1], self::NOT_FIELDS, true))) {
                    $this->byHand([...$outer, ...$own]);
                }
            } elseif ($name === 'fieldset') {
                $own[] = (object) ['is' => 'fieldset', 'counted' => false, 'held' => 0];
            } elseif ($name === 'div') {
                $classed = preg_match('/\bclass="([^"]*)"/', $attributes, $class) === 1;
                $row = $classed && in_array('row', preg_split('/\s+/', trim($class[1])) ?: [], true);
                $own[] = (object) ['is' => $row ? 'row' : 'div', 'counted' => false, 'held' => 0];
            } elseif (in_array($name, self::GROUPS, true)) {
                $this->groups++;
            }
        }
    }

    /**
     * Count one field, and one more after the first in the row that holds it.
     *
     * @param  list<\stdClass>  $open  The elements open around it.
     */
    private function one(array $open): void
    {
        $this->fields++;
        foreach (array_reverse($open) as $element) {
            if ($element->is === 'row') {
                $element->held++;
                $this->shared += $element->held > 1 ? 1 : 0;

                return;
            }
        }
    }

    /**
     * Count an input, a select or a text area written by hand: one for the innermost fieldset around it,
     * once, or one by itself outside every fieldset.
     *
     * @param  list<\stdClass>  $open  The elements open around it.
     */
    private function byHand(array $open): void
    {
        foreach (array_reverse($open) as $element) {
            if ($element->is === 'fieldset') {
                if (! $element->counted) {
                    $element->counted = true;
                    $this->one($open);
                }

                return;
            }
        }
        $this->one($open);
    }
}
