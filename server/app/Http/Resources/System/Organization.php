<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

use App\Enums\Notifications\AdminMessageSentAs;
use App\Enums\Sessions\WaitlistMode;
use App\Enums\System\OrganizationDetail;
use App\Support\Contract\AtMost;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Sessions\AgeLineSettings;
use App\Support\System\SystemSettings;

/**
 * What the organization calls itself, how it counts time and money, which of those nobody has set, the
 * headline of its public home and the line under it, its reasons to join, what it says of teaching there and of membership, its postal address, where a problem with the system's
 * security is reported, its logo, its age groups, the address of its public calendar feed, whether any of its hardware reads access cards, whether Gravatars are looked up, whether the Feedback button is drawn, the name of the chat service a direct message goes by and of the transports that carry email and texts, and the general sender of an admin's message with the choice its form starts on, and its own terms for registering and canceling (OPS-9, SEC-31, AGE-2, POR-18, POR-12, EVT-14, MEM-22, ADM-2, ADM-19, MEM-4): all of it but the feed's address and the card readers is what a frontend needs
 * before anyone signs in, and where a security problem is reported is what it publishes at its own
 * `/.well-known/security.txt`. The general sender, its starting choice, the Feedback button and the terms are
 * settings read at each read, as whether referrals are offered is, so the organization's version tag does not move with them.
 */
#[Example(['name' => 'Organization name', 'timeZone' => 'Etc/UTC', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'aboutMembership' => null, 'postalAddress' => ['2201 Sample Row, Suite 3', 'Sampletown, FL 33601'], 'notSet' => ['name', 'timeZone'], 'ageBands' => [0, 16, 18], 'waitlistMode' => 'everyone', 'calendarFeedUrl' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'challengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'adminMessageSentAs' => 'organization', 'firstTermStartsWithinDays' => 60])]
final readonly class Organization
{
    /**
     * @param  string  $name  What the organization calls itself.
     * @param  string  $timeZone  An IANA time zone name. Times are shown in it.
     * @param  string  $currency  The ISO 4217 code money is counted in.
     * @param  ?string  $securityContact  Where a problem with the system's security is reported, as a security.txt file's Contact line gives it (RFC 9116): `mailto:` and an address, or an https address. Null while none is set, when no such file is published.
     * @param  string  $headline  The headline of the organization's public home, in its own words: one line of at most 120 characters. Empty while none is set, when a frontend shows the organization's name in its place.
     * @param  string  $introduction  The line under the headline, in the organization's own words: one line of at most 240 characters. Empty while none is set, when a frontend shows a sentence of its own in its place.
     * @param  ?string  $reasonsToJoin  The organization's reasons to join, in its own words (POR-18): plain text of at most 1000 characters, each line ended by a line feed, which holds no markup and is shown as it is written. A person who is not signed in reads it beside the sign-in when they open something for members. Null while none is set, when that side shows the way to joining alone.
     * @param  ?string  $aboutTeaching  What the organization says of teaching there, in its own words (POR-12, EVT-41), as it is typed: Markdown, the subset a program's description is written in, of at most 20000 characters, every line ended by a line feed; a client draws the subset as markup of its own and shows everything else exactly as typed, never as markup. A person who teaches nothing reads it on the Teaching page. Null while none is set.
     * @param  ?string  $aboutMembership  What the organization says of membership there, in its own words (MEM-4), as it is typed: Markdown, the subset a program's description is written in, of at most 20000 characters, every line ended by a line feed; a client draws the subset as markup of its own and shows everything else exactly as typed, never as markup. A visitor reads it on the Become a member page, under how joining works. Null while none is set.
     * @param  list<string>  $postalAddress  The organization's postal address, its lines as they are written on an envelope (MSG-5, PAY-13): up to six lines, which an email to a mailing list ends with and an invoice shows under the organization's name. Empty while none is set.
     * @param  list<OrganizationDetail>  $notSet  The details nobody has set. Each holds its starting value. Empty when all are set, and in the order of the details.
     * @param  list<int>  $ageBands  The age groups, each by the age it starts at, youngest first, starting at 0 (AGE-2): a group runs to the year before the next one starts, and the last has no end. A form that asks for an age group offers these.
     * @param  WaitlistMode  $waitlistMode  How a session's waiting list gives out a seat that frees where the session states none (EVT-31). A form that makes a session offers it chosen.
     * @param  string  $calendarFeedUrl  The address of the public calendar feed, which any calendar program subscribes to: every published session, or one category's with `categoryId` in its query.
     * @param  bool  $readsAccessCards  Whether at least one piece of hardware that is not retired reads access cards, worked out from the hardware at each read. It says nothing of which hardware or where.
     * @param  bool  $challengeRequired  Whether every public sign-in step and checkout form asks this caller a challenge, worked out at each read (SEC-15): true for a caller who is nobody while a challenge plugin is on; false while none is on, and for a caller who is somebody, a person signed in, a personal token or a key calling for itself. A page draws the check, and reads the challenge for it, only while this is true.
     * @param  bool  $referralsOn  Whether referrals are offered now, as its setting says, read at each read (REF-1): while it is false, no referral code is given and a join records no referral, so a page leaves out the field of a referral code and the page of referrals.
     * @param  int  $doorUnlockMaxSeconds  The longest a session keeps a door unlocked by itself, in seconds, as its setting says, read at each read (EVT-39). A form that keeps a door unlocked offers up to this.
     * @param  bool  $gravatarEnabled  Whether pictures are looked up from Gravatar for people who gave no photo, as its setting says, read at each read (MEM-13): while it is false, no Gravatar is given and a page offers no switch of one.
     * @param  bool  $feedbackButton  Whether a frontend draws the Feedback button on its pages, as its setting says, read at each read (ADM-19): while it is false, a page draws no Feedback button.
     * @param  string  $adminMessageSender  The words a message an admin sends as the organization names as its sender, the organization's general sender (ADM-2). A form that writes such a message offers it as a choice.
     * @param  AdminMessageSentAs  $adminMessageSentAs  Whom a form that writes an admin's message to a person starts on sending it as (ADM-2).
     * @param  ?int  $firstTermStartsWithinDays  The limit on the first term's start, as its setting says, read at each read (MEM-24): the days after a new member's first day of cover on which the first term of a plan that names a program starts anyway. The setting at 0 sets no limit, and is answered as null: the term then waits for the program alone. A join page says it under such a plan.
     * @param  OrganizationSessionTerms  $sessionTerms  The organization's own terms for registering and canceling and whether its classes ask for reviews, as their settings say, read at each read (EVT-7, EVT-44, EVT-47): what a program or a session that states none follows, and what a new program's form starts from.
     * @param  ?string  $chatTransportName  The name the chat service a direct message goes by gives itself, as its plugin's manifest names it, read at each read, so a page names the channel by it: the first plugin that is on and carries direct messages. Left out while none is.
     * @param  ?string  $emailTransportName  The name the transport that carries email gives itself, as its plugin's manifest names it, read at each read (NTF-6, INT-13): the one the setting of the email transport names while it is on and carries email, else, while the setting names none, the first plugin that is on and carries email. Left out while none is, when no email is sent.
     * @param  ?string  $textTransportName  The name the transport that carries texts gives itself, as its plugin's manifest names it, read at each read (NTF-6): the one the setting of the text transport names while it is on and carries texts, else, while the setting names none, the first plugin that is on and carries texts. Left out while none is, when no text is sent.
     * @param  ?OrganizationLogo  $logo  The organization's logo, which a page draws in place of its name with the name as its text alternative, read by its own operation as a file (OPS-9); left out for none, when a page shows the name.
     */
    public function __construct(
        public string $name,
        public string $timeZone,
        public string $currency,
        public ?string $securityContact,
        public string $headline,
        public string $introduction,
        public ?string $reasonsToJoin,
        public ?string $aboutTeaching,
        public ?string $aboutMembership,
        #[AtMost(SystemSettings::POSTAL_ADDRESS_MOST_LINES)] public array $postalAddress,
        #[AtMost(OrganizationDetail::class)] public array $notSet,
        #[AtMost(AgeLineSettings::MOST)] public array $ageBands,
        public WaitlistMode $waitlistMode,
        public string $calendarFeedUrl,
        public bool $readsAccessCards,
        #[Derived] public bool $challengeRequired,
        #[Derived] public bool $referralsOn,
        #[Derived] public int $doorUnlockMaxSeconds,
        #[Derived] public bool $gravatarEnabled,
        #[Derived] public bool $feedbackButton,
        #[Derived] public string $adminMessageSender,
        #[Derived] public AdminMessageSentAs $adminMessageSentAs,
        #[Derived] public ?int $firstTermStartsWithinDays,
        #[Derived] public OrganizationSessionTerms $sessionTerms,
        #[MayBeLeftOut] public ?OrganizationLogo $logo = null,
        #[Derived] #[MayBeLeftOut] public ?string $chatTransportName = null,
        #[Derived] #[MayBeLeftOut] public ?string $emailTransportName = null,
        #[Derived] #[MayBeLeftOut] public ?string $textTransportName = null,
    ) {}
}
