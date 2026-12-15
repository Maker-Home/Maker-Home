<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Certification;
use App\ApiClient\CertificationGrant;
use App\ApiClient\CertificationHolding;
use App\ApiClient\CertificationState as ApiState;
use App\ApiClient\GrantMethod;
use App\ApiClient\RenewalMethod;
use App\Enums\CertificationGrantMethod;
use App\Enums\CertificationState;
use App\Enums\Tone;

/**
 * A certification and a holding of one in the words the admin screens show (docs/design.md CERT-1,
 * CERT-4, CERT-6, CERT-9): how long a period lasts, its area, how it renews, and a
 * holding's state, last grant and note as a row of holdings shows them. Every figure and
 * every state is the server's (P6): these only say it. A value a newer server sends that this frontend's
 * client does not know reads as its own words ({@see Words}).
 */
final class CertificationWords
{
    /** What a certification of no area is shown as. */
    public const string WHOLE_ORGANIZATION = 'The whole organization';

    /** How many characters of a grant's note a row shows before it is cut short. */
    private const int NOTE_SHOWN = 60;

    /**
     * How long a period lasts: `365 days`, or `Does not expire`.
     *
     * @param  ?int  $validityDays  The days a period lasts, as the API gives them; null where it never expires.
     */
    public static function validity(?int $validityDays): string
    {
        return match (true) {
            $validityDays === null => 'Does not expire',
            $validityDays === 1 => '1 day',
            default => $validityDays.' days',
        };
    }

    /**
     * The area a certification belongs to, by name, or the whole organization.
     *
     * @param  Certification  $certification  The certification.
     */
    public static function area(Certification $certification): string
    {
        return $certification->area === null ? self::WHOLE_ORGANIZATION : $certification->area->name;
    }

    /**
     * What a renewal by a program-related way says of the program that renews by it, as read from the
     * certification as drawn: `Refreshed by Laser refresher`, or that no program does yet and where that is
     * set. A new certification has no program linked yet.
     *
     * @param  ?Certification  $certification  The certification as read; null for a new one.
     * @param  RenewalMethod  $method  The refresher program, or retaking the program that grants it.
     */
    public static function renewedBy(?Certification $certification, RenewalMethod $method): string
    {
        if ($certification === null) {
            return 'No program is linked yet. Set that on the program\'s page.';
        }
        $refresher = $method === RenewalMethod::RefresherProgram;
        $program = $refresher ? $certification->refresherProgram : $certification->program;
        if ($program !== null) {
            return ($refresher ? 'Refreshed by ' : 'Granted by ').$program->name;
        }

        return $refresher ? 'No program refreshes it yet. Set that on the program\'s page.' : 'No program grants it yet. Set that on the program\'s page.';
    }

    /**
     * A count of days as a sentence's part: `60 days`, `1 day`.
     *
     * @param  int  $days  The days.
     */
    public static function days(int $days): string
    {
        return $days === 1 ? '1 day' : $days.' days';
    }

    /**
     * The ways a certification may be renewed, joined: `Refresher program, New grant`, or `None` where it
     * is earned again from the start each time.
     *
     * @param  list<RenewalMethod|string>  $methods  The ways, as the API gives them.
     */
    public static function renewal(array $methods): string
    {
        if ($methods === []) {
            return 'None. It is earned again from the start each time.';
        }

        return implode(', ', array_map(self::renewalMethod(...), $methods));
    }

    /**
     * One way of renewal in words.
     *
     * @param  RenewalMethod|string  $method  The way, as the API gives it.
     */
    public static function renewalMethod(RenewalMethod|string $method): string
    {
        $method = is_string($method) ? (RenewalMethod::tryFrom($method) ?? $method) : $method;

        return match ($method) {
            RenewalMethod::RefresherProgram => 'Refresher program',
            RenewalMethod::Program => 'The program again',
            RenewalMethod::Grant => 'New grant by hand',
            default => Words::of($method),
        };
    }

    /**
     * A holding's state as a page draws it. A state this frontend's client does not know is drawn as
     * lapsed: it is not one that counts.
     *
     * @param  ApiState|string  $state  The state, as the API gives it.
     */
    public static function state(ApiState|string $state): CertificationState
    {
        return CertificationState::tryFrom($state instanceof ApiState ? $state->value : $state) ?? CertificationState::Lapsed;
    }

    /**
     * A holding's state as a word: `Current`, `Due for renewal`.
     *
     * @param  ApiState|string  $state  The state, as the API gives it.
     */
    public static function stateWord(ApiState|string $state): string
    {
        return self::state($state)->word();
    }

    /**
     * The tone of a holding's state, beside its word ({@see stateWord()}).
     *
     * @param  ApiState|string  $state  The state, as the API gives it.
     */
    public static function stateTone(ApiState|string $state): Tone
    {
        return self::state($state)->tone();
    }

    /**
     * How a grant was made; null for a way this frontend's client does not know.
     *
     * @param  CertificationGrant  $grant  The grant.
     */
    public static function method(CertificationGrant $grant): ?CertificationGrantMethod
    {
        return CertificationGrantMethod::tryFrom($grant->method instanceof GrantMethod ? $grant->method->value : $grant->method);
    }

    /**
     * How a grant was made, in words: `Granted by hand`.
     *
     * @param  CertificationGrant  $grant  The grant.
     */
    public static function methodWords(CertificationGrant $grant): string
    {
        return self::method($grant)?->words() ?? Words::of($grant->method);
    }

    /**
     * The day a grant was made, in the organization's time zone, as the API writes a day (2030-01-31).
     *
     * @param  CertificationGrant  $grant  The grant.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function grantedOn(CertificationGrant $grant, \DateTimeZone $zone): string
    {
        return $grant->grantedAt->setTimezone($zone)->format('Y-m-d');
    }

    /**
     * What a row says of a grant beyond its way and day, on one line: its note, then what it was granted
     * without (`Granted without: Shop rules signed`), where it was granted past requirements; null where it
     * has neither. A view gives the whole of it as the title of the line cut short ({@see noteShown()}).
     *
     * @param  CertificationGrant  $grant  The grant.
     */
    public static function note(CertificationGrant $grant): ?string
    {
        $note = trim((string) preg_replace('/\s+/u', ' ', (string) $grant->note));
        $without = RequirementWords::grantedWithout($grant->unmetRequirements);
        if ($note !== '' && $without !== null && preg_match('/[.!?]$/u', $note) !== 1) {
            $note .= '.';
        }
        $line = trim($note.' '.($without ?? ''));

        return $line === '' ? null : $line;
    }

    /**
     * A grant's note as a row shows it ({@see note()}), cut short where it is long; null where it has none.
     *
     * @param  CertificationGrant  $grant  The grant.
     */
    public static function noteShown(CertificationGrant $grant): ?string
    {
        $note = self::note($grant);

        return $note === null ? null : mb_strimwidth($note, 0, self::NOTE_SHOWN, '…');
    }

    /**
     * Whether a holding may still be revoked: one revoked already may not.
     *
     * @param  CertificationHolding  $holding  The holding.
     */
    public static function revocable(CertificationHolding $holding): bool
    {
        return $holding->revocation === null;
    }
}
