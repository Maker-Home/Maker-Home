<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;

/**
 * The messages the sign-in pages send by themselves (docs/design.md SEC-20, SEC-32, MEM-21, SEC-59,
 * NTF-1, R42, R95): a sign-in link, a reset link, a link for a reauthentication, a link that allows one
 * change on the security pages, the link that confirms a new sign-in address, the link that undoes a
 * person's own change of it, sent to the address it replaced, the link that confirms an address a
 * person's messages go to, sent to that address, a set-up link, which chooses a first password (MEM-4,
 * W-4), and the link that claims a record the move brought, sent to the address it sets up the sign-in
 * with (MIG-4, W-72). Each goes by email only, at once, to the one address it is about, and none can be
 * switched off, since each is asked for by the person or for them. Each but the set-up link and the
 * claim's link is sent to an address on the do-not-send list as well: using the link takes the address
 * off the list (MSG-6, R79). Those two are sent by the system, not asked for on the pages, so a listed
 * address is sent neither. To an
 * address nobody confirmed, the person's name is left out (SEC-14); the undo's link and the link that
 * confirms an address for messages carry no name at all, since the address the first goes to may be
 * nobody's now and the second's may be somebody else's (R242). Those two links work for days, so each
 * is tried again when it cannot be handed over at once (R249). The link is a secret parameter, so
 * it is put in the message and kept in no record of it, no log line and no audit entry; the message's
 * record keeps the person's name, the organization's name and the minutes the link lives.
 */
final readonly class SignInPagesNotices
{
    /** The emailed sign-in link. */
    public const string SIGN_IN_LINK = 'signIn.link';

    /** The link that sets a new password. */
    public const string RESET_LINK = 'signIn.passwordResetLink';

    /** The emailed link that gives a reauthentication. */
    public const string REAUTHENTICATION_LINK = 'signIn.reauthenticationLink';

    /** The link that confirms a new sign-in address. */
    public const string SIGN_IN_ADDRESS_LINK = 'signIn.signInAddressLink';

    /** The emailed link that allows one change on the security pages. */
    public const string SECURITY_REAUTHENTICATION_LINK = 'signIn.securityReauthenticationLink';

    /** The link that undoes a person's own change of sign-in address, sent to the address it replaced. */
    public const string UNDO_LINK = 'signIn.signInAddressUndoLink';

    /** The link that confirms an address a person's messages go to, sent to that address. */
    public const string MESSAGE_ADDRESS_LINK = 'signIn.messageAddressLink';

    /** The link that chooses a first password, sent to the sign-in address it is for. */
    public const string SET_UP_LINK = 'signIn.setUpLink';

    /** The link that claims a record the move brought, sent to the address it sets up the sign-in with. */
    public const string CLAIM_LINK = 'signIn.claimLink';

    /** The made-up value of each parameter, plain and secret. */
    private const array SAMPLES = [
        'name' => 'Sample Person',
        'organization' => 'Organization name',
        'minutes' => '15',
        'days' => '7',
        'link' => 'https://server.example.org/signIn/links?secret=sample',
    ];

    /**
     * Every notice.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        return [
            self::notice(self::SIGN_IN_LINK, 'Your sign-in link',
                'Hello {name}. Open this link to sign in to {organization}: {link} It works once, within {minutes} minutes. If you did not ask for it, you can ignore this message.'),
            self::notice(self::RESET_LINK, 'Choose a new password',
                'Hello {name}. Open this link to choose a new password for {organization}: {link} It works once, within {minutes} minutes. If you did not ask for it, you can ignore this message: your password has not changed.'),
            self::notice(self::REAUTHENTICATION_LINK, 'Confirm it is you',
                'Hello {name}. Open this link to confirm it is you, for what you were doing at {organization}: {link} It works once, within {minutes} minutes. If you were not doing anything there, tell an admin.'),
            self::notice(self::SIGN_IN_ADDRESS_LINK, 'Confirm your new sign-in address',
                'Hello {name}. Open this link to sign in to {organization} with this address from now on: {link} It works once, within {minutes} minutes. If you did not ask for it, you can ignore this message: nothing changes.'),
            self::notice(self::SECURITY_REAUTHENTICATION_LINK, 'Confirm it is you',
                'Hello {name}. Open this link in the browser you are signed in on, to confirm it is you for a change to how you sign in to {organization}: {link} It works once, within {minutes} minutes. If you did not ask for it, change your password and tell an admin.'),
            self::notice(self::UNDO_LINK, 'Your sign-in address was changed',
                'The address you sign in to {organization} with was changed from this one. If you did not change it, open this link to put this address back and sign out everywhere: {link} It works once, within {days} days.',
                typed: [], lasting: true),
            self::notice(self::MESSAGE_ADDRESS_LINK, 'Confirm the address for your messages',
                'Messages about a member\'s record at {organization} are to come to this address. If you agree, open this link and press the button there: {link} It works once, within {days} days. If you do not know why you got this, you can ignore it: nothing is sent here until it is confirmed.',
                typed: [], lasting: true),
            self::notice(self::SET_UP_LINK, 'Set up how you sign in',
                'Hello {name}. Open this link to choose a password and sign in to {organization}: {link} It works once, within {days} days. If you did not expect it, you can ignore this message.',
                askedFor: false),
            self::notice(self::CLAIM_LINK, 'Your member record is ready for you',
                'Hello {name}. {organization} now keeps its member records here. Open this link to set up how you sign in, with this address: {link} It works once, within {days} days. Until you have set up your sign-in, the page shows nothing of your record. If you did not expect it, you can ignore this message.',
                askedFor: false),
        ];
    }

    /**
     * One notice by email, its link secret.
     *
     * @param  string  $key  Its key.
     * @param  string  $subject  Its subject.
     * @param  string  $body  Its body.
     * @param  array<string, string>  $typed  The parameters a person typed, with their neutral text.
     * @param  bool  $lasting  Whether its link works for days, so it is tried again when it cannot be handed over now (R249).
     * @param  bool  $askedFor  Whether it is a link a person asks for on the pages, which goes to an address
     *                          on the do-not-send list as well (MSG-6, R79).
     */
    private static function notice(string $key, string $subject, string $body, array $typed = ['name' => 'there'], bool $lasting = false, bool $askedFor = true): NotificationEntry
    {
        return new NotificationEntry(
            key: $key,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            channels: [Channel::Email],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body)],
            samples: self::SAMPLES,
            secretParameters: ['link'],
            typedParameters: $typed,
            askedFor: $askedFor,
            lastingLink: $lasting,
        );
    }
}
