<?php

declare(strict_types=1);

namespace App\Support\Kit;

use App\Services\Admin\FormOutcome;
use Illuminate\Support\Arr;

/**
 * A set chosen from many, drawn as a line of pills (<x-pills-field>, `docs/reference/frontend.md`, Fields).
 *
 * Each pill holds the fields that send its thing, by its shape: `name[]` with its id where the line names
 * no other, or the fields a line of its own gives for each type of thing (an area, a tool), each with the
 * id written in for {@see ID}. Beside them each pill carries its words ({@see NAMES}) and its type
 * ({@see TYPES}), which the form's controller never reads, so a form drawn again from what was typed draws
 * its pills by name; and the line carries its shapes ({@see SHAPES}), so a thing picked with script off is
 * sent as one picked with script on.
 * With script off, a pill's remove mark and the line's add control are buttons of the form, which send it
 * with {@see FIELD} naming what was pressed: `remove <line> <id>` draws the form again without that pill,
 * and `add <line> <search>` keeps what was typed and opens the line's search page, `add <line> <search> <id>`
 * the search of the things within one record, as a program's instructors ({@see WITHIN})
 * ({@see FormOutcome::rowsChanged()}), each of whose results leads back to the form with the thing added
 * (App\Http\Controllers\Admin\Picks\AddPick).
 *
 *     Pills::removed(['categoryIds' => ['a', 'b'], 'mhPillNames' => ['categoryIds' => ['a' => 'Sewing', 'b' => 'Wood']]], 'categoryIds', 'a')
 */
final readonly class Pills
{
    /** The field the buttons send: `add <line> <search>`, `add <line> <search> <id>`, or `remove <line> <id>`. */
    public const string FIELD = 'mhPills';

    /** The group of each pill's words, by its line and its id. */
    public const string NAMES = 'mhPillNames';

    /** The group of each pill's type, by its line and its id, where its line names types. */
    public const string TYPES = 'mhPillTypes';

    /** The group of each line's shapes, as JSON, by its line. */
    public const string SHAPES = 'mhPillShapes';

    /** What a shape's field name and value carry where the thing's id goes. */
    public const string ID = '{id}';

    /** The session's key of the form a search page with script off leads back to: its address, its form and its line. */
    public const string BACK = 'mhPillsBack';

    /** The search pages, by the word an add control sends, each the address of the page that lists its things by name (routes/web/adminPicks.php). */
    public const array SEARCHES = [
        'certifications' => '/admin/picks/certifications',
        'categories' => '/admin/picks/categories',
        'agreements' => '/admin/picks/agreements',
        'places' => '/admin/picks/places',
        'fields' => '/admin/picks/program-fields',
        'items' => '/admin/picks/store-items',
        'lists' => '/admin/picks/mailing-lists',
        'roles' => '/admin/picks/roles',
        'areas' => '/admin/picks/areas',
        'admins' => '/admin/picks/global-admins',
        'people' => '/admin/picks/people',
        'instructors' => '/admin/picks/program-instructors',
    ];

    /** The field of a search page's address that names the record it searches within (a program, for its instructors). */
    public const string WITHIN = 'within';

    /** The search page's field that names the line it was opened for, with script off. */
    public const string FOR = 'for';

    /** A line's key: a field name of letters and digits. */
    private const string LINE = '[A-Za-z][A-Za-z0-9]{0,63}';

    /** An id of a thing: what the API's ids hold, or a field's token (`profileField:skills`). */
    public const string THING = '[A-Za-z0-9_:-]{1,64}';

    /**
     * The shape of a line that names none: one field, `<line>[]`, holding the id.
     *
     * @param  string  $line  The line's key.
     * @return array<string, list<array{0: string, 1: string}>> By type, '' for every type.
     */
    public static function plainShape(string $line): array
    {
        return ['' => [[$line.'[]', self::ID]]];
    }

    /**
     * The fields that send one thing, by its shape: each field name and value with its id written in.
     *
     * @param  array<string, list<array{0: string, 1: string}>>  $shapes  The line's shapes, by type.
     * @param  string  $type  The thing's type; '' where the line names none.
     * @param  string  $id  The thing's id.
     * @return list<array{0: string, 1: string}>
     */
    public static function fieldsOf(array $shapes, string $type, string $id): array
    {
        $shape = $shapes[$type] ?? $shapes[''] ?? [];

        return array_map(static fn (array $field): array => [str_replace(self::ID, $id, $field[0]), str_replace(self::ID, $id, $field[1])], $shape);
    }

    /**
     * What a press of a button of a line asks, sent with script off; null where it names none.
     *
     * @param  string|array<array-key, mixed>|null  $pressed  The field {@see FIELD} as it was sent; anything but a string names no press.
     * @return ?array{act: 'add'|'remove', line: string, of: string, within: ?string} `of` is the search's word for add, the thing's id for remove; `within` the record an add's search is within, if any.
     */
    public static function pressed(mixed $pressed): ?array
    {
        if (! is_string($pressed)) {
            return null;
        }
        if (preg_match('/^add ('.self::LINE.') ([a-z]{1,32})(?: ('.self::THING.'))?$/', $pressed, $add) === 1 && isset(self::SEARCHES[$add[2]])) {
            return ['act' => 'add', 'line' => $add[1], 'of' => $add[2], 'within' => ($add[3] ?? '') === '' ? null : $add[3]];
        }
        if (preg_match('/^remove ('.self::LINE.') ('.self::THING.')$/', $pressed, $remove) === 1) {
            return ['act' => 'remove', 'line' => $remove[1], 'of' => $remove[2], 'within' => null];
        }

        return null;
    }

    /**
     * What a form sent, as it is drawn again after a press of a pill's remove mark: the thing's fields, its
     * words and its type taken out.
     *
     * @param  array<array-key, mixed>  $input  What the form sent, without the forgery token.
     * @param  string  $line  The line's key.
     * @param  string  $id  The thing's id.
     * @return array<array-key, mixed>
     */
    public static function removed(array $input, string $line, string $id): array
    {
        $type = Arr::get($input, self::TYPES.'.'.$line.'.'.$id);
        foreach (self::fieldsOf(self::shapesSent($input, $line), is_string($type) ? $type : '', $id) as [$name, $value]) {
            $path = self::path($name);
            if (str_ends_with($name, '[]')) {
                $values = Arr::get($input, $path);
                Arr::set($input, $path, array_values(array_filter(is_array($values) ? $values : [], static fn (mixed $one): bool => $one !== $value)));
            } else {
                // A field keyed by the thing's id goes with everything under that key.
                $at = strpos($path.'.', '.'.$id.'.');
                Arr::forget($input, $at === false ? $path : substr($path, 0, $at + strlen($id) + 1));
            }
        }
        Arr::forget($input, self::NAMES.'.'.$line.'.'.$id);
        Arr::forget($input, self::TYPES.'.'.$line.'.'.$id);

        return $input;
    }

    /**
     * What a form kept as typed, with one thing picked on a search page added to a line: its fields, its
     * words and its type. A thing the line holds already is left as it is.
     *
     * @param  array<array-key, mixed>  $input  What the form sent, as it was kept.
     * @param  string  $line  The line's key.
     * @param  string  $id  The thing's id.
     * @param  string  $words  The thing's name.
     * @param  string  $type  The thing's type; '' where the line names none.
     * @return array<array-key, mixed>
     */
    public static function added(array $input, string $line, string $id, string $words, string $type): array
    {
        $names = Arr::get($input, self::NAMES.'.'.$line);
        if (is_array($names) && array_key_exists($id, $names)) {
            return $input;
        }
        foreach (self::fieldsOf(self::shapesSent($input, $line), $type, $id) as [$name, $value]) {
            $path = self::path($name);
            if (str_ends_with($name, '[]')) {
                $values = Arr::get($input, $path);
                Arr::set($input, $path, [...(is_array($values) ? array_values($values) : []), $value]);
            } else {
                Arr::set($input, $path, $value);
            }
        }
        Arr::set($input, self::NAMES.'.'.$line.'.'.$id, $words);
        if ($type !== '') {
            Arr::set($input, self::TYPES.'.'.$line.'.'.$id, $type);
        }

        return $input;
    }

    /**
     * The shapes a line sent, read from its JSON; the plain shape where it sent none that can be read.
     *
     * @param  array<array-key, mixed>  $input  What the form sent.
     * @param  string  $line  The line's key.
     * @return array<string, list<array{0: string, 1: string}>>
     */
    public static function shapesSent(array $input, string $line): array
    {
        $json = Arr::get($input, self::SHAPES.'.'.$line);
        $read = is_string($json) ? json_decode($json, true) : null;
        if (! is_array($read)) {
            return self::plainShape($line);
        }
        $shapes = [];
        foreach ($read as $type => $fields) {
            if (! is_array($fields)) {
                continue;
            }
            foreach ($fields as $field) {
                if (is_array($field) && is_string($field[0] ?? null) && is_string($field[1] ?? null) && preg_match('/^[A-Za-z][A-Za-z0-9]*(\[[A-Za-z0-9{}]*\])*$/', $field[0]) === 1) {
                    $shapes[(string) $type][] = [$field[0], $field[1]];
                }
            }
        }

        return $shapes === [] ? self::plainShape($line) : $shapes;
    }

    /**
     * A field's name as a dotted path, its last empty brackets left off: `access[tools][x][on]` is
     * `access.tools.x.on`, `categoryIds[]` is `categoryIds`.
     *
     * @param  string  $name  The field's name.
     */
    private static function path(string $name): string
    {
        $name = str_ends_with($name, '[]') ? substr($name, 0, -2) : $name;

        return (string) preg_replace('/\[([^\]]*)\]/', '.$1', $name);
    }
}
