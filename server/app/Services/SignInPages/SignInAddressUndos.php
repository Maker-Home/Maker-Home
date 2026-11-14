<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\People\SignInAddresses;
use App\Contracts\SettingsReader;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\People\SignInAddressOutcome;
use App\Enums\SignIn\SignInSessionEnd;
use App\Enums\SignInPages\LinkKind;
use App\Models\People\Person;
use App\Models\People\SignInAddressChange;
use App\Models\SignInPages\SignInLink;
use App\Support\Audit\RecordGone;
use App\Support\Refusal;
use App\Support\SignInPages\NothingDone;
use App\Support\SignInPages\SignInPagesSettings;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\ConnectionInterface;
use Psr\Clock\ClockInterface;

/**
 * The undo of a person's own change of sign-in address, pressed from the link sent to the address it
 * replaced (docs/design.md MEM-21, SEC-21, R95): whoever moved the address, the owner of the old one
 * can take it back for a set time.
 *
 * The press, in any browser, does all of it in one transaction: uses the link up; puts the old address
 * back through the people part, as a change of its own recorded as the undo, which announces
 * `signInAddress.changed`; ends every sign-in session of the person, personal tokens included, keeping
 * none; and uses up their other unused links. It works only while the change it names is the person's
 * latest change of sign-in address and the old address is nobody else's; otherwise nothing changes and
 * the link is left as it was. An undo has no undo of its own.
 *
 * While the undo of a person's own change can still be pressed, their own further change of sign-in
 * address is refused, `undoPending`, both when it is asked and when its link is pressed (R241): so whoever
 * moved the address cannot move it again and use up the undo the owner of the old address holds. A
 * change a volunteer makes for the person after their own check is not held back, and once made it is
 * the latest change, which the undo no longer puts back.
 */
final readonly class SignInAddressUndos
{
    /**
     * @param  ConnectionInterface  $database  The one transaction.
     * @param  SignInLinks  $links  Uses the links up.
     * @param  SignInAccounts  $accounts  The person the link names.
     * @param  SignInAddresses  $signInAddresses  Puts the old address back.
     * @param  SignInSessions  $sessions  Ends every session.
     * @param  SettingsReader  $settings  How long an undo can be pressed.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private ConnectionInterface $database,
        private SignInLinks $links,
        private SignInAccounts $accounts,
        private SignInAddresses $signInAddresses,
        private SignInSessions $sessions,
        private SettingsReader $settings,
        private ClockInterface $clock,
    ) {}

    /**
     * The refusal of a person's own change of sign-in address while the undo of their last own change can
     * still be pressed; null when they may change it.
     *
     * @param  Person  $person  The person.
     */
    public function ownChangeRefusal(Person $person): ?Refusal
    {
        $latest = SignInAddressChange::query()->where('person_id', $person->id)->orderByDesc('created_at')->orderByDesc('id')->first();
        if ($latest === null || $latest->sign_in_address_check_id !== null || $latest->undoes_sign_in_address_change_id !== null
            || $latest->previous_address === null || ! $latest->ends_other_sessions) {
            return null;
        }
        $until = $latest->created_at->utc()->addSeconds($this->settings->integer(SignInPagesSettings::SIGN_IN_ADDRESS_UNDO_SECONDS));
        if (! $until->greaterThan(CarbonImmutable::instance($this->clock->now())->utc())) {
            return null;
        }

        $zone = $this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE);
        $shown = $until->setTimezone(in_array($zone, \DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC');

        return new Refusal(
            RefusalCode::UndoPending,
            'Your sign-in address was changed recently, and the change can still be undone from the address it replaced. You can change it again after '.$shown->format('F j, Y, H:i T').'.',
            'A person\'s own change of sign-in address waits while the undo of their last own change can still be pressed.',
        );
    }

    /**
     * Undo the change an undo's link names.
     *
     * @param  SignInLink  $link  A link of the kind {@see LinkKind::UndoSignInAddress}, still usable.
     * @param  Session  $pressedIn  The browser's session of the press.
     * @return bool False when nothing changed: the link no longer works, the person may not sign in, a
     *              later change was made, or the old address is somebody else's.
     */
    public function undo(SignInLink $link, Session $pressedIn): bool
    {
        if ($link->kind !== LinkKind::UndoSignInAddress || $link->sign_in_address_change_id === null) {
            return false;
        }

        try {
            return $this->database->transaction(function () use ($link, $pressedIn): bool {
                $person = $this->accounts->byKey($link->person_id);
                $change = SignInAddressChange::query()->whereKey($link->sign_in_address_change_id)->first();
                if ($person === null || $change === null || $change->person_id !== $person->id || ! $this->links->claim($link, $pressedIn)) {
                    return false;
                }
                if ($this->signInAddresses->undoOwn($person, $change) !== SignInAddressOutcome::Changed) {
                    throw new NothingDone;
                }
                $this->sessions->endEverySessionOf($person, SignInSessionEnd::SignInAddressChanged);
                $this->links->useUpUnusedOf($person);

                return true;
            });
        } catch (NothingDone|RecordGone) {
            return false;
        }
    }
}
