<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use App\Support\Admin\FormInput;
use App\Support\Admin\RefererPage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\Store;

/**
 * Where a record's page was opened from, where that is no list it steps through (docs/design.md ADM-1,
 * docs/codingStandards.md, Pages): another page of the admin screens, as a person's account or an invoice,
 * whose address, its query included, is the page's way back (<x-stepping>, Back alone). The page's query
 * carries it in the same field as a list's address ({@see ListAddress::FIELD}), so every link and press of
 * the page that keeps that field keeps the way back, as it keeps a list's. A press made on another page that
 * leads to the record's page names that page itself ({@see self::on()}). A link from another page carries
 * nothing: the page, opened with a Referer that is another page of the admin screens, answers with its own
 * address carrying the Referer's ({@see self::redirect()}), what the last press flashed kept across it, so
 * the way back stands in the address and a press that redraws the page in place keeps it.
 *
 * Only a page of the admin screens is a way back ({@see self::believed()}): a path of this site that
 * {@see ListAddress::parts()} reads, under `/admin/`. The Referer is believed only as {@see RefererPage}
 * believes it. A Referer that is the page itself, or a page under its path (its own forms), is no place it
 * was opened from. A way back that is not believed draws the page's own Back, and is never followed.
 */
final class OpenedFrom
{
    /** The words of where Back leads, after "Back to", for a page that is not the page's own way back. */
    public const string ELSEWHERE = 'the page you came from';

    /** The path every way back begins with: a page of the admin screens. */
    private const string ADMIN = '/admin/';

    /**
     * The answer that sends the page to its own address with the place it was opened from in its query,
     * where its query carries none and its Referer is another page of the admin screens; null where the
     * page is drawn as asked. What the last press flashed for the page (its sentence, a refusal, what was
     * typed) is kept for the page the answer leads to.
     *
     * @param  Request  $request  The record page's request.
     */
    public static function redirect(Request $request): ?RedirectResponse
    {
        if ($request->query->has(ListAddress::FIELD)) {
            return null;
        }
        $referer = (string) $request->headers->get('referer', '');
        $path = RefererPage::pathOf($request, $referer);
        $own = $request->getPathInfo();
        if ($path === null || $path === $own || str_starts_with($path, rtrim($own, '/').'/')) {
            return null;
        }
        $query = parse_url($referer, PHP_URL_QUERY);
        $from = is_string($query) && $query !== '' ? $path.'?'.$query : $path;
        if (! self::believed($from)) {
            return null;
        }
        $session = $request->hasSession() ? $request->session() : null;
        if ($session instanceof Store) {
            $session->reflash();
        }

        return new RedirectResponse($request->url().'?'.http_build_query([...$request->query->all(), ListAddress::FIELD => $from]), 303);
    }

    /**
     * The way back alone for a page not stepped through its list: to the page it was opened from, where its
     * query carries a page of the admin screens, or else to where the page leads back to by its nature.
     * Where both are the same page, it is named as the page names it.
     *
     * @param  Request  $request  The record page's request.
     * @param  string  $back  Where the page leads back to by its nature, whole or as a path.
     * @param  string  $to  What that is, as words after "Back to".
     */
    public static function backAlone(Request $request, string $back, string $to): Steps
    {
        $from = FormInput::query($request, ListAddress::FIELD);
        if ($from === null || ! self::believed($from)) {
            return Steps::backAlone($back, $to);
        }

        return Steps::backAlone($from, parse_url($from, PHP_URL_PATH) === parse_url($back, PHP_URL_PATH) ? $to : self::ELSEWHERE);
    }

    /**
     * The address of a record's page that a press made on another page leads to, with that page as the way
     * back: the page the press was made on, as its Referer gives it with its query, where it is the page
     * given; the page given otherwise (a form drawn as a page of its own, with script off).
     *
     * @param  Request  $request  The press.
     * @param  string  $address  The record's page, whole, as its route draws it.
     * @param  string  $page  The page the press is made on, as a path, as its route draws it with no query.
     */
    public static function on(Request $request, string $address, string $page): string
    {
        $from = RefererPage::at($request, $page) ?? $page;
        if (! self::believed($from)) {
            $from = $page;
        }

        return $address.(str_contains($address, '?') ? '&' : '?').http_build_query([ListAddress::FIELD => $from]);
    }

    /**
     * The place a page was opened from, as its query carries it, to keep in the address of each link and
     * press of the page: a list's address or another page's, where given. Nothing checks it but its length, so
     * it is only a query value: the address a press goes to is {@see self::afterGone()}.
     *
     * @param  Request  $request  The page's or the press's request.
     * @return array<string, string>
     */
    public static function kept(Request $request): array
    {
        $given = FormInput::query($request, ListAddress::FIELD);

        return $given !== null && strlen($given) <= ListAddress::LENGTH ? [ListAddress::FIELD => $given] : [];
    }

    /**
     * The place a page was opened from, as {@see kept()} gives it from the query, or, where the query carries
     * none, as the form carries it among its fields: a form sent again after the dialog that confirms it is the
     * person comes to the bare address, its fields kept. It is passed on only as a query value, and believed
     * only where a page reads it as its way back. It is never an address to go to: that is {@see self::afterGone()}.
     * Beside it, a search's place among its lines ({@see Stepping::AT}), from the query or else the form, a whole
     * number of at most three digits, so a page stepped through a search keeps its stepping across the dialog.
     *
     * @param  Request  $request  The press, or the form sent again after the dialog.
     * @return array<string, string>
     */
    public static function keptOrSent(Request $request): array
    {
        $kept = self::kept($request);
        $sent = FormInput::filled($request, ListAddress::FIELD);
        if ($kept === [] && $sent !== null && strlen($sent) <= ListAddress::LENGTH) {
            $kept = [ListAddress::FIELD => $sent];
        }
        $at = FormInput::query($request, Stepping::AT) ?? FormInput::filled($request, Stepping::AT);
        if ($kept !== [] && $at !== null && preg_match('/^[1-9]\d{0,2}$/', $at) === 1) {
            $kept[Stepping::AT] = $at;
        }

        return $kept;
    }

    /**
     * Where the browser goes once the record a press was made on is gone (deleted, retired), so its page can
     * be no way back: the place the record's page was opened from, as the press's query carries it, where it
     * is believed ({@see self::believed()}: a path of this site under `/admin/`, with no `.` or `..` step,
     * never a scheme or a host); the fallback given otherwise. The one way a press reads that place as an
     * address to go to: everywhere else it is passed on only as a query value ({@see self::kept()}).
     *
     * @param  Request  $request  The press.
     * @param  string  $fallback  Where to go where the place is not believed or not given, as a path of this site.
     * @return string The place, a path of this site with its query, or the fallback.
     */
    public static function afterGone(Request $request, string $fallback): string
    {
        $from = FormInput::query($request, ListAddress::FIELD);

        return $from !== null && self::believed($from) ? $from : $fallback;
    }

    /**
     * Whether an address is believed as a way back: a path of this site, as {@see ListAddress::parts()}
     * reads one, of a page of the admin screens.
     *
     * @param  string  $address  The address, which nothing trusts.
     */
    private static function believed(string $address): bool
    {
        $parts = ListAddress::parts($address);

        return $parts !== null && str_starts_with($parts['path'] ?? '', self::ADMIN);
    }
}
