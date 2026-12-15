<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\SessionRegistration;
use App\Enums\Sessions\WaitlistMode;
use App\Services\Sessions\SessionRules;
use App\Support\Memberships\Money;

/**
 * A session's own facts as stored (docs/design.md EVT-1, EVT-5, EVT-12, EVT-28): its program, whether it is
 * private, its note, how a person comes and its terms. What it is, who can come, its seats and its pricing
 * levels are its program's, read through {@see SessionRules}; the rules of prices
 * and seats that hold for either are here.
 */
final readonly class SessionDetails
{
    /**
     * @param  int  $programKey  The row key of its program.
     * @param  bool  $private  Whether it is a private use of an area.
     * @param  ?string  $note  A word for this one session; null for none.
     * @param  SessionRegistration  $registration  How a person comes.
     * @param  ?int  $cancelHoursBefore  The hours before it starts until which a cancel gives back everything; null for the settings'.
     * @param  ?int  $cancellationFeePercent  The cancellation fee after that, in whole percent of what was paid; null for the settings'.
     * @param  ?int  $registrationClosesHoursBefore  The hours before it starts at which registration closes; null for the settings'.
     * @param  int  $guestLimit  How many guests one registration may bring, as set, 0 to 8: taken only while the session qualifies.
     * @param  ?WaitlistMode  $waitlistMode  How its waiting list works, as it states it; null for the organization's default.
     */
    public function __construct(
        public int $programKey,
        public bool $private,
        public ?string $note,
        public SessionRegistration $registration,
        public ?int $cancelHoursBefore = null,
        public ?int $cancellationFeePercent = null,
        public ?int $registrationClosesHoursBefore = null,
        public int $guestLimit = 0,
        public ?WaitlistMode $waitlistMode = null,
    ) {}

    /**
     * One pricing level's prices as how a person comes and who it is for leave them, the one rule for a
     * program's levels and a session's recorded copies (EVT-1, EVT-5, EVT-43, P6): a session nobody
     * registers for takes no payment, so its prices are zero and it has no materials fee; and a session for
     * members, or a private one, states no nonmember's price.
     *
     * @param  SessionRegistration  $registration  How a person comes.
     * @param  bool  $private  Whether it is private.
     * @param  ProgramAudience  $audience  Who it is for.
     * @param  string  $currency  The organization's currency, for a price of zero.
     * @param  ?Money  $member  The member's price stated; null for none.
     * @param  ?Money  $nonmember  The nonmember's price stated; null for none.
     * @param  ?Money  $materials  The materials fee stated; null for none.
     * @return array{0: ?Money, 1: ?Money, 2: ?Money} The member's price, the nonmember's and the materials fee.
     */
    public static function pricesOf(SessionRegistration $registration, bool $private, ProgramAudience $audience, string $currency, ?Money $member, ?Money $nonmember, ?Money $materials): array
    {
        [$member, $nonmember, $materials] = match ($registration) {
            SessionRegistration::None => [new Money(0, $currency), new Money(0, $currency), null],
            SessionRegistration::Here => [$member, $nonmember, $materials],
        };
        if ($audience !== ProgramAudience::Everyone || $private) {
            $nonmember = null;
        }

        return [$member, $nonmember, $materials];
    }

    /**
     * A session's seats as how a person comes leaves them: a session nobody registers for has no seat limit.
     *
     * @param  SessionRegistration  $registration  How a person comes.
     * @param  ?int  $seats  The seats stated; null for no limit.
     */
    public static function seatsOf(SessionRegistration $registration, ?int $seats): ?int
    {
        return $registration === SessionRegistration::Here ? $seats : null;
    }

    /**
     * Whether some pricing levels limit their session's seats, which is so where one of them has a number
     * (EVT-43): the session then has no number of its own.
     *
     * @param  list<PricingLevelDetails|PricingLevelInput>  $levels  The levels offered.
     */
    public static function limitedByLevels(array $levels): bool
    {
        foreach ($levels as $level) {
            if ($level->limit !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * A session's seats, the one rule for every session (EVT-6, EVT-43): its program's, or its recorded copy: its own number, or,
     * where its levels have numbers, their numbers together, with no limit where one of them has none; and
     * none where nobody registers.
     *
     * @param  SessionRegistration  $registration  How a person comes.
     * @param  ?int  $seats  Its own number; null for none.
     * @param  list<PricingLevelDetails|PricingLevelInput>  $levels  Its levels offered.
     */
    public static function seatsFor(SessionRegistration $registration, ?int $seats, array $levels): ?int
    {
        if (! self::limitedByLevels($levels)) {
            return self::seatsOf($registration, $seats);
        }
        $sum = 0;
        foreach ($levels as $level) {
            if ($level->limit === null) {
                return null;
            }
            $sum += $level->limit;
        }

        return self::seatsOf($registration, $sum);
    }
}
