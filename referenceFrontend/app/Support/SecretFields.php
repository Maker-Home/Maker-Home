<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The fields and the pages by which a sign-in secret passes through the frontend, and the one place
 * that says which they are (docs/design.md LOG-3, SEC-18, D199).
 *
 * A typed password, a code, a recovery code, a passkey's answer and a link's secret are passed on to
 * the server in the body of a call and kept nowhere here. So such a field is never flashed back into
 * the session for a form drawn again (only the address is put back), a link's landing address, whose
 * query carries the link's secret once, is never kept in the session as the previous address, and a
 * failure on a page that takes a secret is drawn as the plain error page, never as the framework's
 * development page, which prints the request's body.
 *
 * A code scanned on the teaching card (`credential`, docs/design.md POR-12), a badge's or a session pass's,
 * is a credential and is kept out of the same places as a sign-in secret.
 *
 * An access card's number, typed or scanned into an admin's form (docs/design.md ACC-6, ACC-18), is a
 * member's secret too ({@see CARD_NAMES}): it is never flashed back into a form drawn again, and a
 * failure on a form that carries one is drawn as the plain error page. It is no sign-in secret, so its
 * form may open in a modal, and may wait for the dialog that confirms it is you, its fields kept apart
 * from the session, encrypted, for the form's life alone (App\Services\Admin\KeptFields).
 */
final class SecretFields
{
    /**
     * The names of the fields that carry a sign-in secret, as the frontend's forms name them and as the
     * server's first-party operations take them.
     *
     * @var list<string>
     */
    public const array NAMES = [
        'password',
        'passwordInUse',
        'password_confirmation',
        'current_password',
        'code',
        'recoveryCode',
        'answer',
        'secret',
        'credential',
    ];

    /**
     * The names of the fields that carry an access card's number, as the frontend's forms name them.
     *
     * @var list<string>
     */
    public const array CARD_NAMES = ['cardNumber'];

    /**
     * Every field kept out of the session, the flashed fields, a pager's links and the development
     * page of a failure: the sign-in secrets and the access cards' numbers. Every place that keeps a
     * secret field out reads this list, and only {@see neverKept()} reads {@see NAMES} alone.
     *
     * @var list<string>
     */
    public const array KEPT_OUT = [...self::NAMES, ...self::CARD_NAMES];

    /**
     * The pages a link lands on with its secret in the query, the landing of a session walk-in code
     * (docs/design.md EVT-40), the landings of a code and a link to sign at a class's check-in (AGR-6), the session pass's page, whose
     * pass is in the address after `#` (EVT-33), and the pages a pay link, a mailing list's links, a no-show's
     * appeal link (EVT-22), a session review's link (EVT-47), a waiting list's link (EVT-31) and the code of a
     * dearer option (EVT-44) open after it, which send no referrer either (docs/design.md SEC-32).
     *
     * @var list<string>
     */
    public const array LINK_LANDINGS = ['sign-in/link', 'confirm/link', 'pay', 'pay/*', 'lists/*', 'membership-invitation', 'membership-invitation/*', 'no-show-appeals/*', 'session-reviews/*', 'waitlist/*', 'option-payment/*', 'walk-in', 'sign', 'sign/open', 'registrations/pass'];

    /**
     * The pages that take a sign-in secret: signing in, the dialog that confirms it is you, and the
     * security pages.
     *
     * @var list<string>
     */
    public const array SECRET_PAGES = ['sign-in', 'sign-in/*', 'confirm', 'confirm/*', 'portal/security/*'];

    /**
     * Whether a request is one whose address carries a link's secret: a link's landing page, or any
     * address whose query has a field of that name. Its address is never kept.
     *
     * @param  Request  $request  The request.
     */
    public static function inUrl(Request $request): bool
    {
        return $request->query->has('secret') || Str::is(self::LINK_LANDINGS, strtolower($request->decodedPath()));
    }

    /**
     * Whether a request takes a sign-in secret: it is for one of the pages that take one, or it carries
     * a field of one of those names, as the dialog's answer does on the page of the form it confirms, or
     * an access card's number.
     *
     * @param  Request  $request  The request.
     */
    public static function inRequest(Request $request): bool
    {
        if (self::inUrl($request) || Str::is(self::SECRET_PAGES, strtolower($request->decodedPath()))) {
            return true;
        }
        foreach (self::KEPT_OUT as $name) {
            if ($request->request->has($name) || $request->query->has($name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a request is one that is never kept while a reauthentication waits (SEC-19): a form whose fields
     * carry a sign-in secret, or a request whose address carries a link's secret.
     *
     * @param  Request  $request  The form, or the page.
     */
    public static function neverKept(Request $request): bool
    {
        if (self::inUrl($request)) {
            return true;
        }
        // NAMES alone, on purpose: an access card's number may wait for the dialog, kept encrypted in
        // KeptFields for the form's life, so a form that carries one is still sent again after it.
        foreach (self::NAMES as $name) {
            if ($request->request->has($name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fields to be put back into a form, with every field that carries a sign-in secret or an access
     * card's number taken out.
     *
     * @param  array<array-key, mixed>  $fields  The fields, as a form sent them.
     * @return array<array-key, mixed>
     */
    public static function without(array $fields): array
    {
        return array_diff_key($fields, array_flip(self::KEPT_OUT));
    }
}
