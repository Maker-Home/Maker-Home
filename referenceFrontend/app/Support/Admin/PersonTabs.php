<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\PermissionKey;
use App\ApiClient\Person;
use App\Services\Admin\CurrentPerson;
use App\Support\Kit\NoPermission;

/**
 * The tabs under the head of the admin's pages for one person (docs/design.md ADM-2, PAY-32): each a page
 * of the person, drawn for every admin where its page exists, and drawn disabled with the kit's sentence
 * where the caller may not open it (docs/codingStandards.md, Pages). Overview is the person's page itself,
 * which the caller already reads. Billing is the payer's billing, disabled for a caller who may not see a
 * person's money, and flagged "Overdue" while the person's balance has an amount past its due day. Access
 * is what lets the person in and onto machines (their certifications, access cards and badge, and the way
 * to their scans), disabled for a caller who may see none of them. Registrations is the events the person
 * registered for and their no-shows, disabled for a caller who may read neither. Messages is the messages sent to the
 * person and the channels that reach them, disabled where the read gave the caller neither: the contact
 * points, of the profile class, nor the chat accounts untied by hand, which the read gives exactly where
 * the caller may see the record of the person's messages. Activity is one list in time order of what the
 * person did and what happened to them, with the ways to their history in the audit trail under it,
 * disabled for a caller who may read neither. The tabs are made from the person's record as
 * it was read for the page and from the caller's permissions, so they ask the API for nothing.
 */
final readonly class PersonTabs
{
    /** The route of the Overview tab, the person's page. */
    public const string OVERVIEW = 'admin.people.show';

    /** The route of the Billing tab, the payer's billing. */
    public const string BILLING = 'admin.billing.payer';

    /** The route of the Access tab, the person's certifications, access cards and badge. */
    public const string ACCESS = 'admin.people.access';

    /** The route of the Registrations tab, the events the person registered for and their no-shows. */
    public const string REGISTRATIONS = 'admin.people.registrations';

    /** The route of the Messages tab, the messages sent to the person and their channels. */
    public const string MESSAGES = 'admin.people.messages';

    /** The route of the Activity tab, one list in time order of what the person did and what happened to them. */
    public const string ACTIVITY = 'admin.people.activity';

    /** The word of the Billing tab's flag. */
    public const string OVERDUE = 'Overdue';

    /** The permissions of what the Access tab shows: the caller may open it holding any one. */
    private const array ACCESS_PERMISSIONS = [
        PermissionKey::CertificationsCertificationHoldingView,
        PermissionKey::AccessAccessCardView,
        PermissionKey::AccessBadgeEnrollmentView,
        PermissionKey::AccessRecordView,
    ];

    /** The permissions of what the Registrations tab shows: the caller may open it holding either. */
    private const array REGISTRATIONS_PERMISSIONS = [
        PermissionKey::EventsEventRegistrationView,
        PermissionKey::EventsRegistrationBlockView,
    ];

    /** The permissions of what the Activity tab shows, the activity and the ways to the audit trail: the caller may open it holding either. */
    private const array ACTIVITY_PERMISSIONS = [
        PermissionKey::MembersActivityView,
        PermissionKey::SystemAuditEntryView,
    ];

    /**
     * @param  array<string, string>  $tabs  Each tab's route name and what it says, in order.
     * @param  array<string, string>  $flags  The word drawn beside a tab that needs attention, by its route name.
     * @param  array<string, string>  $parameters  The route parameters every tab takes: the person's id.
     * @param  array<string, string>  $disabled  Each tab the caller may not open, by its route name, with the kit's sentence, as `<x-tabs :disabled>` takes them.
     */
    private function __construct(
        public array $tabs,
        public array $flags,
        public array $parameters,
        public array $disabled,
    ) {}

    /**
     * The tabs for one person.
     *
     * @param  Person  $person  The person, as the page read them.
     * @param  CurrentPerson  $caller  What the caller may do.
     */
    public static function of(Person $person, CurrentPerson $caller): self
    {
        $tabs = [
            self::OVERVIEW => 'Overview',
            self::BILLING => 'Billing',
            self::ACCESS => 'Access',
            self::REGISTRATIONS => 'Registrations',
            self::MESSAGES => 'Messages',
            self::ACTIVITY => 'Activity',
        ];
        $flags = [];
        if ($person->balance !== null && $person->balance->overdue->amount > 0) {
            $flags[self::BILLING] = self::OVERDUE;
        }
        $disabled = [];
        if (! $caller->holds(PermissionKey::MoneyAccountView, PermissionKey::MoneyAccountMineView)) {
            $disabled[self::BILLING] = NoPermission::WORDS;
        }
        if (array_filter(self::ACCESS_PERMISSIONS, $caller->holds(...)) === []) {
            $disabled[self::ACCESS] = NoPermission::WORDS;
        }
        if (array_filter(self::REGISTRATIONS_PERMISSIONS, $caller->holds(...)) === []) {
            $disabled[self::REGISTRATIONS] = NoPermission::WORDS;
        }
        if ($person->contactPoints === null && $person->untiedChatAccounts === null) {
            $disabled[self::MESSAGES] = NoPermission::WORDS;
        }
        if (array_filter(self::ACTIVITY_PERMISSIONS, $caller->holds(...)) === []) {
            $disabled[self::ACTIVITY] = NoPermission::WORDS;
        }

        return new self($tabs, $flags, ['personId' => $person->id], $disabled);
    }

    /**
     * Whether the strip is drawn: a strip of one tab leads nowhere, so it is drawn only where there are more.
     */
    public function drawn(): bool
    {
        return count($this->tabs) > 1;
    }
}
