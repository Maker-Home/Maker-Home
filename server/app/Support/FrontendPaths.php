<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Every path of the reference frontend that the server names in a message, a link or an answer, in one place
 * (docs/design.md POR-24; docs/codingStandards.md, Pages). A link is built from the frontend's address setting
 * and one of these. A path is lowercase words with hyphens between them, as the frontend's routes are. A path
 * that ends in `/` is followed by a record's id. A path with `{name}` in it is filled by {@see with()}.
 *
 * The server's own sign-in pages are the server's and are not named here.
 */
final class FrontendPaths
{
    /** The frontend's sign-in form. */
    public const string SIGN_IN = '/sign-in';

    /** Where the frontend's sign-in form sends the address and the password. */
    public const string SIGN_IN_PASSWORD = '/sign-in/password';

    /** The address the frontend's sign-in comes back to, which it is registered with as a client. */
    public const string SIGN_IN_RETURN = '/sign-in/return';

    /** Where a link of the sign-in pages lands on a first-party frontend. */
    public const string SIGN_IN_LINK = '/sign-in/link';

    /** Where the frontend signs a browser out. */
    public const string SIGN_OUT = '/sign-out';

    /** Where a reauthentication's link asked through a first-party frontend lands. */
    public const string CONFIRM_LINK = '/confirm/link';

    /** Where a payer comes back to from a payment company's page after going through with it. */
    public const string CHECKOUT_RETURN = '/checkout/return';

    /** Where a payer comes back to from a payment company's page after turning back. */
    public const string CHECKOUT_CANCEL = '/checkout/cancel';

    /** The portal's home. */
    public const string PORTAL = '/portal';

    /** The portal's board of classes taught. */
    public const string PORTAL_TEACHING = '/portal/teaching';

    /** A class's card in the portal's teaching, followed by the session's id. */
    public const string PORTAL_TEACHING_SESSION = '/portal/teaching/';

    /** The messages of one registration, on its class's card in the portal's teaching. */
    public const string PORTAL_TEACHING_REGISTRATION_MESSAGES = '/portal/teaching/{sessionId}/registrations/{registrationId}/messages';

    /** The messages of one's own registration in the portal. */
    public const string PORTAL_REGISTRATION_MESSAGES = '/portal/registrations/{registrationId}/messages';

    /** The portal's page of referrals. */
    public const string PORTAL_REFERRALS = '/portal/referrals';

    /** An agreement to sign in the portal, followed by the document's id. */
    public const string PORTAL_AGREEMENT = '/portal/agreements/';

    /** A child's page in the portal, followed by the child's person id. */
    public const string PORTAL_CHILD = '/portal/profile/children/';

    /** A document's page in the portal, followed by the document's id. */
    public const string PORTAL_DOCUMENT = '/portal/documents/';

    /** The portal's store. */
    public const string PORTAL_STORE = '/portal/store';

    /** The portal's payments. */
    public const string PORTAL_PAYMENTS = '/portal/payments';

    /**
     * A session's public page, followed by the session's id alone. The frontend's address of the page carries
     * the words of its program's name and its day after the id (docs/design.md POR-24); the page answers the
     * address by the id alone with a permanent redirect to it, so the server never makes the words.
     */
    public const string SESSION = '/sessions/';

    /** Joining. */
    public const string JOIN = '/join';

    /** Joining with a referral code, followed by the code. */
    public const string JOIN_WITH_REFERRAL = '/join?referral=';

    /** Where a pay link lands. */
    public const string PAY = '/pay';

    /** Where a mailing list's confirmation link lands. */
    public const string LIST_CONFIRM = '/lists/confirm';

    /** Where a mailing list's link to manage a subscription lands. */
    public const string LIST_MANAGE = '/lists/manage';

    /** Where a waitlist's offer link lands. */
    public const string WAITLIST_LINK = '/waitlist/open';

    /** Where a link to sign an agreement lands. */
    public const string SIGNATURE_REQUEST_LINK = '/sign/open';

    /** Where a link to manage a registration lands. */
    public const string REGISTRATION_MANAGE = '/registrations/manage';

    /** Where a link that confirms a registration's address lands. */
    public const string REGISTRATION_CONFIRM_ADDRESS = '/registrations/confirm-address';

    /** A registration's pass. */
    public const string REGISTRATION_PASS = '/registrations/pass';

    /** Where a link that invites a person onto a membership lands. */
    public const string MEMBERSHIP_INVITATION = '/membership-invitation';

    /** Where a no-show's appeal link lands. */
    public const string NO_SHOW_APPEAL_LINK = '/no-show-appeals/open';

    /** Where a session review's link lands. */
    public const string SESSION_REVIEW_LINK = '/session-reviews/open';

    /** A person's page in the admin screens, followed by the person's id. */
    public const string ADMIN_PERSON = '/admin/people/';

    /** A session's page in the admin screens, followed by the session's id. */
    public const string ADMIN_SESSION = '/admin/sessions/';

    /** A task list's page in the admin screens, followed by the task list's key. */
    public const string ADMIN_TASK_LIST = '/admin/task-lists/';

    /** The admin screens' reports. */
    public const string ADMIN_REPORTS = '/admin/reports';

    /** A run of a report in the admin screens, under its report's page. */
    public const string ADMIN_REPORT_RUN_PAGE = '/admin/reports/{reportKey}/runs/{reportRunId}';

    /** An import run of a plugin in the admin screens. */
    public const string ADMIN_IMPORT_RUN = '/admin/plugins/{pluginId}/runs/{importRunId}';

    /**
     * A path with each `{name}` in it replaced by its value, each value encoded for a path.
     *
     * @param  string  $path  One of these paths.
     * @param  array<string, string>  $values  The value of each name.
     */
    public static function with(string $path, array $values): string
    {
        $filled = $path;
        foreach ($values as $name => $value) {
            $filled = str_replace('{'.$name.'}', rawurlencode($value), $filled);
        }

        return $filled;
    }
}
