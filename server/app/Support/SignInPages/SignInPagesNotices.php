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
 * NTF-1, R42): a sign-in link, a reset link, a link for a fresh proof, and the link that confirms a new
 * sign-in address. Each goes by email only, at once, to the one address it is about, and none can be
 * switched off, since each is asked for by the person or for them, and each is sent to an address on
 * the do-not-send list as well: using the link takes the address off the list (MSG-6, R79). To an
 * address nobody confirmed, the person's name is left out (SEC-14). The link is a secret parameter, so
 * it is put in the message and kept in no record of it, no log line and no audit entry; the message's
 * record keeps the person's name, the organization's name and the minutes the link lives.
 */
final readonly class SignInPagesNotices
{
    /** The emailed sign-in link. */
    public const string SIGN_IN_LINK = 'signIn.link';

    /** The link that sets a new password. */
    public const string RESET_LINK = 'signIn.passwordResetLink';

    /** The emailed link that gives a fresh proof. */
    public const string FRESH_PROOF_LINK = 'signIn.freshProofLink';

    /** The link that confirms a new sign-in address. */
    public const string SIGN_IN_ADDRESS_LINK = 'signIn.signInAddressLink';

    /** The made-up value of each parameter, plain and secret. */
    private const array SAMPLES = [
        'name' => 'Sample Person',
        'organization' => 'Organization name',
        'minutes' => '15',
        'link' => 'https://server.example.org/signIn/links/sample',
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
            self::notice(self::FRESH_PROOF_LINK, 'Confirm it is you',
                'Hello {name}. Open this link to confirm it is you, for what you were doing at {organization}: {link} It works once, within {minutes} minutes. If you were not doing anything there, tell an admin.'),
            self::notice(self::SIGN_IN_ADDRESS_LINK, 'Confirm your new sign-in address',
                'Hello {name}. Open this link to sign in to {organization} with this address from now on: {link} It works once, within {minutes} minutes. If you did not ask for it, you can ignore this message: nothing changes.'),
        ];
    }

    /**
     * One notice by email, its link secret.
     *
     * @param  string  $key  Its key.
     * @param  string  $subject  Its subject.
     * @param  string  $body  Its body.
     */
    private static function notice(string $key, string $subject, string $body): NotificationEntry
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
            defaults: [new Wording(Channel::Email, $subject, $body)],
            samples: self::SAMPLES,
            secretParameters: ['link'],
            typedParameters: ['name' => 'there'],
            askedFor: true,
        );
    }
}
