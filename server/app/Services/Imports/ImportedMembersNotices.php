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
 * AGR-8, NTF-1, NTF-3): the waiver, where none is on file for them, with a link to sign its current
 * version, and their ID check, where none is on record. A person under 18 is asked for the waiver with
 * words of their own, that they and a parent or guardian sign it, and each guardian on record of theirs is
 * asked to sign it for them, each while their own part is still to sign. The ID check carries no link: it
 * is made in person. Each is about the person's own record, so none can be turned off. The part sends
 * them by itself ({@see ImportedMembersAsked}), so none names a hook.
 */
final class ImportedMembersNotices
{
    /** A member brought by the import is asked to sign the waiver. */
    public const string WAIVER_ASKED = 'imports.waiverAsked';

    /** A person under 18 brought by the import is asked to sign the waiver with a parent or guardian. */
    public const string WAIVER_ASKED_MINOR = 'imports.waiverAskedMinor';

    /** A guardian on record is asked to sign the waiver for a person under 18 brought by the import. */
    public const string WAIVER_ASKED_GUARDIAN = 'imports.waiverAskedGuardian';

    /** A member brought by the import is asked to bring a photo ID for their ID check. */
    public const string IDENTITY_CHECK_ASKED = 'imports.identityCheckAsked';

    /** The parameter that links to the page that signs the waiver's current version. */
    public const string SIGN_LINK = 'signLink';

    /** The parameter that says from which day the doors ask for the waiver; empty where no such day is still to come. */
    public const string DOORS_ASK_FROM = 'doorsAskFrom';

    /** The parameter that names the child, in a guardian's notice. */
    public const string CHILD = 'child';

    /** The parameter that says how a parent or guardian signs where none is on record; empty otherwise. */
    public const string NO_GUARDIAN = PersonUnder18OfSignAgainDue::NO_GUARDIAN;

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = [
        ...NoticeValues::SAMPLES,
        self::SIGN_LINK => 'https://members.example.org/portal/agreements/3vQ8mW2pK7rT1xY5zB9nC4/versions/2',
        self::DOORS_ASK_FROM => ' From Monday, the doors ask for it.',
    ];

    /**
     * Every notice of the asking.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $waiver = 'Hello {name}. {organization} keeps the waiver on file for every member, and yours is not on file yet.{doorsAskFrom} Sign it here: {signLink}';
        $under18 = 'Hello {name}. {organization} keeps the waiver on file for every member, and yours is not on file yet. You and a parent or guardian sign it.{noGuardian}{doorsAskFrom} Sign it here: {signLink}';
        $guardian = 'Hello {name}. {organization} keeps the waiver on file for every member, and the one for {child} is not on file yet. You and {child} sign it.{doorsAskFrom} Sign for {child} here: {signLink}';
        $identity = 'Hello {name}. {organization} checks every member\'s ID once, in person. Bring a photo ID the next time you are at the space and ask for your ID check.';

        return [
            self::entry(self::WAIVER_ASKED, [Wording::long('Please sign the waiver', $waiver), Wording::short($waiver)], self::SAMPLES, NoticeValues::TYPED),
            self::entry(self::WAIVER_ASKED_MINOR, [Wording::long('Please sign the waiver with a parent or guardian', $under18), Wording::short($under18)], [...self::SAMPLES, self::NO_GUARDIAN => PersonUnder18OfSignAgainDue::NO_GUARDIAN_WORDS], NoticeValues::TYPED),
            self::entry(
                self::WAIVER_ASKED_GUARDIAN,
                [Wording::long('Please sign the waiver for {child}', $guardian), Wording::short($guardian)],
                [...self::SAMPLES, self::CHILD => 'Sample Child', self::SIGN_LINK => 'https://members.example.org/portal/profile/children/sampleChild/agreements/3vQ8mW2pK7rT1xY5zB9nC4/versions/2'],
                [...NoticeValues::TYPED, self::CHILD => 'the person you are on record for'],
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
     */
    private static function entry(string $key, array $defaults, array $samples, array $typed): NotificationEntry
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
        );
    }
}
