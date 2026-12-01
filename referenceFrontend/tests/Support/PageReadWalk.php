<?php

declare(strict_types=1);

namespace Tests\Support;

use App\ApiClient\ApiTransport;
use App\Services\Api\ApiCallLog;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Api\ApiCallRecord;
use App\Support\SignIn\TokenGrant;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Psr\Clock\ClockInterface;

/**
 * The walk of every page the frontend declares, each read by a person signed in who holds every
 * permission, against an API that answers every call with a sample success ({@see SampleAnswersTransport}),
 * to see how each page sends its reads (docs/codingStandards.md, Pages: a page that needs several answers
 * asks for them at once). A page is every route of the web group that answers a GET, each id of its path
 * filled with a sample id; what it answers does not matter, only the calls it made, read from the
 * frontend's own record of them ({@see ApiCallRecord}), with the answer each was given beside it.
 *
 * A read sent alone is one sent through the client (`roundSize` 0) or a round of one. Two reads sent
 * alone one after the other are a fault where the second carries nothing the first answered: no sample id
 * of the first's answer stands in the second's path or query, so the two could have been sent together.
 * The read of who is calling goes alone, so a read sent alone after it is not counted: it is the first
 * round, of one read where the page and its shell have one. A read sent alone before it is.
 *
 * Used by a test of the frontend's Feature suite (it needs the application and its kernel).
 */
trait PageReadWalk
{
    /** The read of who is calling, which goes alone, and after which the page's first round may be one read. */
    private const string WHO_IS_CALLING = 'readCurrentToken';

    /** A sample id for a route's parameter: 22 letters and digits. */
    private const string ROUTE_ID = 'RouteRouteRouteRoute01';

    /**
     * Read every page, and give what each made.
     *
     * @return array<string, array{controller: string, status: int, calls: list<array{operation: string, path: string, alone: bool, round: ?int, roundSize: int, fromBefore: bool}>, faults: list<string>}>
     *                                                                                                                                                                                                      By the page's address.
     */
    protected function walkEveryPage(): array
    {
        $walked = [];
        foreach ($this->pages() as $route) {
            $uri = self::address($route);
            if ($uri === null) {
                continue;
            }
            $this->asANewRequest();
            $now = \DateTimeImmutable::createFromInterface($this->app->make(ClockInterface::class)->now());
            $api = new SampleAnswersTransport($now);
            $this->app->instance(ApiTransport::class, $api);
            // A page that opens no session does not begin the record of its calls, so it is begun here.
            $this->app->make(ApiCallLog::class)->begin([]);
            $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', $now->getTimestamp() + 600))->toArray()]);
            $status = $this->get($uri)->getStatusCode();
            $made = $this->app->make(ApiCallLog::class)->made();
            $calls = self::calls($made, $api->calls);
            $walked[$uri] = ['controller' => $route->getActionName(), 'status' => $status, 'calls' => $calls, 'faults' => self::faults($calls)];
            $this->flushSession();
        }

        return $walked;
    }

    /**
     * Each call of a page with how it was sent, and whether it carries an id the call before it answered.
     *
     * @param  list<ApiCallRecord>  $made  The calls, as the frontend recorded them.
     * @param  list<array{method: string, path: string, query: array<string, string>, answer: string}>  $sent  The same calls, as the API was asked them, with each answer.
     * @return list<array{operation: string, path: string, alone: bool, round: ?int, roundSize: int, fromBefore: bool}>
     */
    private static function calls(array $made, array $sent): array
    {
        $calls = [];
        $before = '';
        foreach ($made as $index => $record) {
            $asked = $sent[$index] ?? ['path' => $record->path, 'query' => [], 'answer' => ''];
            preg_match_all(SampleAnswersTransport::SAMPLE, $asked['path'].' '.implode(' ', $asked['query']), $carried);
            $fromBefore = false;
            foreach ($carried[0] as $id) {
                $fromBefore = $fromBefore || str_contains($before, $id);
            }
            $calls[] = [
                'operation' => $record->operation,
                'path' => $record->method.' '.$record->path,
                'alone' => $record->roundSize <= 1,
                'round' => $record->round,
                'roundSize' => $record->roundSize,
                'fromBefore' => $fromBefore,
            ];
            $before = $asked['answer'];
        }

        return $calls;
    }

    /**
     * The pairs of reads a page sent alone, one after the other, that could have been sent together.
     *
     * @param  list<array{operation: string, path: string, alone: bool, round: ?int, roundSize: int, fromBefore: bool}>  $calls  The page's calls.
     * @return list<string> Each as "first, then second".
     */
    private static function faults(array $calls): array
    {
        $faults = [];
        foreach ($calls as $index => $call) {
            $previous = $calls[$index - 1] ?? null;
            if ($previous === null || ! $previous['alone'] || ! $call['alone'] || $call['fromBefore']
                || ! str_starts_with($previous['path'], 'GET ') || ! str_starts_with($call['path'], 'GET ')
                || $previous['operation'] === self::WHO_IS_CALLING) {
                continue;
            }
            $faults[] = $previous['operation'].', then '.$call['operation'];
        }

        return $faults;
    }

    /**
     * The routes of the web group that answer a GET.
     *
     * @return list<Route>
     */
    private function pages(): array
    {
        $pages = [];
        foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
            if (in_array('GET', $route->methods(), true) && in_array('web', $route->middleware(), true) && $route->getActionName() !== 'Closure') {
                $pages[] = $route;
            }
        }

        return $pages;
    }

    /**
     * A route's address with each parameter filled with a sample id, or a value its constraint takes.
     *
     * @param  Route  $route  The route.
     * @return ?string Null where a parameter takes nothing a sample gives.
     */
    private static function address(Route $route): ?string
    {
        $uri = '/'.ltrim($route->uri(), '/');
        foreach ($route->parameterNames() as $name) {
            $pattern = $route->wheres[$name] ?? null;
            $value = null;
            foreach ([self::ROUTE_ID, 'sample', '1'] as $tried) {
                if ($pattern === null || preg_match('#^(?:'.$pattern.')$#', $tried) === 1) {
                    $value = $tried;
                    break;
                }
            }
            if ($value === null) {
                return null;
            }
            $uri = (string) preg_replace('/\{'.preg_quote($name, '/').'\??\}/', $value, $uri);
        }

        return $uri;
    }
}
