<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\SearchEngines;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Program;
use App\ApiClient\ProgramAudience;
use App\ApiClient\ProgramList;
use App\ApiClient\ProgramType;
use App\ApiClient\Refusal;
use App\ApiClient\Session;
use App\ApiClient\SessionList;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Calendar\CalendarFeed;
use App\Support\Addresses\Addresses;
use Illuminate\Contracts\Cache\Factory as Caches;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Response;
use Psr\Log\LoggerInterface;

/**
 * `GET /sitemap.xml`: the frontend's sitemap, the pages a search engine is given to find, each by its canonical
 * address (POR-24; `docs/reference/frontend.md`, Search engines).
 *
 * The calendar on the home page, the Classes page, each class listed on the Classes page (listPrograms as a visitor
 * reads it) and each published session for everyone still to come (listSessions), every page of each by its cursor,
 * as a visitor reads them, with no token. The file is kept in the frontend's cache store for search engines ({@see
 * self::STORE}, config/cache.php) for an hour, so a crawler's visits cost the API one round an hour; it holds
 * nothing but addresses anyone may read. Where a list cannot be read, the file is unavailable for now and kept by
 * nobody.
 */
final readonly class ShowSitemap
{
    /** Where the file is served. */
    public const string URL = '/sitemap.xml';

    /** The cache store the file is kept in: files on the frontend's own storage, which every worker shares. */
    public const string STORE = 'searchEngines';

    /** The key the file is kept under. */
    public const string KEY = 'sitemap';

    /** How long the file is kept, in seconds. */
    public const int KEPT_SECONDS = 3600;

    /** The namespace of a sitemap. */
    private const string NAMESPACE = 'http://www.sitemaps.org/schemas/sitemap/0.9';

    /**
     * @param  ApiPool  $pool  The lists, read as nobody.
     * @param  Addresses  $addresses  Each program's and each session's canonical address.
     * @param  UrlGenerator  $urls  The home and the Classes page.
     * @param  Caches  $caches  The store the file is kept in.
     * @param  LoggerInterface  $log  Where a list that cannot be read is told.
     */
    public function __construct(
        private ApiPool $pool,
        private Addresses $addresses,
        private UrlGenerator $urls,
        private Caches $caches,
        private LoggerInterface $log,
    ) {}

    /**
     * The file, or unavailable while a list cannot be read.
     */
    public function __invoke(): Response
    {
        $store = $this->caches->store(self::STORE);
        $kept = $store->get(self::KEY);
        $file = is_string($kept) ? $kept : $this->made();
        if ($file === null) {
            return new Response("The sitemap cannot be made now. Try again later.\n", 503, ['Content-Type' => 'text/plain; charset=UTF-8', 'Retry-After' => '60', 'Cache-Control' => 'no-store']);
        }
        if (! is_string($kept)) {
            $store->put(self::KEY, $file, self::KEPT_SECONDS);
        }

        return new Response($file, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'max-age='.self::KEPT_SECONDS.', public',
        ]);
    }

    /**
     * The file made from the lists, or null where one cannot be read.
     */
    private function made(): ?string
    {
        $firstPrograms = $this->pool->listPrograms(type: ProgramType::ClassValue, limit: CalendarFeed::PAGE);
        $firstSessions = $this->pool->listSessions(state: 'published', audience: ProgramAudience::Everyone, coming: true, limit: CalendarFeed::PAGE);
        $this->pool->send();
        $programs = $this->programs($firstPrograms);
        $sessions = $this->sessions($firstSessions);
        if ($programs === null || $sessions === null) {
            return null;
        }
        $addresses = [$this->urls->route('public.home'), $this->urls->route('public.classes')];
        foreach ($programs as $program) {
            $addresses[] = $this->addresses->program($program);
        }
        foreach ($sessions as $session) {
            $addresses[] = $this->addresses->session($session);
        }
        $lines = ['<?xml version="1.0" encoding="UTF-8"?>', '<urlset xmlns="'.self::NAMESPACE.'">'];
        foreach (array_unique($addresses) as $address) {
            $lines[] = '  <url><loc>'.htmlspecialchars($address, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</loc></url>';
        }
        $lines[] = '</urlset>';

        return implode("\n", $lines)."\n";
    }

    /**
     * Every class the Classes page lists, every page by its cursor; null where a page cannot be read.
     *
     * @param  PendingCall<ProgramList>  $first  The first page, sent with the round.
     * @return list<Program>|null
     */
    private function programs(PendingCall $first): ?array
    {
        $items = [];
        $call = $first;
        for ($page = 0; $page < CalendarFeed::MOST_PAGES; $page++) {
            $result = $this->answer($call, 'listPrograms');
            if (! $result instanceof ProgramList) {
                return null;
            }
            array_push($items, ...$result->items);
            if ($result->nextCursor === null) {
                break;
            }
            $call = $this->pool->listPrograms(type: ProgramType::ClassValue, cursor: $result->nextCursor, limit: CalendarFeed::PAGE);
        }

        return $items;
    }

    /**
     * Every published session for everyone still to come, every page by its cursor; null where a page
     * cannot be read.
     *
     * @param  PendingCall<SessionList>  $first  The first page, sent with the round.
     * @return list<Session>|null
     */
    private function sessions(PendingCall $first): ?array
    {
        $items = [];
        $call = $first;
        for ($page = 0; $page < CalendarFeed::MOST_PAGES; $page++) {
            $result = $this->answer($call, 'listSessions');
            if (! $result instanceof SessionList) {
                return null;
            }
            array_push($items, ...$result->items);
            if ($result->nextCursor === null) {
                break;
            }
            $call = $this->pool->listSessions(state: 'published', audience: ProgramAudience::Everyone, coming: true, cursor: $result->nextCursor, limit: CalendarFeed::PAGE);
        }

        return $items;
    }

    /**
     * One page's answer, or null for a page refused or one that cannot be read.
     *
     * @template TList of object
     *
     * @param  PendingCall<TList>  $call  The page's call.
     * @param  string  $operation  Its operation, for the log.
     * @return TList|null
     */
    private function answer(PendingCall $call, string $operation): ?object
    {
        try {
            $result = $call->answer();
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('A list of the sitemap could not be read', ['operation' => $operation, 'reason' => $failure->getMessage()]);

            return null;
        }

        return $result instanceof Refusal ? null : $result;
    }
}
