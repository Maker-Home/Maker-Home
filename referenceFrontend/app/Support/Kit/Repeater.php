<?php

declare(strict_types=1);

namespace App\Support\Kit;

use App\Services\Admin\FormOutcome;

/**
 * A list of like rows a person adds to and removes from (<x-repeater>, docs/codingStandards.md, Pages):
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

    /** A press of Add: the rows' field name. */
    private const string ADD = '/^add ([A-Za-z][A-Za-z0-9]*)$/';

    /** A press of Remove: the rows' field name and the row's place. */
    private const string REMOVE = '/^remove ([A-Za-z][A-Za-z0-9]*) (\d{1,4})$/';

    /**
     * What a form sent, as it is drawn again after a press of Add or Remove: one empty row added after the
     * last, or the row pressed taken out.
     *
     * @param  array<array-key, mixed>  $input  What the form sent, without the forgery token.
     * @param  ?string  $pressed  The field {@see FIELD} as it was sent; null where it was not.
     * @return ?array<array-key, mixed> Null where it names no press of a list's button.
     */
    public static function changed(array $input, ?string $pressed): ?array
    {
        if ($pressed === null) {
            return null;
        }
        if (preg_match(self::ADD, $pressed, $add) === 1) {
            $rows = is_array($input[$add[1]] ?? null) ? $input[$add[1]] : [];
            $places = array_map(intval(...), array_keys($rows));
            $rows[$places === [] ? 0 : max($places) + 1] = [];
            $input[$add[1]] = $rows;

            return $input;
        }
        if (preg_match(self::REMOVE, $pressed, $remove) === 1) {
            $rows = is_array($input[$remove[1]] ?? null) ? $input[$remove[1]] : [];
            unset($rows[(int) $remove[2]]);
            $input[$remove[1]] = $rows;

            return $input;
        }

        return null;
    }
}
