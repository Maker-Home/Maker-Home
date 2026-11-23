<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Services\Agreements\PersonUnder18OfSignAgainDue;
use App\Services\Notifications\NoticeValues;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;

/**
 * The notices that ask a member brought by the import for what they lack (docs/design.md MIG-24, MEM-18,
 * AGR-8, NTF-1, NTF-3): the agreements the areas at the top list that are not on file for them, in one
 * notice that names each with a link to sign its current version, and their ID check, where the areas at the
 * top list it and none is on record. A person under 18 is asked for the agreements with words of their own,
 * that they and a parent or guardian sign each, and each guardian on record of theirs is asked to sign each
 * for them, each while their own part is still to sign. Every message of the three carries the list of what is
 * left to sign, whatever wording an admin saved. The ID check carries no link: it is made in person.
 * Each is about the person's own record, so none can be turned off. The part sends them by itself
 * ({@see ImportedMembersAsked}), so none names a hook.
 */
final class ImportedMembersNotices
{
    /** A member brought by the import is asked to sign the agreements not on file for them. */
    public const string AGREEMENTS_ASKED = 'imports.agreementsAsked';

    /** A person under 18 brought by the import is asked to sign the agreements not on file for them with a parent or guardian. */
    public const string AGREEMENTS_ASKED_MINOR = 'imports.agreementsAskedMinor';

    /** A guardian on record is asked to sign the agreements not on file for a person under 18 brought by the import. */
    public const string AGREEMENTS_ASKED_GUARDIAN = 'imports.agreementsAskedGuardian';

    /** A member brought by the import is asked to bring a photo ID for their ID check. */
    public const string IDENTITY_CHECK_ASKED = 'imports.identityCheckAsked';

    /** The parameter that lists each agreement still to sign, one a line: its title, then the link to the page that signs its current version. */
    public const string TO_SIGN = 'toSign';

    /** The parameter that says from which day the doors ask for the agreements; empty where no such day is still to come. */
    public const string DOORS_ASK_FROM = 'doorsAskFrom';

    /** The parameter that names the child, in a guardian's notice. */
    public const string CHILD = 'child';

    /** The parameter that says how a parent or guardian signs where none is on record; empty otherwise. */
    public const string NO_GUARDIAN = PersonUnder18OfSignAgainDue::NO_GUARDIAN;

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = [
        ...NoticeValues::SAMPLES,
        self::TO_SIGN => "Shop safety rules: https://members.example.org/portal/agreements/3vQ8mW2pK7rT1xY5zB9nC4/versions/2\nCode of conduct: https://members.example.org/portal/agreements/7kD2fH9sL4qW8eR1tY6uP3/versions/1",
        self::DOORS_ASK_FROM => ' From Monday, the doors ask for them.',
    ];

    /**
     * Every notice of the asking.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $agreements = "Hello {name}. {organization} keeps a signed copy of each of its agreements for every member, and these of yours are not on file yet.{doorsAskFrom} Sign each here:\n{toSign}";
        $under18 = "Hello {name}. {organization} keeps a signed copy of each of its agreements for every member, and these of yours are not on file yet. You and a parent or guardian sign each.{noGuardian}{doorsAskFrom} Sign each here:\n{toSign}";
        $guardian = "Hello {name}. {organization} keeps a signed copy of each of its agreements for every member, and these for {child} are not on file yet. You and {child} sign each.{doorsAskFrom} Sign for {child} here:\n{toSign}";
        $identity = 'Hello {name}. {organization} checks every member\'s ID once, in person. Bring a photo ID the next time you are at the space and ask for your ID check.';

        return [
            self::entry(self::AGREEMENTS_ASKED, [Wording::long('Please sign the agreements', $agreements), Wording::short($agreements)], self::SAMPLES, NoticeValues::TYPED, [self::TO_SIGN]),
            self::entry(self::AGREEMENTS_ASKED_MINOR, [Wording::long('Please sign the agreements with a parent or guardian', $under18), Wording::short($under18)], [...self::SAMPLES, self::NO_GUARDIAN => PersonUnder18OfSignAgainDue::NO_GUARDIAN_WORDS], NoticeValues::TYPED, [self::TO_SIGN]),
            self::entry(
                self::AGREEMENTS_ASKED_GUARDIAN,
                [Wording::long('Please sign the agreements for {child}', $guardian), Wording::short($guardian)],
                [...self::SAMPLES, self::CHILD => 'Sample Child', self::TO_SIGN => "Shop safety rules: https://members.example.org/portal/profile/children/sampleChild/agreements/3vQ8mW2pK7rT1xY5zB9nC4/versions/2\nCode of conduct: https://members.example.org/portal/profile/children/sampleChild/agreements/7kD2fH9sL4qW8eR1tY6uP3/versions/1"],
                [...NoticeValues::TYPED, self::CHILD => 'the person you are on record for'],
                [self::TO_SIGN],
            ),
            self::entry(self::IDENTITY_CHECK_ASKED, [Wording::long('Please bring a photo ID for your ID check', $identity), Wording::short($identity)], NoticeValues::SAMPLES, NoticeValues::TYPED),
        ];
    }

    /**
     * One notice to a person, by email or a chat direct message, that cannot be turned off.
     *
     * @param  string  $key  Its key.
     * @param  list<Wording>  $defaults  Its wording.
     * @param  array<string, string>  $samples  Its made-up values.
     * @param  array<string, string>  $typed  Its parameters a person typed, with their neutral text.
     * @param  list<string>  $carried  The parameters every message of it carries whatever its wording: the list
     *                                 of what is left to sign, so a wording an admin saved without it still
     *                                 names each agreement with its link.
     */
    private static function entry(string $key, array $defaults, array $samples, array $typed, array $carried = []): NotificationEntry
    {
        return new NotificationEntry(
            key: $key,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: $defaults,
            samples: $samples,
            typedParameters: $typed,
            alwaysCarried: $carried,
        );
    }
}
