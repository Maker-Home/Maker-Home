<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Contracts\NamedLock;
use App\Contracts\RandomSource;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Models\Referrals\ReferralCode;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Referrals\ReferralCodeText;
use App\Support\Referrals\ReferralSettings;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * Members' referral codes (docs/design.md REF-1, SEC-10): a code is made when its member asks for it, and
 * a second ask answers the one they have. A code is random, tried again where it is already some other
 * member's, and tells nothing of its member. Nobody is told whether a code typed elsewhere belongs to anyone:
 * only placing a join looks one up, and answers nothing of it. One person's asks are taken one at a time
 * under a lock of that person, so two asks at once make one code.
 */
final readonly class ReferralCodes
{
    /** The path and query of the frontend's join page that carry a code, after the frontend's address. */
    public const string JOIN_PATH = FrontendPaths::JOIN_WITH_REFERRAL;

    /** The lock of one person's code, followed by the person's row key. */
    private const string PERSON_LOCK = 'referrals.code.person.';

    /** How long the lock is waited for, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /** How many times a new code is drawn before giving up: at forty bits, a second draw is already rare. */
    private const int TRIES = 5;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction the lock is held for.
     * @param  NamedLock  $locks  One person's asks at a time.
     * @param  RandomSource  $random  The system's random source.
     * @param  SettingsReader  $settings  Whether referrals are offered.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private RandomSource $random,
        private SettingsReader $settings,
        private FrontendHome $frontendHome,
        private LoggerInterface $log,
    ) {}

    /**
     * The person's code, made where they have none.
     *
     * @param  Person  $person  The person.
     * @return ReferralCode|Refusal A refusal with code `referralsOff` while referrals are not offered.
     *
     * @throws \RuntimeException When another ask of the person held the lock past the wait, or no free code was drawn.
     */
    public function give(Person $person): ReferralCode|Refusal
    {
        if (! $this->settings->boolean(ReferralSettings::ON)) {
            return new Refusal(RefusalCode::ReferralsOff, 'Referrals are not offered right now.', 'The setting referralsOn is false.');
        }

        return $this->connections->connection()->transaction(function () use ($person): ReferralCode {
            if (! $this->locks->acquireForTransaction(self::PERSON_LOCK.$person->id, self::LOCK_WAIT_SECONDS, $this->connections->connection())) {
                throw new \RuntimeException('Another ask for the person\'s referral code did not finish in time.');
            }
            $held = $this->of($person);
            if ($held !== null) {
                return $held;
            }
            for ($try = 0; $try < self::TRIES; $try++) {
                $code = ReferralCodeText::make($this->random);
                if (! ReferralCode::query()->where('code', $code)->exists()) {
                    $made = new ReferralCode(['person_id' => $person->id, 'code' => $code]);
                    $made->save();
                    $this->log->info('A referral code was made', ['personId' => $person->public_id, 'referralCodeId' => $made->public_id]);

                    return $made;
                }
            }

            throw new \RuntimeException('No free referral code was drawn.');
        });
    }

    /**
     * The person's code; null where they have none.
     *
     * @param  Person  $person  The person.
     */
    public function of(Person $person): ?ReferralCode
    {
        return ReferralCode::query()->where('person_id', $person->id)->first();
    }

    /**
     * The code on file that a typed code reads as; null where it reads as none.
     *
     * @param  string  $typed  The code as typed.
     */
    public function find(string $typed): ?ReferralCode
    {
        $code = ReferralCodeText::normalized($typed);

        return $code === null ? null : ReferralCode::query()->where('code', $code)->first();
    }

    /**
     * The link that carries a code: the frontend's join page with the code; null while no first-party
     * frontend is registered.
     *
     * @param  string  $code  The code.
     */
    public function linkOf(string $code): ?string
    {
        $frontend = FrontendLinks::of($this->frontendHome);

        return $frontend->isSet() ? $frontend->to(self::JOIN_PATH.$code) : null;
    }
}
