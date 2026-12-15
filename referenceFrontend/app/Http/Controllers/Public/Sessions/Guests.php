<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use App\ApiClient\Omitted;
use App\Support\Admin\FormInput;
use Illuminate\Http\Request;

/**
 * The people a person brings to a session (docs/design.md R569, EVT-4): how many the panel's choice sent,
 * and the words every page says of them. A nonmember is never called a guest, so the words say "people
 * you are bringing" on every side.
 */
final readonly class Guests
{
    /** The form's field. */
    public const string FIELD = 'guestCount';

    /**
     * How many people the person chose to bring; left out for none, or for what is not a choice.
     *
     * @param  Request  $request  The form.
     */
    public static function chosen(Request $request): int|Omitted
    {
        $typed = FormInput::text($request, self::FIELD);

        return preg_match('/^[1-8]$/', $typed) === 1 ? (int) $typed : Omitted::Field;
    }

    /**
     * Who comes, as a page says it: "You and 2 people you are bringing"; null where nobody is brought.
     *
     * @param  int  $count  How many people are brought.
     */
    public static function words(int $count): ?string
    {
        return match (true) {
            $count <= 0 => null,
            $count === 1 => 'You and 1 person you are bringing',
            default => "You and {$count} people you are bringing",
        };
    }
}
