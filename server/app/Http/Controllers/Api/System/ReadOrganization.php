<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\System;

use App\Contracts\People\PersonAges;
use App\Contracts\SettingsReader;
use App\Enums\CheckoutGuard\CheckoutGuardState;
use App\Enums\Notifications\AdminMessageSentAs;
use App\Enums\Notifications\Channel;
use App\Enums\System\OrganizationDetail;
use App\Http\Resources\System\Organization;
use App\Http\Resources\System\OrganizationLogo;
use App\Http\Resources\System\OrganizationSessionTerms;
use App\Services\CheckoutGuard\CheckoutChallenges;
use App\Services\CheckoutGuard\CheckoutConditions;
use App\Services\Hardware\AccessCardReaders;
use App\Services\Notifications\MessageTransports;
use App\Services\People\PersonGravatars;
use App\Services\Sessions\SessionTermsReader;
use App\Services\Sessions\WaitlistModes;
use App\Services\Settings\SettingsStore;
use App\Services\System\OrganizationLogos;
use App\Support\Access\AccessSettings;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\CalendarFeeds\CalendarFeedUrls;
use App\Support\Feedback\FeedbackSettings;
use App\Support\Memberships\MembershipSettings;
use App\Support\Notifications\AdminMessageSettings;
use App\Support\People\AgeBand;
use App\Support\Referrals\ReferralSettings;
use App\Support\System\SystemSettings;
use Illuminate\Http\Request;

/**
 * Read what the organization calls itself (docs/design.md OPS-9, SEC-31, QUE-1): its name, its logo, time zone and
 * currency, which a frontend needs before anyone signs in, and which of those three nobody has set yet,
 * so that a client tells a placeholder from a name; the headline of its public home and the line under
 * it, which no view of a frontend holds; the reasons to join, which a person who is not signed in reads
 * beside the sign-in (POR-18); what it says of teaching there, which a member who teaches nothing reads at
 * the top of the Teaching page (POR-12, EVT-41); its postal address, which an invoice shows under its name (PAY-13); and the security contact, which the frontend publishes on its
 * own host as the server does on the back end's; and the age groups, which a form that adds a person to a plan
 * offers (AGE-2, MEM-2); and the way a session's waiting list follows where it states none, which a form
 * that makes a session offers chosen (EVT-31); and the address of the public calendar feed, as a browser reaches
 * the server, which a frontend that knows the server only by an address inside the hosting cannot build (EVT-14); and whether any of its hardware reads access cards, which onboarding's card step
 * waits for (MEM-22, ACC-18); and whether public checkout asks this caller a challenge now, so a public page
 * reads the challenge only then and makes no call for it otherwise (SEC-12, SEC-15); and whether referrals
 * are offered, so a page leaves the referral code and the page of referrals out while they are not (REF-1); and the
 * longest a session keeps a door unlocked, which a form that keeps one unlocked offers up to (EVT-39); and whether
 * Gravatars are looked up, so a page offers the switch of one only then (MEM-13); and whether the Feedback button is drawn, so a page
 * leaves it out while it is not (ADM-19); and the organization's general sender of an admin's
 * message to a person, with which sender the form starts on, which the form offers as its choices (ADM-2); and the limit
 * on the first term's start, which a join page says under a plan whose first term starts after a program (MEM-24); and the
 * name the chat service a direct message goes by gives itself, by which a page names that channel (NTF-2). All of it but
 * the feed's address, the card readers and the chat service's name is settings, and none of it is in the code.
 */
final readonly class ReadOrganization
{
    /**
     * @param  SettingsReader  $settings  The settings.
     * @param  SettingsStore  $store  Which details have a value stored.
     * @param  PersonAges  $ages  The age groups as set.
     * @param  WaitlistModes  $waitlistModes  The way a session's waiting list follows where it states none.
     * @param  CalendarFeedUrls  $feedUrls  The address of the public calendar feed.
     * @param  AccessCardReaders  $accessCardReaders  Whether any hardware reads access cards.
     * @param  CheckoutChallenges  $challenges  Whether a challenge plugin is in use.
     * @param  CheckoutConditions  $conditions  Whether public checkout asks a challenge now.
     * @param  OrganizationLogos  $logos  The organization's logo.
     * @param  MessageTransports  $transports  The name of the chat service a direct message goes by.
     * @param  SessionTermsReader  $terms  The organization's own terms for registering and canceling.
     */
    public function __construct(
        private SettingsReader $settings,
        private SettingsStore $store,
        private PersonAges $ages,
        private WaitlistModes $waitlistModes,
        private CalendarFeedUrls $feedUrls,
        private AccessCardReaders $accessCardReaders,
        private CheckoutChallenges $challenges,
        private CheckoutConditions $conditions,
        private OrganizationLogos $logos,
        private MessageTransports $transports,
        private SessionTermsReader $terms,
    ) {}

    /**
     * The organization, as its settings say, whether public checkout asks this caller a challenge,
     * whether referrals are offered, the longest a door is kept unlocked, whether Gravatars are looked up, whether the Feedback button is drawn, and its own terms.
     *
     * @param  Request  $request  The request, which carries who calls.
     */
    public function __invoke(Request $request): Organization
    {
        $details = OrganizationDetail::cases();
        $reasons = $this->settings->text(SystemSettings::ORGANIZATION_REASONS_TO_JOIN);
        $aboutTeaching = $this->settings->text(SystemSettings::ORGANIZATION_ABOUT_TEACHING);
        $address = trim($this->settings->text(SystemSettings::ORGANIZATION_POSTAL_ADDRESS));
        $logo = $this->logos->now();
        $stored = $this->store->storedOf(array_map(static fn (OrganizationDetail $detail): string => $detail->setting(), $details));

        return new Organization(
            $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            $this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE),
            $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY),
            SystemSettings::contactAddress($this->settings->text(SystemSettings::SECURITY_CONTACT)),
            $this->settings->text(SystemSettings::ORGANIZATION_HEADLINE),
            $this->settings->text(SystemSettings::ORGANIZATION_INTRODUCTION),
            $reasons === '' ? null : $reasons,
            $aboutTeaching === '' ? null : $aboutTeaching,
            $address === '' ? [] : array_map(trim(...), explode("\n", $address)),
            array_values(array_filter($details, static fn (OrganizationDetail $detail): bool => ! in_array($detail->setting(), $stored, true))),
            array_map(static fn (AgeBand $band): int => $band->from, $this->ages->listBands()),
            $this->waitlistModes->default(),
            $this->feedUrls->publicFeed(),
            $this->accessCardReaders->any(),
            ! Caller::of($request)->isSomebody(AddressDetails::of($request)) && $this->challenges->canAsk() && $this->conditions->now()->state === CheckoutGuardState::Challenged,
            $this->settings->boolean(ReferralSettings::ON),
            $this->settings->integer(AccessSettings::DOOR_UNLOCK_MAX_SECONDS),
            $this->settings->boolean(PersonGravatars::ENABLED_SETTING),
            $this->settings->boolean(FeedbackSettings::BUTTON),
            $this->settings->text(AdminMessageSettings::SENDER_NAME),
            AdminMessageSentAs::tryFrom($this->settings->text(AdminMessageSettings::SENT_AS)) ?? AdminMessageSentAs::Organization,
            $this->settings->integer(MembershipSettings::FIRST_TERM_STARTS_WITHIN_DAYS) > 0 ? $this->settings->integer(MembershipSettings::FIRST_TERM_STARTS_WITHIN_DAYS) : null,
            OrganizationSessionTerms::of($this->terms->organization(), $this->terms->reviewsAsked(null)),
            $logo === null ? null : OrganizationLogo::of(...$logo),
            $this->transports->nameFor(Channel::ChatDirectMessage),
        );
    }
}
