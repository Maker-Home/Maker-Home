<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\People\SignInAddressRepository;
use App\Contracts\SettingsReader;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\People\SignInAddressResult;
use App\Enums\SignIn\SignInSessionEnd;
use App\Enums\SignInPages\LinkType;
use App\Models\People\Person;
use App\Models\People\SignInAddressChange;
use App\Models\SignInPages\SignInLink;
use App\Services\Badges\BadgeEnrollments;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\Audit\RecordGone;
use App\Support\Refusal;
use App\Support\SignInPages\NothingDone;
use App\Support\SignInPages\SignInPagesSettings;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;

/**
 * The undo of a person's own change of sign-in address, pressed from the link sent to the address it
 * replaced (docs/design.md MEM-21, SEC-21, R95): whoever moved the address, the owner of the old one
 * can take it back for a set time.
 *
 * The press, in any browser, does all of it in one transaction: uses the link up; puts the old address
 * back through the people part, as a change of its own recorded as the undo, which announces
 * `signInAddress.changed`; ends every sign-in session of the person, personal tokens included, keeping
 * none, and revokes every phone enrolled for their badge (ACC-28, R30); and uses up their other unused
 * links. It works only while the change it names is the person's
 * latest change of sign-in address and the old address is nobody else's; otherwise nothing changes and
 * the link is left as it was. An undo has no undo of its own.
 *
 * An undo means somebody other than the owner moved the address, so it treats what the mover may have
 * set as the mover's (R241): in the same transaction the stored password is forgotten, so it signs nobody
 * in until a reset link sent to the restored address sets a new one, and every second factor added since
 * the undone change is removed, with new recovery codes in place of the set they came with; a factor
 * the owner had before the change stays.
 *
 * While the undo of a person's own change can still be pressed, their own further change of sign-in
 * address is refused, `undoPending`, both when it is asked and when its link is pressed (R241): so whoever
 * moved the address cannot move it again and use up the undo the owner of the old address holds. Whether
 * it can still be pressed is asked of its links, whose end was fixed as each was made: while the change
 * has an undo link that is unused and has not run out, or has none yet and the undo's time from the
 * change still runs. After an undo, an own change is refused for the undo's time from it as well. A
 * change an admin makes for the person after their own check is not held back, and once made it is the
 * latest change, which the undo no longer puts back.
 */
final readonly class SignInAddressUndos
{
    /**
     * @param  ConnectionResolverInterface  $connections  The one transaction. Its default connection is asked at each call.
     * @param  SignInLinks  $links  Uses the links up.
     * @param  SignInAccounts  $accounts  The person the link names.
     * @param  SignInAddressRepository  $signInAddresses  Puts the old address back.
     * @param  SignInSessionRepository  $sessions  Ends every session.
     * @param  SettingsReader  $settings  How long an undo can be pressed.
     * @param  ClockInterface  $clock  The time now.
     * @param  Passwords  $passwords  Forgets the password.
     * @param  SecondFactorService  $secondFactors  Removes the factors added since the change.
     * @param  BadgeEnrollments  $enrollments  Revokes the person's phones.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private SignInLinks $links,
        private SignInAccounts $accounts,
        private SignInAddressRepository $signInAddresses,
        private SignInSessionRepository $sessions,
        private SettingsReader $settings,
        private ClockInterface $clock,
        private Passwords $passwords,
        private SecondFactorService $secondFactors,
        private BadgeEnrollments $enrollments,
    ) {}

    /**
     * The refusal of a person's own change of sign-in address while the undo of their last own change can
     * still be pressed; null when they may change it.
     *
     * @param  Person  $person  The person.
     */
    public function ownChangeRefusal(Person $person): ?Refusal
    {
        $held = $this->heldOwnChange($person);

        return $held === null ? null : $this->pending($held['why'], $held['until']);
    }

    /**
     * Until when a person's own change of sign-in address is refused, by the same reckoning as
     * {@see ownChangeRefusal()}; null when they may change it now.
     *
     * @param  Person  $person  The person.
     */
    public function ownChangeHeldUntil(Person $person): ?CarbonImmutable
    {
        return $this->heldOwnChange($person)['until'] ?? null;
    }

    /**
     * Why and until when a person's own change of sign-in address waits; null when it does not.
     *
     * @param  Person  $person  The person.
     * @return ?array{why: string, until: CarbonImmutable}
     */
    private function heldOwnChange(Person $person): ?array
    {
        $latest = SignInAddressChange::query()->where('person_id', $person->id)->orderByDesc('created_at')->orderByDesc('id')->first();
        if ($latest === null || $latest->sign_in_address_check_id !== null) {
            return null;
        }
        $now = CarbonImmutable::instance($this->clock->now())->utc();
        $undoTime = $this->settings->integer(SignInPagesSettings::SIGN_IN_ADDRESS_UNDO_SECONDS);
        if ($latest->undoes_sign_in_address_change_id !== null) {
            $until = $latest->created_at->utc()->addSeconds($undoTime);

            return $until->greaterThan($now) ? ['why' => 'Your sign-in address was put back recently, from the address it had replaced.', 'until' => $until] : null;
        }
        if ($latest->previous_address === null || ! $latest->ends_other_sessions) {
            return null;
        }
        $links = SignInLink::query()->where('type', LinkType::UndoSignInAddress->value)->where('sign_in_address_change_id', $latest->id);
        $until = $links->exists()
            ? (clone $links)->whereNull('used_at')->where('expires_at', '>', $now)->max('expires_at')
            : $latest->created_at->utc()->addSeconds($undoTime);
        if (is_string($until)) {
            $until = CarbonImmutable::parse($until)->utc();
        }
        if (! $until instanceof CarbonImmutable || ! $until->greaterThan($now)) {
            return null;
        }

        return ['why' => 'Your sign-in address was changed recently, and the change can still be undone from the address it replaced.', 'until' => $until];
    }

    /**
     * The refusal of an own change until a moment.
     *
     * @param  string  $why  What the person is told first.
     * @param  CarbonImmutable  $until  When they may change it again.
     */
    private function pending(string $why, CarbonImmutable $until): Refusal
    {
        $zone = $this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE);
        $shown = $until->setTimezone(in_array($zone, \DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC');

        return new Refusal(
            RefusalCode::UndoPending,
            $why.' You can change it again after '.$shown->format('F j, Y, H:i T').'.',
            'A person\'s own change of sign-in address waits while the undo of their last own change can still be pressed, and for the undo\'s time after an undo.',
        );
    }

    /**
     * Undo the change an undo's link names.
     *
     * @param  SignInLink  $link  A link of the type {@see LinkType::UndoSignInAddress}, still usable.
     * @param  Session  $pressedIn  The browser's session of the press.
     * @return bool False when nothing changed: the link no longer works, the person may not sign in, a
     *              later change was made, or the old address is somebody else's.
     */
    public function undo(SignInLink $link, Session $pressedIn): bool
    {
        if ($link->type !== LinkType::UndoSignInAddress || $link->sign_in_address_change_id === null) {
            return false;
        }

        try {
            return $this->connections->connection()->transaction(function () use ($link, $pressedIn): bool {
                $person = $this->accounts->byKey($link->person_id);
                $change = SignInAddressChange::query()->whereKey($link->sign_in_address_change_id)->first();
                if ($person === null || $change === null || $change->person_id !== $person->id || ! $this->links->claim($link, $pressedIn)) {
                    return false;
                }
                if ($this->signInAddresses->undoOwnChange($person, $change) !== SignInAddressResult::Changed) {
                    throw new NothingDone;
                }
                $this->sessions->endPersonSessions($person, SignInSessionEnd::SignInAddressChanged);
                $this->enrollments->revokeEveryOf($person);
                $this->links->useUpUnusedOf($person);
                $this->passwords->forget($person);
                $this->removeFactorsSince($person, $change);

                return true;
            });
        } catch (NothingDone|RecordGone) {
            return false;
        }
    }

    /**
     * Remove every second factor the person added since a change of their sign-in address, and give them
     * new recovery codes in place of the set any of those came with, where a factor of theirs is left.
     *
     * @param  Person  $person  The person.
     * @param  SignInAddressChange  $change  The change undone.
     */
    private function removeFactorsSince(Person $person, SignInAddressChange $change): void
    {
        $removed = false;
        foreach ($this->secondFactors->authenticatorsOf($person) as $authenticator) {
            if ($authenticator->created_at->greaterThanOrEqualTo($change->created_at)) {
                $this->secondFactors->removeAuthenticator($authenticator);
                $removed = true;
            }
        }
        foreach ($this->secondFactors->passkeysOf($person) as $passkey) {
            if ($passkey->created_at->greaterThanOrEqualTo($change->created_at)) {
                $this->secondFactors->removePasskey($passkey);
                $removed = true;
            }
        }
        if ($removed && $this->secondFactors->isSetUp($person)) {
            $this->secondFactors->newRecoveryCodes($person);
        }
    }
}
