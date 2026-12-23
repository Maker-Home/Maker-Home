<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\System;

use App\Contracts\People\PersonAges;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\AdminMessageSentAs;
use App\Enums\Notifications\Channel;
use App\Enums\System\OrganizationDetail;
use App\Http\Resources\System\Organization;
use App\Http\Resources\System\OrganizationLogo;
use App\Http\Resources\System\OrganizationSessionTerms;
use App\Services\Challenges\Challenges;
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
 * Read what the organization calls itself (OPS-9, SEC-31, QUE-1): its name, logo, time zone and currency,
 * which a client needs before anyone signs in, and which of those three nobody has set, so that a client
 * tells a placeholder from a name; the headline of its public home and the line under it; the reasons to
 * join, for a person who is not signed in (POR-18); what it says of teaching there, for a member who
 * teaches nothing (POR-12, EVT-41), and what it says of membership; its postal address, as an invoice shows
 * it under its name (PAY-13); the security contact, which a client publishes on its own host as the server
 * does on its own; the age groups a person is added to a plan under (AGE-2, MEM-2); the way a session's
 * waiting list follows where it states none (EVT-31); the address of the public calendar feed, as a browser
 * reaches the server, which a client that knows the server only by an address inside the hosting cannot
 * build (EVT-14); whether any of its hardware reads access cards (MEM-22, ACC-18); whether a public sign-in
 * or checkout form asks this caller a challenge, so that a client draws the check only then and makes no
 * call for it otherwise (SEC-15); whether referrals are offered (REF-1); the longest a session keeps a door
 * unlocked (EVT-39); whether Gravatars are looked up (MEM-13); whether the Feedback button is drawn
 * (ADM-19); the organization's general sender of an admin's message to a person, and which sender such a
 * message starts as (ADM-2); the limit on the first term's start, for a plan whose first term starts after
 * a program (MEM-24); its own terms for registering for a session and canceling; and the names the services
 * that carry a direct message, an email and a text give themselves, by which a client names each channel
 * (NTF-2). All of it but the logo, the feed's address, the card readers and the services' names is
 * settings, and none of it is in the code.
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
     * @param  Challenges  $challenges  Whether a challenge plugin is on.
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
        private Challenges $challenges,
        private OrganizationLogos $logos,
        private MessageTransports $transports,
        private SessionTermsReader $terms,
    ) {}

    /** The organization as it stands for this caller. */
    public function __invoke(Request $request): Organization
    {
        $details = OrganizationDetail::cases();
        $reasons = $this->settings->text(SystemSettings::ORGANIZATION_REASONS_TO_JOIN);
        $aboutTeaching = $this->settings->text(SystemSettings::ORGANIZATION_ABOUT_TEACHING);
        $aboutMembership = $this->settings->text(SystemSettings::ORGANIZATION_ABOUT_MEMBERSHIP);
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
            $aboutMembership === '' ? null : $aboutMembership,
            $address === '' ? [] : array_map(trim(...), explode("\n", $address)),
            array_values(array_filter($details, static fn (OrganizationDetail $detail): bool => ! in_array($detail->setting(), $stored, true))),
            array_map(static fn (AgeBand $band): int => $band->from, $this->ages->listBands()),
            $this->waitlistModes->default(),
            $this->feedUrls->publicFeed(),
            $this->accessCardReaders->any(),
            ! Caller::of($request)->isSomebody(AddressDetails::of($request)) && $this->challenges->canAsk(),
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
            $this->transports->nameFor(Channel::Email),
            $this->transports->nameFor(Channel::Text),
        );
    }
}
