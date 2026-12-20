<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Person;
use App\Services\Admin\CurrentPerson;
use App\Support\Kit\NoPermission;

/**
 * The sections of the admin's page of one person (docs/design.md ADM-2, PAY-32), each a tab of the page's
 * head (<x-record-head>) and a section under it (<x-record-section>), in the order an admin opens them.
 * Overview comes first and is open by default: the person's memberships, agreements and recurring items.
 * Billing is the payer's billing, closed to a caller who may not see a person's account, and, where the
 * caller may open it, flagged "Overdue" while the person's balance has an amount past its due day. Access
 * is what lets the person in and onto machines (their certifications, access cards and badge, and the way
 * to their scans), closed to a caller who may see none of them. Events is the sessions the person registered
 * for and their no-shows, closed to a caller who may read neither; its id stays registrations. Messages is
 * the messages sent to the person and the channels that reach them, closed where the read gave the caller
 * neither: the contact points, of the profile class, nor the chat accounts untied by hand, which the read
 * gives exactly where the caller may see the record of the person's messages. Details is the person's own
 * fields, which are the page's form, saved by the head's Save, and their two photos. Account is how the
 * person signs in, their sign-ins and tokens, and their import, each card keeping its own permission.
 * Activity is one list in time order of what the person did and what happened to them, with the ways to
 * their history in the audit trail under it, closed to a caller who may read neither. Overview, Details
 * and Account are open to every caller who reads the person. A section is open to whoever the reads it
 * stands on are built in for (the person themselves, their guardian or payer, an adult of their household)
 * as the record shows them.
 *
 * A closed section still stands on the page with its heading and the kit's sentence for a part the
 * person lacks the permission for, and none of its reads is made. The sections are made from the
 * person's record as it was read for the page and from the caller's permissions, so they ask the API for
 * nothing.
 */
final readonly class PersonSections
{
    /** The Overview section's id, the fragment of its tab, open by default. */
    public const string OVERVIEW = 'overview';

    /** The Billing section's id. */
    public const string BILLING = 'billing';

    /** The Access section's id. */
    public const string ACCESS = 'access';

    /** The Events section's id, which keeps the word registrations. */
    public const string REGISTRATIONS = 'registrations';

    /** The Violations section's id. */
    public const string VIOLATIONS = 'violations';

    /** The Messages section's id. */
    public const string MESSAGES = 'messages';

    /** The Details section's id: the section the page's form wraps. */
    public const string DETAILS = 'details';

    /** The Account section's id: the Sign-in, Sign-ins and tokens, and Import cards. */
    public const string ACCOUNT = 'account';

    /** The Activity section's id. */
    public const string ACTIVITY = 'activity';

    /** The word of the Billing section's flag. */
    public const string OVERDUE = 'Overdue';

    /** The reads of what the Billing section shows: the caller may open it where they may make it. */
    private const array BILLING_OPERATIONS = ['readAccount'];

    /** The reads of what the Access section shows, by their ids: the caller may open it where they may make any one. */
    private const array ACCESS_OPERATIONS = ['listPersonCertificationHoldings', 'listAccessCards', 'listBadgeEnrollments', 'listAccessRecords'];

    /** The reads of what the Events section shows: the caller may open it where they may make either. */
    private const array REGISTRATIONS_OPERATIONS = ['listPersonRegistrations', 'listPersonNoShows'];

    /** The read of what the Violations section shows: the caller may open it where their role lets them make it. */
    private const string VIOLATIONS_OPERATION = 'listPersonViolations';

    /** The reads of what the Activity section shows, the activity and the ways to the audit trail: the caller may open it where they may make either. */
    private const array ACTIVITY_OPERATIONS = ['listPersonActivity', 'listAuditTransactions'];

    /**
     * @param  array<string, string>  $sections  Each section's id and its heading, in order, as `<x-record-head :sections>` takes them.
     * @param  array<string, string>  $flags  The word drawn beside a section's tab that needs attention, by its id.
     * @param  array<string, true>  $closed  Each section the caller may not open, by its id.
     * @param  array<string, string>  $disabled  Each section whose tab is drawn disabled, with the kit's sentence, by its id, as `<x-record-head :disabled>` takes them.
     */
    private function __construct(
        public array $sections,
        public array $flags,
        private array $closed,
        public array $disabled,
    ) {}

    /**
     * The sections for one person.
     *
     * @param  Person  $person  The person, as the page read them.
     * @param  CurrentPerson  $caller  What the caller may do.
     */
    public static function of(Person $person, CurrentPerson $caller): self
    {
        $closed = [];
        $relationships = Relationships::toPerson($person, $caller);
        $mayOpen = static fn (string $operation): bool => $caller->mayCallAs($operation, $relationships);
        if (! array_any(self::BILLING_OPERATIONS, $mayOpen)) {
            $closed[self::BILLING] = true;
        }
        if (! array_any(self::ACCESS_OPERATIONS, $mayOpen)) {
            $closed[self::ACCESS] = true;
        }
        if (! array_any(self::REGISTRATIONS_OPERATIONS, $mayOpen)) {
            $closed[self::REGISTRATIONS] = true;
        }
        if ($person->contactPoints === null && $person->unlinkedChatAccounts === null) {
            $closed[self::MESSAGES] = true;
        }
        if (! array_any(self::ACTIVITY_OPERATIONS, $mayOpen)) {
            $closed[self::ACTIVITY] = true;
        }
        // Only a role reads a person's violations on the admin's page: no relationship opens the tab.
        $disabled = [];
        if (! $caller->mayCall(self::VIOLATIONS_OPERATION)) {
            $closed[self::VIOLATIONS] = true;
            $disabled[self::VIOLATIONS] = NoPermission::WORDS;
        }

        // A closed section shows its heading and why, and nothing else of it: no flag beside its tab.
        $flags = [];
        if (! isset($closed[self::BILLING]) && $person->balance !== null && $person->balance->overdue->amount > 0) {
            $flags[self::BILLING] = self::OVERDUE;
        }

        return new self([
            self::OVERVIEW => 'Overview',
            self::BILLING => 'Billing',
            self::ACCESS => 'Access',
            self::REGISTRATIONS => 'Events',
            self::VIOLATIONS => 'Violations',
            self::MESSAGES => 'Messages',
            self::DETAILS => 'Details',
            self::ACCOUNT => 'Account',
            self::ACTIVITY => 'Activity',
        ], $flags, $closed, $disabled);
    }

    /**
     * Whether the caller may open a section: its cards are drawn and its reads made.
     *
     * @param  string  $section  The section's id.
     */
    public function opens(string $section): bool
    {
        return ! isset($this->closed[$section]);
    }

    /**
     * The kit's sentence a closed section shows in place of its cards; null for one the caller may open.
     *
     * @param  string  $section  The section's id.
     */
    public function closedWords(string $section): ?string
    {
        return $this->opens($section) ? null : NoPermission::WORDS;
    }
}
