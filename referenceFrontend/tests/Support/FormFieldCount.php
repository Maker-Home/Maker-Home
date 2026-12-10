<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * How many fields a form's views write, by the rule `RecordPagesTest` holds (its class header says it
 * whole), and which views are forms that open in a modal. It reads views given as their source by their
 * path under the views' folder, with Blade's comments removed (ViewMarkup::views), and reads no file
 * itself.
 */
final class FormFieldCount
{
    /**
     * The field components, each counting one wherever it stands, whatever it draws.
     *
     * @var list<string>
     */
    public const array FIELDS = ['field', 'choices', 'repeater', 'who-can-come', 'permissions', 'time-before'];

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

    /**
     * The directives that open a condition, of whose branches the largest counts.
     *
     * @var list<string>
     */
    private const array OPENS = ['if', 'unless', 'isset', 'switch', 'forelse'];

    /**
     * The directives that start another branch of the condition open.
     *
     * @var list<string>
     */
    private const array TURNS = ['elseif', 'else', 'case', 'default', 'empty'];

    /**
     * The directives that close a condition.
     *
     * @var list<string>
     */
    private const array CLOSES = ['endif', 'endunless', 'endisset', 'endswitch', 'endforelse'];

    /** An include; a directive of a condition, its name caught; or a tag opening or closing. */
    private const string TOKEN = '/@include(?:When|If)?\s*\(|@(endif|endunless|endisset|endswitch|endforelse|elseif|if|unless|isset|switch|forelse|else|case|default|empty)\b|<(\/?)([a-zA-Z][\w.:\-]*)/';

    /** The conditions the count does not read, which a form's views may not write until it is taught them. */
    private const string UNREAD = '/@(?:can|cannot|canany|auth|guest)\b|@empty\s*\(/';

    /** How far after an include its view's name is looked for. */
    private const int NAME_REACH = 400;

    /**
     * The groups written so far.
     */
    private int $groups = 0;

    /**
     * The branch being read at each level of the conditions open, its fields and its repeaters. The
     * first is the form itself.
     *
     * @var list<array{int, int}>
     */
    private array $reading = [[0, 0]];

    /**
     * The largest branch read so far of each condition open, its fields and its repeaters, one level
     * below {@see $reading}.
     *
     * @var list<array{int, int}>
     */
    private array $largest = [];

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
     * What one form writes, read from its view and every view it includes: its fields, its groups, the
     * repeaters a person adds rows to, and the views it read that write a condition the count does not
     * read.
     *
     * @param  array<string, string>  $views  Every view, by its path, its comments removed.
     * @param  string  $path  The form's view.
     * @return array{fields: int, groups: int, added: int, unread: list<string>}
     */
    public static function of(array $views, string $path): array
    {
        $count = new self($views);
        $count->read($path, []);
        $unread = array_values(array_filter($count->seen, static fn (string $view): bool => preg_match(self::UNREAD, self::source($views[$view])) === 1));

        $form = $count->reading[0] ?? [0, 0];

        return ['fields' => $form[0], 'groups' => $count->groups, 'added' => $form[1], 'unread' => $unread];
    }

    /**
     * Every form that opens in a modal: a view, not a component's nor the kit's, that writes
     * `<x-modal-page>` or marks an element `data-mh-modal-body` by hand.
     *
     * @param  array<string, string>  $views  Every view, by its path, its comments removed.
     * @return list<string> Their paths, in order.
     */
    public static function modalForms(array $views): array
    {
        $found = [];
        foreach ($views as $path => $blade) {
            if (str_starts_with($path, 'components/') || str_starts_with($path, 'features/') || str_starts_with($path, 'kit/')) {
                continue;
            }
            $text = self::source($blade);
            if (preg_match('/<x-modal-page\b/', $text) === 1 || str_contains($text, 'data-mh-modal-body')) {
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
     * Count one view at its place, and each view it includes at its own. A condition this view opens
     * and does not close is closed at its end.
     *
     * @param  string  $path  The view's path.
     * @param  list<\stdClass>  $outer  The fieldsets open around the include that reads it.
     */
    private function read(string $path, array $outer): void
    {
        if (! isset($this->views[$path]) || in_array($path, $this->seen, true)) {
            return;
        }
        $this->seen[] = $path;
        $text = self::source($this->views[$path]);
        $depth = count($this->largest);
        /** @var list<\stdClass> $own The fieldsets this view opened that are still open. */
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
            $directive = ($token[1][1] ?? -1) >= 0 ? $token[1][0] : '';
            if ($directive !== '') {
                $this->directive($directive, $depth);

                continue;
            }
            $name = $token[3][0] ?? '';
            $attributes = substr($text, $end, self::tagEnd($text, $end) - $end);
            if (($token[2][0] ?? '') === '/') {
                if ($name === 'fieldset') {
                    array_pop($own);
                }

                continue;
            }
            if (str_starts_with($name, 'x-')) {
                $kit = substr($name, 2);
                if (in_array($kit, self::FIELDS, true)) {
                    $this->one($kit === 'repeater');
                } elseif ($kit === 'card' || $kit === 'record-section') {
                    $this->groups++;
                }
            } elseif (in_array($name, ['input', 'select', 'textarea'], true)) {
                $typed = preg_match('/\btype="([a-z\-]+)"/', $attributes, $type) === 1;
                if (! ($name === 'input' && $typed && in_array($type[1], self::NOT_FIELDS, true))) {
                    $this->byHand([...$outer, ...$own]);
                }
            } elseif ($name === 'fieldset') {
                $own[] = (object) ['counted' => false];
            } elseif (in_array($name, self::GROUPS, true)) {
                $this->groups++;
            }
        }
        while (count($this->largest) > $depth) {
            $this->closeCondition();
        }
    }

    /**
     * Read a directive of a condition: open one, start its next branch, or close it, where this view
     * opened it.
     *
     * @param  string  $directive  The directive's name, without its `@`.
     * @param  int  $depth  How many conditions were open when this view started.
     */
    private function directive(string $directive, int $depth): void
    {
        if (in_array($directive, self::OPENS, true)) {
            $this->largest[] = [0, 0];
            $this->reading[] = [0, 0];
        } elseif (in_array($directive, self::TURNS, true) && count($this->largest) > $depth) {
            $this->endBranch();
            $this->reading[] = [0, 0];
        } elseif (in_array($directive, self::CLOSES, true) && count($this->largest) > $depth) {
            $this->closeCondition();
        }
    }

    /**
     * End the branch being read of the innermost condition: it is the largest so far where it has more
     * fields than every branch before it.
     */
    private function endBranch(): void
    {
        $branch = array_pop($this->reading) ?? [0, 0];
        $largest = array_pop($this->largest) ?? [0, 0];
        $this->largest[] = $branch[0] > $largest[0] ? $branch : $largest;
    }

    /**
     * Close the innermost condition: its largest branch counts toward the branch around it.
     */
    private function closeCondition(): void
    {
        $this->endBranch();
        $largest = array_pop($this->largest) ?? [0, 0];
        $around = array_pop($this->reading) ?? [0, 0];
        $this->reading[] = [$around[0] + $largest[0], $around[1] + $largest[1]];
    }

    /**
     * Count one field toward the branch being read.
     *
     * @param  bool  $repeater  Whether it is a repeater, whose rows a person adds.
     */
    private function one(bool $repeater = false): void
    {
        $branch = array_pop($this->reading) ?? [0, 0];
        $this->reading[] = [$branch[0] + 1, $branch[1] + ($repeater ? 1 : 0)];
    }

    /**
     * Count an input, a select or a text area written by hand: one for the innermost fieldset around it,
     * once, or one by itself outside every fieldset.
     *
     * @param  list<\stdClass>  $open  The fieldsets open around it.
     */
    private function byHand(array $open): void
    {
        $fieldset = $open === [] ? null : $open[array_key_last($open)];
        if ($fieldset === null) {
            $this->one();
        } elseif (! $fieldset->counted) {
            $fieldset->counted = true;
            $this->one();
        }
    }
}
