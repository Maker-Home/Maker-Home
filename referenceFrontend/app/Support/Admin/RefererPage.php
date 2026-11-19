<?php

declare(strict_types=1);

namespace App\Support\Admin;

use Illuminate\Http\Request;

/**
 * The page a form was sent from, where one form is opened from two pages (docs/codingStandards.md, Pages: a
 * press acts in place). A save answers with the page it was made on, so public/assets/parts.js and
 * public/assets/modal.js redraw that page in place and the address in the browser does not change under
 * the person: the Store's list and an item's page both open an item's form, and an item's page and a
 * unit's both open a unit's. The browser's Referer names the page, and is believed only where it is this
 * frontend's own address at the path asked about.
 */
final class RefererPage
{
    /**
     * The address the form was sent from, with its query (a list's page or filters), where the Referer
     * is this frontend's address at the path of the page given; null where it names another page, another
     * host, or nothing.
     *
     * @param  Request  $request  The form sent.
     * @param  string  $page  The page asked about, as the route names it, whole; its query is not compared.
     */
    public static function at(Request $request, string $page): ?string
    {
        $from = (string) $request->headers->get('referer', '');
        $parts = parse_url($from);
        $path = parse_url($page, PHP_URL_PATH);
        if (! is_array($parts) || ! is_string($path) || ! str_starts_with($from, $request->getSchemeAndHttpHost().'/') || ($parts['path'] ?? null) !== $path) {
            return null;
        }
        $query = $parts['query'] ?? '';

        return $query === '' ? $page : $page.'?'.$query;
    }
}
