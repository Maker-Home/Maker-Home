<?php

declare(strict_types=1);

namespace App\Support\Portal;

use Illuminate\Http\Request;

/**
 * Where a person's onboarding was opened from (docs/design.md MEM-22, EVT-1), carried in the address of
 * the person's page and of every step's form and press, so that a save that redraws the steps draws
 * them for the same course and leads back to the same place: `course`, the course of the tool's first
 * page; `class` and `meeting`, a class of an Onboarding course and the meeting its page showed. Each is
 * an id, and anything else in their place is dropped. Nothing trusts them: the server answers what the
 * caller may do through whichever course is named.
 */
final readonly class OnboardingFrom
{
    /** The field of the address that names the course the page was opened from. */
    public const string COURSE = 'course';

    /** The field of the address that names the class the page was opened from. */
    public const string CLASS_ = 'class';

    /** The field of the address that names the meeting of that class the page leads back to. */
    public const string MEETING = 'meeting';

    /** What an id in the address looks like. */
    private const string ID = '/^[A-Za-z0-9]{22}$/';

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
        foreach ([self::COURSE, self::CLASS_, self::MEETING] as $field) {
            $value = $request->query($field);
            if (is_string($value) && preg_match(self::ID, $value) === 1) {
                $from[$field] = $value;
            }
        }

        return $from;
    }
}
