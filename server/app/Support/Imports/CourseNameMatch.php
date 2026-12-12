<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Contracts\Events\CourseRepository;

/**
 * Which course an imported event is a class of, worked out from its title alone (docs/design.md MIG-6,
 * EVT-1): no map is drawn by anyone and none is kept. The rule is taken where the design is silent, for a
 * source whose events are each one occurrence under a title of its own that commonly carries the course's
 * name with a qualifier beside it, such as a date, a session or an audience.
 *
 * A name is normalized: Unicode NFKC, lower case, each apostrophe (U+0027, U+2019, U+02BC) removed, each
 * `&` read as ` and `, every run of characters that are not a letter or a digit made one space, and the
 * outer spaces trimmed. A name that normalizes to nothing matches nothing. The courses compared are the
 * courses in use, never a retired one. Only a whole name makes a class: the courses whose normalized name
 * equals the whole title's are the courses it matches, exactly one making the event a class of it and more
 * than one leaving it a general event. A part is not the name, since a title commonly names another course
 * beside its own, as a prerequisite or a next step, and a class of the wrong course would sell at its price
 * and grant its certification. So only where the whole title matches none, the title is cut at each
 * separator (a hyphen, an en dash or an em dash with a space before or after it, a colon, a vertical bar,
 * an opening or closing bracket or parenthesis, a comma), and the courses whose normalized name equals any
 * part's are the courses its title holds the name of, which the run lists for an admin and which make
 * nothing. Tags are never used: a tag commonly marks a type of event, not which course.
 *
 * @phpstan-type Matches array{whole: array<string, string>, inParts: array<string, string>}
 */
final readonly class CourseNameMatch
{
    /** Where a title is cut into parts at the second step. */
    private const string SEPARATORS = '/\s[-\x{2013}\x{2014}]|[-\x{2013}\x{2014}]\s|[:|\[\]\(\),]/u';

    /**
     * @param  CourseRepository  $courses  The courses in use, by name.
     */
    public function __construct(private CourseRepository $courses) {}

    /**
     * The courses in use an event's title matches, by the rule above.
     *
     * @param  ?string  $title  The event's title; null for none, which matches nothing.
     * @return Matches Each course's name by its public id: those the whole title matches, and, only where
     *                 it matches none, those whose name a part of it holds.
     */
    public function of(?string $title): array
    {
        return $this->ofEach([$title])[0];
    }

    /**
     * The courses in use each of some titles matches, by the rule above, with one read of the courses.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, ?string>  $titles  The events' titles; null for none, which matches nothing.
     * @return array<TKey, Matches> By the titles' keys.
     */
    public function ofEach(array $titles): array
    {
        $byName = [];
        if ($titles !== []) {
            foreach ($this->courses->listNamesInUse() as $id => $name) {
                $normal = self::normalized($name);
                if ($normal !== '') {
                    $byName[$normal][$id] = $name;
                }
            }
        }
        $matches = [];
        foreach ($titles as $key => $title) {
            $matches[$key] = self::among($byName, $title);
        }

        return $matches;
    }

    /**
     * The courses one title matches, among the courses in use by their normalized names.
     *
     * @param  array<string, array<string, string>>  $byName  Each normalized name's courses, each name by its public id.
     * @param  ?string  $title  The title.
     * @return Matches
     */
    private static function among(array $byName, ?string $title): array
    {
        if ($title === null || self::normalized($title) === '') {
            return ['whole' => [], 'inParts' => []];
        }
        $whole = $byName[self::normalized($title)] ?? [];
        if ($whole !== []) {
            return ['whole' => $whole, 'inParts' => []];
        }
        $found = [];
        foreach (preg_split(self::SEPARATORS, $title) ?: [] as $part) {
            $found += $byName[self::normalized($part)] ?? [];
        }

        return ['whole' => [], 'inParts' => $found];
    }

    /**
     * Whether two names are the same words in any order, each as it is compared ({@see normalized()}): the
     * dashes and punctuation that join a group's prefix to its rest are no words, so "Orientation - Drill
     * Press" and "Drill Press Orientation" are the same words, and a word more or less on either side is
     * not. A name that is nothing as it is compared is the same words as nothing.
     *
     * @param  string  $a  One name.
     * @param  string  $b  The other.
     */
    public static function sameWords(string $a, string $b): bool
    {
        $words = static function (string $name): array {
            $normal = self::normalized($name);
            $list = $normal === '' ? [] : explode(' ', $normal);
            sort($list);

            return $list;
        };
        $first = $words($a);

        return $first !== [] && $first === $words($b);
    }

    /**
     * A name as it is compared.
     *
     * @param  string  $name  The name.
     */
    public static function normalized(string $name): string
    {
        $name = \Normalizer::normalize($name, \Normalizer::FORM_KC);
        if (! is_string($name)) {
            return '';
        }
        $name = str_replace(["'", "\u{2019}", "\u{02BC}"], '', mb_strtolower($name));
        $name = preg_replace('/[^\p{L}\p{N}]+/u', ' ', str_replace('&', ' and ', $name)) ?? '';

        return trim($name);
    }
}
