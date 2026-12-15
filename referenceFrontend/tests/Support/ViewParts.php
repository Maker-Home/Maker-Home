<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Support\Admin\Lists\ListBar;

/**
 * The parts of the frontend's views as the walking tests read them (docs/codingStandards.md, Pages: a press
 * acts in place): a view as markup, the ids its targets name and the ids it draws as parts. A target or a
 * part written as an echo the check cannot read is read as {@see BLANK}, and names nothing.
 */
final class ViewParts
{
    /** What an echo or a directive's arguments are read as: no id. */
    public const string BLANK = "\u{1}";

    /**
     * A view as markup: its comments and its PHP blocks removed, each echo and each directive's
     * arguments read as nothing, so a `>` inside them never ends a tag. A target written as a constant of
     * a class of the frontend is first written out as its value.
     *
     * @param  string  $source  The view.
     */
    public static function markup(string $source): string
    {
        $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);
        $source = (string) preg_replace('/@php\b(?!\s*\().*?@endphp/s', '', $source);
        $constant = static function (array $named): ?string {
            $name = ltrim($named[1], '\\').'::'.$named[2];

            return defined($name) && is_string(constant($name)) ? constant($name) : null;
        };
        $source = (string) preg_replace_callback('/\{\{\s*(\\\\?App\\\\[\w\\\\]+)::([A-Z][A-Z0-9_]*)\s*\}\}/', static fn (array $named): string => $constant($named) ?? $named[0], $source);
        $source = (string) preg_replace_callback('/\s:target="(\\\\?App\\\\[\w\\\\]+)::([A-Z][A-Z0-9_]*)"/', static fn (array $named): string => ($value = $constant($named)) === null ? $named[0] : ' target="'.$value.'"', $source);
        $source = (string) preg_replace('/\{\{.*?\}\}|\{!!.*?!!\}/s', self::BLANK, $source);

        return (string) preg_replace('/(@\w+)\s*(\((?:[^()]++|(?2))*\))/', '$1('.self::BLANK.')', $source);
    }

    /**
     * The ids a view's targets name, where they are written as text or as a constant of a class. A link's
     * own `target` that names a browsing context, such as `_blank` for a new tab, names no part.
     *
     * @param  string  $source  The view.
     * @return list<string>
     */
    public static function targetsNamed(string $source): array
    {
        $ids = [];
        preg_match_all('/\s(?:data-mh-target|target)="([^"]*)"/', self::markup($source), $named);
        foreach ($named[1] as $value) {
            if (! str_contains($value, self::BLANK) && ! str_starts_with($value, '_')) {
                $ids = [...$ids, ...preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: []];
            }
        }

        return $ids;
    }

    /**
     * The ids a view draws as parts: an element with an id and data-mh-part, a card's or a side's
     * `part`, the list's bar, and the list's results.
     *
     * @param  string  $source  The view.
     * @return list<string>
     */
    public static function partsDrawn(string $source): array
    {
        $markup = self::markup($source);
        $ids = [];
        preg_match_all('/<[a-z][\w.:-]*\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i', $markup, $tags);
        foreach ($tags[0] as $tag) {
            if (preg_match('/^<x-(?:card|feature::sessions\.register\.side|page-header|record-head)\b/', $tag) === 1 && preg_match('/\spart="([^"'.self::BLANK.']+)"/', $tag, $part) === 1) {
                $ids[] = $part[1];
            } elseif (preg_match('/^<x-list-bar(?=[\s>\/])/', $tag) === 1) {
                $ids[] = ListBar::PART;
            } elseif (preg_match('/^<x-list-bar\.results(?=[\s>\/])/', $tag) === 1) {
                $ids[] = ListBar::RESULTS;
            } elseif (preg_match('/\sdata-mh-part(?=[\s>])/', $tag) === 1 && preg_match('/\sid="([^"'.self::BLANK.']+)"/', $tag, $id) === 1) {
                $ids[] = $id[1];
            }
        }

        return $ids;
    }
}
