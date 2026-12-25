<?php

declare(strict_types=1);

namespace App\Support\Kit;

use App\Services\Admin\FormOutcome;
use Illuminate\Support\Arr;

/**
 * A list of like rows a person adds to and removes from (<x-repeater>, `docs/reference/frontend.md`, Rows a person adds):
 * "+ Add <thing>" under the rows and Remove on each are buttons of the form, which public/assets/repeater.js
 * acts on in place. With script off either one sends the form back, with this field naming what was
 * pressed, and the form's controller saves nothing: it draws the form again with what was typed and one
 * row more, or one row less ({@see FormOutcome::rowsChanged()}).
 *
 *     Repeater::changed(['prices' => [0 => ['amount' => '5']]], 'add prices')  // adds the empty row 1 => []
 */
final readonly class Repeater
{
    /** The field the buttons send: `add <name>`, or `remove <name> <place>`. */
    public const string FIELD = 'mhRepeater';

    /** The text the template of an empty row carries where its place goes, which the script replaces. */
    public const string PLACE = '__place__';

    /** The same, for a list drawn inside a row of another, so the outer list's Add leaves it for the inner list's own. */
    public const string INNER_PLACE = '__inner__';

    /** A press of Add: the rows' field name, dotted where the list is inside a row of another. */
    private const string ADD = '/^add ([A-Za-z][A-Za-z0-9]*(?:\.\d{1,4}\.[A-Za-z][A-Za-z0-9]*)*)$/';

    /** A press of Remove: the rows' field name, dotted as for Add, and the row's place. */
    private const string REMOVE = '/^remove ([A-Za-z][A-Za-z0-9]*(?:\.\d{1,4}\.[A-Za-z][A-Za-z0-9]*)*) (\d{1,4})$/';

    /**
     * What a form sent, as it is drawn again after a press of Add or Remove: one empty row added after the
     * last, or the row pressed taken out.
     *
     * @param  array<array-key, mixed>  $input  What the form sent, without the forgery token.
     * @param  ?string  $pressed  The field {@see FIELD} as it was sent; null where none was sent.
     * @return ?array<array-key, mixed> Null where it names no press of a list's button.
     */
    public static function changed(array $input, ?string $pressed): ?array
    {
        if ($pressed === null) {
            return null;
        }
        if (preg_match(self::ADD, $pressed, $add) === 1) {
            $rows = Arr::get($input, $add[1]);
            $rows = is_array($rows) ? $rows : [];
            $places = array_map(intval(...), array_keys($rows));
            $rows[$places === [] ? 0 : max($places) + 1] = [];
            Arr::set($input, $add[1], $rows);

            return $input;
        }
        if (preg_match(self::REMOVE, $pressed, $remove) === 1) {
            $rows = Arr::get($input, $remove[1]);
            $rows = is_array($rows) ? $rows : [];
            unset($rows[(int) $remove[2]]);
            Arr::set($input, $remove[1], $rows);

            return $input;
        }

        return null;
    }
}
