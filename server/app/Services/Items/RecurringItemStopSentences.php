<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\People\SignInAddressRepository;
use App\Contracts\SettingsReader;
use App\Contracts\SignInPages\SetUpLinks;
use App\Enums\Items\RecurringItemState;
use App\Models\Items\RecurringItem;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Services\SignInPages\FrontendHome;
use App\Services\SignInPages\Passwords;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\System\SystemSettings;

/**
 * The sentence a recurring item's messages carry about stopping it (docs/design.md SVC-2, SVC-8, PAY-18), one
 * rule for every one of them, true for whoever it goes to: a person who signs in stops it by signing in, at
 * the address of the portal's Store, where a first-party frontend is registered; one who has not set up their
 * sign-in yet, with neither a confirmed sign-in address, a password nor a second factor, is told too that a separate email
 * lets them set it up while their set-up link is still on its way or still works, and, once it has run out or been used, how to have a new one sent from
 * the sign-in page; and one with no sign-in address, for whom signing in stops nothing, is told to ask the
 * organization. It holds no link that signs anybody in. Empty for a holding that no longer runs.
 */
final readonly class RecurringItemStopSentences
{
    /** The path of the portal's Store, where a person signed in stops what of theirs recurs. */
    public const string STORE_PATH = FrontendPaths::PORTAL_STORE;

    /** The words where the person has not set up their sign-in yet and their set-up link still works. */
    public const string SET_UP_WORDS = 'A separate email lets you set up your sign-in.';

    /** The words where the person has not set up their sign-in and their set-up link has run out. */
    public const string NEW_LINK_WORDS = 'Your link to set up your sign-in has run out: on the sign-in page, choose Forgot your password? and a new one is sent to you.';

    /**
     * @param  RecurringItemReader  $reader  The holding as it stands today.
     * @param  SignInAddressRepository  $signInAddresses  Whether the person signs in, and whether their sign-in address is confirmed.
     * @param  SetUpLinks  $setUpLinks  Whether their set-up link still works.
     * @param  Passwords  $passwords  Whether they have set up their sign-in, with a password or a second factor.
     * @param  SettingsReader  $settings  The organization's name.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     * @param  MembershipDays  $days  Today.
     */
    public function __construct(
        private RecurringItemReader $reader,
        private SignInAddressRepository $signInAddresses,
        private SetUpLinks $setUpLinks,
        private Passwords $passwords,
        private SettingsReader $settings,
        private FrontendHome $frontendHome,
        private MembershipDays $days,
    ) {}

    /**
     * The sentence, after the words that lead it; empty for a holding undone, ended or expired.
     *
     * @param  RecurringItem  $holding  The holding.
     * @param  Person  $person  Whom the message goes to.
     * @param  string  $lead  The words before the way it is stopped, ending "at any time".
     */
    public function sentence(RecurringItem $holding, Person $person, string $lead): string
    {
        if ($holding->isUndone() || in_array($this->reader->view($holding)->stateOn($this->days->today()), [RecurringItemState::Ended, RecurringItemState::Expired], true)) {
            return '';
        }
        $signIn = $this->signInAddresses->findForPerson($person);
        if ($signIn === null) {
            $organization = trim($this->settings->text(SystemSettings::ORGANIZATION_NAME));

            return $lead.' by asking '.($organization === '' ? 'us' : $organization).'.';
        }
        $frontend = FrontendLinks::of($this->frontendHome);
        $sentence = $frontend->isSet() ? $lead.' by signing in at '.$frontend->to(self::STORE_PATH).'.' : $lead.' by signing in.';
        if ($signIn->confirmed_at !== null || $this->passwords->hasSetUpSignIn($person)) {
            return $sentence;
        }

        return $sentence.' '.($this->setUpLinks->hasOutstandingLink($person) ? self::SET_UP_WORDS : self::NEW_LINK_WORDS);
    }
}
