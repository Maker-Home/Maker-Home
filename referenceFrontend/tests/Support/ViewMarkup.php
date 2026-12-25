<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The markup of the frontend's views as the walking tests of the kit read it: every view's source with its Blade
 * comments removed, the tags in it, each tag's classes and attributes, and the words a button shows
 * (`codingStandards.md`, Pages).
 *
 * A tag is read up to its own `>`: one inside quotes, inside an echo, inside parentheses or in `->` and `=>` does not
 * end it, so a tag that carries Blade is read whole.
 */
final class ViewMarkup
{
    /**
     * Every view, by its path under the views' folder, with its Blade comments removed, in order of path.
     *
     * @param  string  $folder  The views' folder.
     * @return array<string, string>
     */
    public static function views(string $folder): array
    {
        $views = [];
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $file) {
            if ($file instanceof \SplFileInfo && str_ends_with($file->getFilename(), '.blade.php')) {
                $views[substr($file->getPathname(), strlen($folder) + 1)] = self::withoutComments((string) file_get_contents($file->getPathname()));
            }
        }
        ksort($views);

        return $views;
    }

    /**
     * A view's source with its Blade comments removed, the lines kept so that a place can still be told.
     *
     * @param  string  $blade  The view's source.
     */
    public static function withoutComments(string $blade): string
    {
        return (string) preg_replace_callback('/\{\{--.*?--\}\}/s', static fn (array $comment): string => str_repeat("\n", substr_count($comment[0], "\n")), $blade);
    }

    /**
     * The tags of a view, opening and closing, in order.
     *
     * @param  string  $blade  The view's source, its comments removed.
     * @return list<array{name: string, attributes: string, closing: bool, selfClosing: bool, start: int, end: int}>
     */
    public static function tags(string $blade): array
    {
        $tags = [];
        $length = strlen($blade);
        $at = 0;
        while (($open = strpos($blade, '<', $at)) !== false) {
            $at = $open + 1;
            if (preg_match('#\G(/?)([A-Za-z][\w.:-]*)#', $blade, $name, 0, $at) !== 1) {
                continue;
            }
            $end = self::tagEnd($blade, $at + strlen($name[0]), $length);
            if ($end === null) {
                break;
            }
            $attributes = substr($blade, $at + strlen($name[0]), $end - $at - strlen($name[0]));
            $tags[] = [
                'name' => strtolower($name[2]),
                'attributes' => $attributes,
                'closing' => $name[1] === '/',
                'selfClosing' => str_ends_with(rtrim($attributes), '/'),
                'start' => $open,
                'end' => $end + 1,
            ];
            $at = $end + 1;
        }

        return $tags;
    }

    /**
     * The classes a tag's attributes give it: the words of `class` and of `@class`, an echo's expression
     * left out but its quoted words read.
     *
     * @param  string  $attributes  The tag's attributes.
     * @return list<string>
     */
    public static function classes(string $attributes): array
    {
        $classes = [];
        if (preg_match('/(?<![\w:-])class="([^"]*)"/', $attributes, $class) === 1) {
            $plain = (string) preg_replace('/\{\{.*?\}\}|\{!!.*?!!\}/s', ' ', $class[1]);
            preg_match_all('/\'([\w -]+)\'/', $class[1], $quoted);
            $classes = [...preg_split('/\s+/', trim($plain), -1, PREG_SPLIT_NO_EMPTY) ?: [], ...self::words($quoted[1])];
        }
        if (preg_match_all('/(?:@class|:class|->class)\s*=?\s*\(?\s*"?\[(.*?)\]/s', $attributes, $computed) > 0) {
            foreach ($computed[1] as $list) {
                preg_match_all('/\'([\w -]+)\'/', $list, $quoted);
                $classes = [...$classes, ...self::words($quoted[1])];
            }
        }

        return array_values(array_unique($classes));
    }

    /**
     * The value of one attribute as written, or null where the tag does not carry it. A bound attribute
     * (`:name`) is given with its expression, marked as bound.
     *
     * @param  string  $attributes  The tag's attributes.
     * @param  string  $name  The attribute's name.
     * @return ?array{value: string, bound: bool}
     */
    public static function attribute(string $attributes, string $name): ?array
    {
        if (preg_match('/(?<![\w:-])(:?)'.preg_quote($name, '/').'="([^"]*)"/', $attributes, $found) !== 1) {
            return null;
        }

        return ['value' => $found[2], 'bound' => $found[1] === ':'];
    }

    /**
     * The words a tag's content shows, from the end of its opening tag to the next closing tag of the
     * same name, with the tags inside, Blade's directives and echoes that cannot be read removed. An echo
     * that is a quoted string or a class's constant is read. Null where the words are worked out when the
     * page is drawn.
     *
     * @param  string  $blade  The view's source, its comments removed.
     * @param  list<array{name: string, attributes: string, closing: bool, selfClosing: bool, start: int, end: int}>  $tags  Its tags.
     * @param  int  $index  The opening tag's place in the list.
     * @param  array<string, string>  $imports  The classes the view names, by their short names.
     */
    public static function content(string $blade, array $tags, int $index, array $imports): ?string
    {
        $opening = $tags[$index];
        $text = '';
        $from = $opening['end'];
        for ($next = $index + 1; $next < count($tags); $next++) {
            $text .= substr($blade, $from, $tags[$next]['start'] - $from);
            $from = $tags[$next]['end'];
            if ($tags[$next]['closing'] && $tags[$next]['name'] === $opening['name']) {
                break;
            }
        }
        $text = trim((string) preg_replace('/@(?:if|elseif|else|endif|unless|endunless|isset|endisset|can|endcan|php|endphp)\b(?:\s*\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\))?/', ' ', $text));
        if (str_starts_with($text, '{{')) {
            $close = strpos($text, '}}');
            $words = $close === false ? [] : self::strings(substr($text, 2, $close - 2), $imports);

            return $words === [] ? null : $words[0];
        }

        return (string) preg_replace('/\{\{.*?\}\}|\{!!.*?!!\}/s', ' ', $text);
    }

    /**
     * The words a PHP expression of a view can give: each quoted string in it that starts with a capital
     * letter, and each class's constant it names whose value does. Empty where it gives none that can be
     * read before the page is drawn.
     *
     * @param  string  $expression  The expression.
     * @param  array<string, string>  $imports  The classes the view names, by their short names.
     * @return list<string>
     */
    public static function strings(string $expression, array $imports): array
    {
        preg_match_all('/\'((?:[^\'\\\\]|\\\\.)*)\'|"([^"$]*)"|(\\\\?[A-Z][\w\\\\]*)::([A-Z][A-Z0-9_]*)\b/', $expression, $found, PREG_SET_ORDER);
        $strings = [];
        foreach ($found as $match) {
            $quoted = $match[1] ?? '';
            if (($match[3] ?? '') !== '') {
                $class = ltrim($match[3], '\\');
                $class = $imports[$class] ?? $class;
                $constant = $class.'::'.($match[4] ?? '');
                $value = defined($constant) ? constant($constant) : null;
                $text = is_string($value) ? $value : '';
            } else {
                $text = $quoted !== '' ? stripslashes($quoted) : ($match[2] ?? '');
            }
            if (preg_match('/^\W*[A-Z]/', $text) === 1) {
                $strings[] = $text;
            }
        }

        return $strings;
    }

    /**
     * The classes a view names by a short name, from its `@use` and its `use` lines.
     *
     * @param  string  $blade  The view's source.
     * @return array<string, string> The class's full name, by the name the view gives it.
     */
    public static function imports(string $blade): array
    {
        $imports = [];
        preg_match_all('/@use\(\s*\'([\w\\\\]+)\'(?:\s*,\s*\'(\w+)\')?\s*\)|\buse\s+([\w\\\\]+)(?:\s+as\s+(\w+))?\s*;/', $blade, $found, PREG_SET_ORDER);
        foreach ($found as $use) {
            $class = ltrim(($use[1] ?? '') !== '' ? $use[1] : ($use[3] ?? ''), '\\');
            $alias = ($use[2] ?? '') !== '' ? $use[2] : (($use[4] ?? '') !== '' ? $use[4] : substr((string) strrchr('\\'.$class, '\\'), 1));
            $imports[$alias] = $class;
        }

        return $imports;
    }

    /**
     * Where a tag that opens at `$from` ends: its `>`, outside quotes, echoes and parentheses, and not
     * part of `->` or `=>`. Null where the view ends first.
     *
     * @param  string  $blade  The view's source.
     * @param  int  $from  Just after the tag's name.
     * @param  int  $length  The source's length.
     */
    private static function tagEnd(string $blade, int $from, int $length): ?int
    {
        $quote = null;
        $depth = 0;
        for ($at = $from; $at < $length; $at++) {
            $char = $blade[$at];
            if (substr($blade, $at, 2) === '{{' || substr($blade, $at, 3) === '{!!') {
                $close = strpos($blade, $blade[$at + 1] === '!' ? '!!}' : '}}', $at);
                if ($close === false) {
                    return null;
                }
                $at = $close + 1;
            } elseif ($quote !== null) {
                $quote = $char === $quote ? null : $quote;
            } elseif ($char === '"' || ($char === '\'' && $depth > 0)) {
                $quote = $char;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($char === '>' && $depth === 0 && $at > 0 && $blade[$at - 1] !== '-' && $blade[$at - 1] !== '=') {
                return $at;
            }
        }

        return null;
    }

    /**
     * The words of quoted class lists, each split.
     *
     * @param  list<string>  $lists  The quoted lists.
     * @return list<string>
     */
    private static function words(array $lists): array
    {
        $words = [];
        foreach ($lists as $list) {
            $words = [...$words, ...preg_split('/\s+/', trim($list), -1, PREG_SPLIT_NO_EMPTY) ?: []];
        }

        return $words;
    }
}
