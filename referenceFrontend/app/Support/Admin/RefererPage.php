<?php

declare(strict_types=1);

namespace App\Support\Admin;

use Illuminate\Http\Request;

/**
 * The page a press or a form was sent from, read from the request's Referer, so its answer goes back to
 * the page it was made on (docs/codingStandards.md, Pages: a press acts in place): public/assets/parts.js
 * and public/assets/modal.js then redraw that page in place, and the address in the browser does not
 * change under the person. It is the one rule every such place keeps: one form opened from two pages (an
 * item's from the Store's list and from its own page), a press drawn on two pages (a tool's on the list
 * and on its page, a roster at an event's address and at a meeting's), a list kept as the person
 * filtered it.
 *
 * The Referer is believed only where it begins with this frontend's own scheme, host and "/", as the
 * request states them, and its path is exactly one of the pages the caller allows. Of it only the query
 * is carried; where it leads is always the caller's own page. With no Referer, or any other, it answers
 * nothing, and the caller goes where it went before.
 */
final class RefererPage
{
    /**
     * The page the request was sent from, with the Referer's query (a list's page or filters), where the
     * Referer is this frontend's address at the path of one of the pages given: that page as given, with
     * the query; null where it names another page, another host, or nothing.
     *
     * @param  Request  $request  The press or the form sent.
     * @param  string  ...$pages  The pages allowed, each as the route names it, whole; a page's own query is not compared.
     */
    public static function at(Request $request, string ...$pages): ?string
    {
        $from = (string) $request->headers->get('referer', '');
        $path = self::pathOf($request, $from);
        if ($path === null) {
            return null;
        }
        foreach ($pages as $page) {
            if (parse_url($page, PHP_URL_PATH) === $path) {
                $query = parse_url($from, PHP_URL_QUERY);

                return is_string($query) && $query !== '' ? $page.'?'.$query : $page;
            }
        }

        return null;
    }

    /**
     * The path of the page the request was sent from, where its Referer is an address of this frontend;
     * null where it is another host's, or there is none. For a caller that allows a set of pages it cannot
     * list (every meeting of one roster), which then holds the path to that set itself.
     *
     * @param  Request  $request  The press or the form sent.
     */
    public static function path(Request $request): ?string
    {
        return self::pathOf($request, (string) $request->headers->get('referer', ''));
    }

    /**
     * The path of an address of this frontend: one that begins with the request's own scheme, host and
     * "/"; null for an address elsewhere, or none.
     *
     * @param  Request  $request  The request, whose scheme and host are this frontend's.
     * @param  string  $address  The address, whole.
     */
    public static function pathOf(Request $request, string $address): ?string
    {
        if (! str_starts_with($address, $request->getSchemeAndHttpHost().'/')) {
            return null;
        }
        $path = parse_url($address, PHP_URL_PATH);

        return is_string($path) ? $path : null;
    }
}
