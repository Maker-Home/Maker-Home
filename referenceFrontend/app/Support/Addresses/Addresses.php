<?php

declare(strict_types=1);

namespace App\Support\Addresses;

use App\ApiClient\Program;
use App\ApiClient\Session;
use App\Services\Admin\OrganizationTime;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\Store;

/**
 * The one maker of a link to a program's page or a session's page (docs/design.md POR-24;
 * docs/codingStandards.md, Pages): the id, then the words of the title ({@see Words}), from the answer the
 * page already holds. A program's words are its name's; a session's are its program's name and the day it
 * starts on in the organization's time zone, as the page shows it, as `laser-cutter-basics-2026-01-10`.
 *
 * A link made where only the id is held, as the page a press comes back to, is the address by the id alone
 * ({@see programById()}, {@see sessionById()}): the page answers it with a permanent redirect to the address
 * with the words ({@see redirect()}), so the server, which names a session's page by its id in a message,
 * never makes the words either. Where the press was made on that very page, as its Referer says, the press
 * comes back to the page's own address, words and all, so an answer drawn in place stays on the page
 * (public/assets/parts.js compares the page's path) and no redirect is taken.
 */
final readonly class Addresses
{
    /** The length of a day as a session's words end with it, `Y-m-d`, with the hyphen before it. */
    private const int DAY = 11;

    /**
     * @param  UrlGenerator  $urls  The frontend's addresses.
     * @param  OrganizationTime  $organization  The time zone a session's day is written in.
     * @param  Request  $request  The request, whose Referer names the page a press was made on.
     */
    public function __construct(private UrlGenerator $urls, private OrganizationTime $organization, private Request $request) {}

    /**
     * A program's page.
     *
     * @param  Program  $program  The program, as readProgram or listPrograms answers it.
     * @param  bool  $absolute  Whether the address is whole, or the path alone.
     */
    public function program(Program $program, bool $absolute = true): string
    {
        return $this->programNamed($program->id, $program->name, $absolute);
    }

    /**
     * A program's page, from its id and its name where the answer held names the program alone.
     *
     * @param  string  $programId  The program's id.
     * @param  string  $name  The program's name.
     * @param  bool  $absolute  Whether the address is whole, or the path alone.
     */
    public function programNamed(string $programId, string $name, bool $absolute = true): string
    {
        $words = Words::of($name);

        return $this->urls->route('public.classes.program', ['programId' => $programId, ...($words === '' ? [] : ['words' => $words])], $absolute);
    }

    /**
     * A program's page by its id alone, which redirects to the address with the words.
     *
     * @param  string  $programId  The program's id.
     * @param  bool  $absolute  Whether the address is whole, or the path alone.
     */
    public function programById(string $programId, bool $absolute = true): string
    {
        return $this->pressedOn('programs', $programId, $absolute) ?? $this->urls->route('public.classes.program', ['programId' => $programId], $absolute);
    }

    /**
     * A session's page.
     *
     * @param  Session  $session  The session, as readSession or listSessions answers it, whole or short.
     * @param  bool  $absolute  Whether the address is whole, or the path alone.
     */
    public function session(Session $session, bool $absolute = true): string
    {
        return $this->urls->route('sessions.show', ['sessionId' => $session->id, 'words' => self::sessionWords($session->program->name, $session->startsOn)], $absolute);
    }

    /**
     * A session's page, from its id, its program's name and when it starts, where the answer held is not
     * the session's own.
     *
     * @param  string  $sessionId  The session's id.
     * @param  string  $programName  The name of the session's program.
     * @param  \DateTimeImmutable  $startsAt  When the session starts.
     * @param  bool  $absolute  Whether the address is whole, or the path alone.
     */
    public function sessionNamed(string $sessionId, string $programName, \DateTimeImmutable $startsAt, bool $absolute = true): string
    {
        $day = $startsAt->setTimezone($this->organization->zone())->format('Y-m-d');

        return $this->urls->route('sessions.show', ['sessionId' => $sessionId, 'words' => self::sessionWords($programName, $day)], $absolute);
    }

    /**
     * A session's page by its id alone, which redirects to the address with the words.
     *
     * @param  string  $sessionId  The session's id.
     * @param  bool  $absolute  Whether the address is whole, or the path alone.
     */
    public function sessionById(string $sessionId, bool $absolute = true): string
    {
        return $this->pressedOn('sessions', $sessionId, $absolute) ?? $this->urls->route('sessions.show', ['sessionId' => $sessionId], $absolute);
    }

    /**
     * The permanent redirect (308) to a page's right address where the request's path is not it, keeping
     * the query; null where it is. What the last request flashed is kept for one request more, so a press
     * that came back to the address by the id alone still draws its result on the page it lands on.
     *
     * @param  Request  $request  The page's request.
     * @param  string  $address  The page's right address, whole.
     */
    public function redirect(Request $request, string $address): ?RedirectResponse
    {
        $path = (string) parse_url($address, PHP_URL_PATH);
        if ($request->getPathInfo() === ($path === '' ? '/' : $path)) {
            return null;
        }
        $session = $request->hasSession() ? $request->session() : null;
        if ($session instanceof Store) {
            $session->reflash();
        }
        $query = $request->getQueryString();

        return new RedirectResponse($address.($query === null ? '' : '?'.$query), 308);
    }

    /**
     * The page's own address with its words, where the request was sent from it, as its Referer on this
     * host says; null where it was sent from anywhere else.
     *
     * @param  string  $first  The first segment of the page's path, `programs` or `sessions`.
     * @param  string  $id  The record's id.
     * @param  bool  $absolute  Whether the address is whole, or the path alone.
     */
    private function pressedOn(string $first, string $id, bool $absolute): ?string
    {
        $from = $this->request->headers->get('referer');
        $parts = is_string($from) ? parse_url($from) : false;
        if (! is_array($parts) || ($parts['host'] ?? null) !== $this->request->getHost()) {
            return null;
        }
        $path = $parts['path'] ?? '';
        if (preg_match('#\A/'.$first.'/'.preg_quote($id, '#').'/[a-z0-9]+(?:-[a-z0-9]+)*\z#', $path) !== 1) {
            return null;
        }

        return $absolute ? $this->urls->to($path) : $path;
    }

    /**
     * A session's words: its program's name, cut to leave room for the day, then the day.
     *
     * @param  string  $programName  The program's name.
     * @param  string  $day  The day it starts on, `Y-m-d`.
     */
    private static function sessionWords(string $programName, string $day): string
    {
        $name = Words::of($programName, Words::LENGTH - self::DAY);

        return $name === '' ? $day : $name.'-'.$day;
    }
}
