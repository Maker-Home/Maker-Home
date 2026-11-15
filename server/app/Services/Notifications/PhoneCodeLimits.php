<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\SettingsReader;
use App\Models\People\Person;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Notifications\PhoneConfirmationSettings;
use Illuminate\Cache\RateLimiter;

/**
 * The limits on asking for codes that confirm a phone number (docs/design.md SEC-14, SEC-7): for one
 * person, a number an hour and a number a day; for one number, whichever record asks for it, the same,
 * so one number cannot be texted through many records; and for the address the asking comes from, a
 * number an hour. Each is a setting, kept beside the operation's own rate limit class.
 *
 * Asked before anything is counted ({@see over()}) and counted once the ask goes on ({@see count()}),
 * once the outermost transaction has ended, so a count stands when the call rolls back and is never
 * written twice. Over a number the ask is answered `overLimit` with the seconds to wait. A number is
 * counted by its keyed fingerprint and an address by a hash, never in the open.
 */
final readonly class PhoneCodeLimits
{
    /** An hour, in seconds. */
    private const int HOUR = 3_600;

    /** A day, in seconds. */
    private const int DAY = 86_400;

    /**
     * @param  RateLimiter  $limiter  Laravel's limiter, which counts.
     * @param  SettingsReader  $settings  The numbers.
     * @param  AfterTransactions  $after  Writes each count outside any transaction.
     * @param  PhoneCodeFingerprints  $fingerprints  The form a number is counted by.
     */
    public function __construct(
        private RateLimiter $limiter,
        private SettingsReader $settings,
        private AfterTransactions $after,
        private PhoneCodeFingerprints $fingerprints,
    ) {}

    /**
     * The answer to an ask over one of the numbers; null while it is under them all. Nothing is counted.
     *
     * @param  Person  $person  Whose number the code is for.
     * @param  string  $number  The number, in full form.
     * @param  string  $callerAddress  The address the ask comes from.
     */
    public function over(Person $person, string $number, string $callerAddress): ?RefusalResponse
    {
        $waits = [];
        foreach ($this->counts($person, $number, $callerAddress) as [$key, , $most]) {
            if ($this->limiter->tooManyAttempts($key, $most)) {
                $waits[] = $this->limiter->availableIn($key);
            }
        }

        return $waits === [] ? null : new RefusalResponse(StandardRefusals::overLimit(), ['Retry-After' => (string) max(1, min($waits))]);
    }

    /**
     * Count one ask against each number, once the outermost transaction has ended.
     *
     * @param  Person  $person  Whose number the code is for.
     * @param  string  $number  The number, in full form.
     * @param  string  $callerAddress  The address the ask comes from.
     */
    public function count(Person $person, string $number, string $callerAddress): void
    {
        $counts = $this->counts($person, $number, $callerAddress);
        $this->after->run(function () use ($counts): void {
            foreach ($counts as [$key, $window]) {
                $this->limiter->hit($key, $window);
            }
        });
    }

    /**
     * What an ask is counted against.
     *
     * @param  Person  $person  The person.
     * @param  string  $number  The number.
     * @param  string  $callerAddress  The address.
     * @return list<array{0: string, 1: int, 2: int}> Each count's key, its window in seconds and its number.
     */
    private function counts(Person $person, string $number, string $callerAddress): array
    {
        $person = 'person:'.$person->public_id;
        $number = 'number:'.$this->fingerprints->ofNumber($number);
        $address = 'address:'.$callerAddress;

        return [
            [self::key($person, self::HOUR), self::HOUR, $this->settings->integer(PhoneConfirmationSettings::PER_PERSON_PER_HOUR)],
            [self::key($person, self::DAY), self::DAY, $this->settings->integer(PhoneConfirmationSettings::PER_PERSON_PER_DAY)],
            [self::key($number, self::HOUR), self::HOUR, $this->settings->integer(PhoneConfirmationSettings::PER_NUMBER_PER_HOUR)],
            [self::key($number, self::DAY), self::DAY, $this->settings->integer(PhoneConfirmationSettings::PER_NUMBER_PER_DAY)],
            [self::key($address, self::HOUR), self::HOUR, $this->settings->integer(PhoneConfirmationSettings::PER_ADDRESS_PER_HOUR)],
        ];
    }

    /**
     * The limiter's key of one count.
     *
     * @param  string  $subject  What it counts.
     * @param  int  $window  Its window, in seconds.
     */
    private static function key(string $subject, int $window): string
    {
        return 'phoneCodes:'.$window.':'.hash('sha256', $subject);
    }
}
