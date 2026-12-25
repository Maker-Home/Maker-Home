<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Http\Resources\Reference;
use App\Http\Resources\Registrations\RegistrationMatch;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Support\Access\AccessWords;
use App\Support\Api\Caller;

/**
 * Finding a person registered for a class by a name typed at its check-in (EVT-9, HW-11):
 * the confirmed registrations of the class whose person's display name has a word that starts with what was
 * typed, ignoring case and accents, at most {@see MOST} of them, by name. A word is what lies between
 * spaces and hyphens, and what was typed may run across words, as "ann sm" finds "Ann Smith". The answer
 * names each registration by a reference whose name is the person's, shortened, and nothing else of the person; a person on the
 * waiting list holds no registration and is not found, and nothing is listed without a name, so the roster
 * is never read through it. What was typed is measured as it is matched, folded and trimmed, so spaces and
 * hyphens alone are no name. A person the caller is not given by the roster's one rule
 * ({@see RosterAuthorization::shown()}) is not found, and the matches are kept to those before they are cut, as a
 * list is before its page is cut.
 */
final readonly class RegistrationSearch
{
    /** The most matches answered. */
    public const int MOST = 5;

    /** A name folded for matching, as SQL over one value: lower case, accents taken off, each run of spaces and hyphens one space. */
    private const string FOLDED = "regexp_replace(regexp_replace(normalize(lower(%s), NFD), '[\\u0300-\\u036f]', '', 'g'), '[\\s\\-]+', ' ', 'g')";

    /**
     * @param  RosterAuthorization  $authorization  Whose people the caller is given.
     */
    public function __construct(private RosterAuthorization $authorization) {}

    /**
     * What was typed as it is matched: each run of spaces and hyphens one space, and none at either end.
     *
     * @param  string  $typed  What was typed.
     */
    public static function words(string $typed): string
    {
        return trim((string) preg_replace('/[\s\-]+/u', ' ', $typed));
    }

    /**
     * The matches for what was typed.
     *
     * @param  Caller  $caller  Who is searching.
     * @param  Session  $session  The class.
     * @param  string  $typed  What was typed, three characters or more once folded and trimmed.
     * @return list<RegistrationMatch> At most {@see MOST}, by name, then by registration.
     */
    public function matching(Caller $caller, Session $session, string $typed): array
    {
        $words = self::words($typed);
        $pattern = '% '.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $words).'%';
        $folded = sprintf(self::FOLDED, 'people.display_name');
        $found = Registration::query()
            ->join('people', 'people.id', '=', 'registrations.person_id')
            ->where('registrations.session_id', $session->id)
            ->whereNotNull('registrations.confirmed_at')
            ->whereNull('registrations.canceled_at')
            ->whereRaw("(' ' || {$folded}) LIKE ".sprintf(self::FOLDED, '?'), [$pattern])
            ->orderBy('people.display_name')
            ->orderBy('registrations.id')
            ->get(['registrations.*', 'people.display_name as person_display_name']);
        $given = array_slice($this->authorization->shown($caller, $session, array_values($found->all())), 0, self::MOST);

        return array_map(static fn (Registration $registration): RegistrationMatch => new RegistrationMatch(Reference::byId(
            $registration->publicId(),
            AccessWords::shortName((string) $registration->getAttribute('person_display_name')),
        )), $given);
    }
}
