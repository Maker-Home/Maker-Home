<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\People\SignInAddresses;
use App\Contracts\SettingsReader;
use App\Enums\Items\RecurringItemState;
use App\Models\Items\RecurringItem;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\System\SystemSettings;

/**
 * The sentence a recurring item's messages carry about stopping it (docs/design.md SVC-2, SVC-8, PAY-18): it
 * is stopped at any time by signing in, at the address of the portal's Store, where the frontend's address
 * is set; and, where the person's sign-in address is not confirmed yet, a separate email lets them set up
 * their sign-in. It holds no link that signs anybody in. Empty for a holding that no longer runs.
 */
final readonly class RecurringItemStopSentences
{
    /** The path of the portal's Store, where a person signed in stops what of theirs recurs. */
    public const string STORE_PATH = '/portal/store';

    /** The words where the person has not set up their sign-in yet. */
    public const string SET_UP_WORDS = 'A separate email lets you set up your sign-in.';

    /**
     * @param  RecurringItemReader  $reader  The holding as it stands today.
     * @param  SignInAddresses  $signInAddresses  Whether the person has set up their sign-in.
     * @param  SettingsReader  $settings  The frontend's address.
     * @param  MembershipDays  $days  Today.
     */
    public function __construct(
        private RecurringItemReader $reader,
        private SignInAddresses $signInAddresses,
        private SettingsReader $settings,
        private MembershipDays $days,
    ) {}

    /**
     * The sentence, after the words that lead it; empty for a holding undone, ended or expired.
     *
     * @param  RecurringItem  $holding  The holding.
     * @param  Person  $person  Whom the message goes to.
     * @param  string  $lead  The words before the Store's address, ending "by signing in".
     */
    public function sentence(RecurringItem $holding, Person $person, string $lead): string
    {
        if ($holding->isUndone() || in_array($this->reader->view($holding)->stateOn($this->days->today()), [RecurringItemState::Ended, RecurringItemState::Expired], true)) {
            return '';
        }
        $frontend = rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/');
        $sentence = $frontend === '' ? $lead.'.' : $lead.' at '.$frontend.self::STORE_PATH.'.';
        $signIn = $this->signInAddresses->of($person);

        return $signIn !== null && $signIn->confirmed_at === null ? $sentence.' '.self::SET_UP_WORDS : $sentence;
    }
}
