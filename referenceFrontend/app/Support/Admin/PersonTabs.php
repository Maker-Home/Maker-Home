<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Person;
use App\Support\Kit\NoPermission;

/**
 * The tabs under the head of the admin's pages for one person (docs/design.md ADM-2, PAY-32): each a page
 * of the person, offered where its page exists. Overview is the person's page itself, which the caller
 * already reads. Billing is the payer's billing, drawn disabled with the kit's sentence for a caller who
 * may not see a person's money (docs/codingStandards.md, Pages), and flagged "Overdue" while the person's
 * balance has an amount past its due day.
 * Messages is the messages sent to the person and the channels that reach them, offered where the read
 * gave the caller either: the contact points, of the profile class, or the chat accounts untied by hand,
 * which the read gives exactly where the caller may see the record of the person's messages. The tabs
 * are made from the person's record as it was read for the page, so they ask the API for nothing.
 */
final readonly class PersonTabs
{
    /** The route of the Overview tab, the person's page. */
    public const string OVERVIEW = 'admin.people.show';

    /** The route of the Billing tab, the payer's billing. */
    public const string BILLING = 'admin.billing.payer';

    /** The route of the Messages tab, the messages sent to the person and their channels. */
    public const string MESSAGES = 'admin.people.messages';

    /** The word of the Billing tab's flag. */
    public const string OVERDUE = 'Overdue';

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
     * @param  bool  $mayOpenBilling  Whether the caller may see a person's money, which Billing shows.
     */
    public static function of(Person $person, bool $mayOpenBilling): self
    {
        $tabs = [self::OVERVIEW => 'Overview'];
        $flags = [];
        $tabs[self::BILLING] = 'Billing';
        if ($person->balance !== null && $person->balance->overdue->amount > 0) {
            $flags[self::BILLING] = self::OVERDUE;
        }
        $disabled = $mayOpenBilling ? [] : [self::BILLING => NoPermission::WORDS];
        if ($person->contactPoints !== null || $person->untiedChatAccounts !== null) {
            $tabs[self::MESSAGES] = 'Messages';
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
