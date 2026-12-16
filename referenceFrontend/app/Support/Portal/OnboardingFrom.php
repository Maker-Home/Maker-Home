<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\Support\Ids;
use Illuminate\Http\Request;

/**
 * Where a person's onboarding was opened from (docs/design.md MEM-22, EVT-1), carried in the address of
 * the person's page and of every step's form and press, so that a save that redraws the steps draws
 * them for the same program and leads back to the same place: `program`, the program of the tool's first
 * page; `class`, a class of an Onboarding program whose page it was opened from. Each is an id, and anything else in their place is dropped. Nothing trusts them: the server answers what the
 * caller may do through whichever program is named.
 */
final readonly class OnboardingFrom
{
    /** The field of the address that names the program the page was opened from. */
    public const string PROGRAM = 'program';

    /** The field of the address that names the class the page was opened from. */
    public const string CLASS_ = 'class';

    /** What an id in the address looks like. */
    private const string ID = Ids::REGEX;

    /**
     * The fields of the request's address that say where it was opened from, each an id, to add to the
     * parameters of a route.
     *
     * @param  Request  $request  The request.
     * @return array<string, string>
     */
    public static function query(Request $request): array
    {
        $from = [];
        foreach ([self::PROGRAM, self::CLASS_] as $field) {
            $value = $request->query($field);
            if (is_string($value) && preg_match(self::ID, $value) === 1) {
                $from[$field] = $value;
            }
        }

        return $from;
    }
}
