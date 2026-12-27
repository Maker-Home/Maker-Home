<?php

declare(strict_types=1);

namespace Tests;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\TraceRequest;
use App\Services\Contract\ResponseSchemaCheck;
use App\Support\Api\EntityTagHeader;
use App\Support\Api\OpaqueResponse;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\PathRecords;
use App\Support\Api\RecordTag;
use App\Support\Api\RefusalResponse;
use App\Support\Api\ResponseWriter;
use App\Support\Contract\ContractError;
use App\Support\Contract\DescribedOperation;
use App\Support\Contract\RespondsWithFileRange;
use App\Support\PublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\LoggedExceptionCollection;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\Api\ApiTestResponse;

/**
 * The base of every test of an operation (docs/codingStandards.md, Tests): it calls the operation as a
 * caller would, through the whole kernel and every step of the API layer, and checks each answer against
 * what the operation declares.
 *
 * Every answer carries a request id and `Cache-Control: no-store`. A success has the status the
 * operation declares (200 with a body, 204 without, unless it declares another) and a body that is a
 * JSON object, but for a stored file, which is its bytes. A refusal is exactly the one envelope, with a code from the catalogue that the operation
 * can answer and the status that code's type gives. A failure is the same envelope with its own code.
 * Each answer is also checked against the schema the contract gives its operation, and an answer whose
 * body is one record carries that record's tag as `ETag`. A test that compares an answer whole compares it
 * through {@see self::withoutTags()}, since a record's tag is made from all of it.
 */
abstract class ApiTestCase extends TestCase
{
    /**
     * @var array<string, DescribedOperation> Each operation an answer was checked against, as the contract
     *                                        writes it, by its method, path and controller, kept for the
     *                                        life of the process: the code it is read from does not change
     *                                        while the tests run, and reading it is most of a check's cost.
     */
    private static array $described = [];

    /**
     * Call an operation and check the answer against its declarations.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query: `/api/v1/people/<id>?limit=5`.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send, such as `Authorization`.
     * @return TestResponse<Response>
     */
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $server = $this->transformHeadersToServerVars($headers);
        $content = '';
        if ($body !== null) {
            $content = json_encode((object) $body, JSON_THROW_ON_ERROR);
            $server['CONTENT_TYPE'] = 'application/json';
        }
        $response = $this->call($method, $uri, [], [], [], $server, $content);
        $this->assertRespondsAsDeclared($response);

        return $response;
    }

    /**
     * The headers of a write that takes its record's version tag, as a client sends them
     * (API-26): those given, with `If-Match` set to the `ETag` the record's read gives the same caller now.
     * Where the read gives no tag, as to a caller who may not read the record, the headers are given as
     * they are, and the write is refused for its own reason.
     *
     * @param  string  $readUri  The path of the record's read.
     * @param  array<string, string>  $headers  The write's headers, the caller's among them.
     * @return array<string, string>
     */
    protected function withTagOf(string $readUri, array $headers): array
    {
        $tag = $this->call('GET', $readUri, [], [], [], $this->transformHeadersToServerVars(array_diff_key($headers, ['Idempotency-Key' => true])))->headers->get(EntityTagHeader::HEADER);

        return is_string($tag) ? [...$headers, RequireIfMatch::HEADER => $tag] : $headers;
    }

    /**
     * Call a write as a client that read its record first (API-26): with `If-Match` set to the
     * tag the record's read gives the same caller now, where the write takes its record's tag and the caller
     * sent none ({@see self::withTagOfWritten()}), and checked as {@see self::callOperation()} checks it. For a
     * test of something else than the tag: a test of the tag sends it by hand.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The write's path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send, such as `Authorization`.
     * @return TestResponse<Response>
     */
    protected function callOperationFromRead(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        return $this->callOperation($method, $uri, $body, $this->withTagOfWritten($method, $uri, $body, $headers));
    }

    /**
     * The headers of a write as a client that read its record first sends them: those given, with `If-Match`
     * set to the tag of the record the write declares it takes, read from the longest part of its path that a
     * read of one record answers, as the contract names a write's record (`/api/v1/memberships/<id>` for
     * `/api/v1/memberships/<id>/cancellation`), or, for a record named by nothing of its own, from the read at
     * its type's name (`/api/v1/checkoutState`), with the purchase's secret the body or the query carries where
     * one does. A record with no read of one takes its row's tag in the list that gives it ({@see self::rowOfWritten()}):
     * the list its path names (`/api/v1/savedViews` for `/api/v1/savedViews/<id>`), on whichever page it stands, or,
     * for a record of one person's, the list of theirs (`/api/v1/people/<id>/teachingOffers`). One given in several
     * shapes whose read gives the caller none takes the tag of another shape it is given
     * ({@see self::otherShapesOfWritten()}).
     * Where the write takes no tag, sends one already, names no route, or has no such read, or where that read
     * gives the caller no tag, the headers are given as they are.
     *
     * @param  string  $method  The write's HTTP method.
     * @param  string  $uri  The write's path, with any query.
     * @param  ?array<string, mixed>  $body  The write's body.
     * @param  array<string, string>  $headers  The write's headers, the caller's among them.
     * @return array<string, string>
     */
    protected function withTagOfWritten(string $method, string $uri, ?array $body, array $headers): array
    {
        $routes = $this->app->make('router')->getRoutes();
        $path = (string) parse_url($uri, PHP_URL_PATH);
        try {
            $route = $routes->match(Request::create($path, $method));
        } catch (\Throwable) {
            return $headers;
        }
        if (isset($headers[RequireIfMatch::HEADER]) || $this->app->make(OperationDeclarations::class)->read($route)->ifMatchOf === null) {
            return $headers;
        }
        $named = $this->app->make(OperationDeclarations::class)->read($route)->ifMatchOf;
        $row = $this->rowOfWritten($named, $route);
        if ($row !== null) {
            return $this->withTagOfRow($row[0], $row[1], $headers);
        }
        $segments = explode('/', trim($path, '/'));
        $value = in_array($named, $route->parameterNames(), true) ? $route->parameter($named) : null;
        $at = is_string($value) ? array_search($value, $segments, true) : false;
        $reads = [];
        // A read of the record holds its id: a shorter path is its list.
        for ($count = count($segments); $count > (is_int($at) ? $at : 2); $count--) {
            $reads[] = '/'.implode('/', array_slice($segments, 0, $count));
        }
        if (! in_array($named, $route->parameterNames(), true)) {
            // A record named by nothing of its own is read at its type's name: `/api/v1/checkoutState`.
            $reads[] = '/'.$segments[0].'/'.$segments[1].'/'.$named;
        }
        foreach ($reads as $read) {
            try {
                $routes->match(Request::create($read, 'GET'));
            } catch (\Throwable) {
                continue;
            }
            parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
            $secret = $body['secret'] ?? $query['secret'] ?? null;

            $tagged = $this->withTagOf(is_string($secret) ? $read.'?secret='.rawurlencode($secret) : $read, $headers);
            foreach (isset($tagged[RequireIfMatch::HEADER]) ? [] : $this->otherShapesOfWritten($named, $route) as [$list, $isRecord]) {
                $tagged = $this->withTagOfRow($list, $isRecord, $headers);
                if (isset($tagged[RequireIfMatch::HEADER])) {
                    break;
                }
            }

            return $tagged;
        }
        if (! is_int($at) || $at <= 2) {
            return $headers;
        }
        $tagged = $this->withRowTagOfEveryPage('/'.implode('/', array_slice($segments, 0, $at)), $value, $headers);
        if (isset($tagged[RequireIfMatch::HEADER])) {
            return $tagged;
        }
        try {
            $record = $this->app->make(PathRecords::class)->resolverFor($named)->resolve($value, []);
        } catch (\Throwable) {
            return $tagged;
        }
        if (! $record instanceof Model || ! is_int($record->getAttribute('person_id'))) {
            return $tagged;
        }
        // A record of one person's is listed among theirs too, which they read where they may not read the whole list.
        $personId = DB::table('people')->where('id', $record->getAttribute('person_id'))->value('public_id');

        return is_string($personId) ? $this->withRowTagOfEveryPage('/'.$segments[0].'/'.$segments[1].'/people/'.$personId.'/'.$segments[$at - 1], $value, $headers) : $headers;
    }

    /**
     * The row of a list whose field has the value, on whichever page of the list it stands, as the list gives
     * it to the caller now; null where no row has it.
     *
     * @param  string  $listUri  The path of the list.
     * @param  string  $field  The field of a row that names the record: `key`.
     * @param  string  $value  Its value.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return ?array<array-key, mixed>
     */
    protected function listRowOf(string $listUri, string $field, string $value, array $headers): ?array
    {
        $server = $this->transformHeadersToServerVars($headers);
        $cursor = null;
        do {
            $page = $this->call('GET', $cursor === null ? $listUri : $listUri.(str_contains($listUri, '?') ? '&' : '?').'cursor='.rawurlencode($cursor), [], [], [], $server)->json();
            foreach (is_array($page['items'] ?? null) ? $page['items'] : [] as $item) {
                if (is_array($item) && ($item[$field] ?? null) === $value) {
                    return $item;
                }
            }
            $cursor = is_string($page['nextCursor'] ?? null) ? $page['nextCursor'] : null;
        } while ($cursor !== null);

        return null;
    }

    /**
     * The headers of a write whose record has no read of one and takes the tag of its row of a list
     * (API-26): those given, with `If-Match` set to the `etag` of the row whose `id` is the one
     * given, on whichever page of the list it stands, as the list gives it to the same caller now. Where no
     * row has it, or the list refuses the caller, the headers are given as they are.
     *
     * @param  string  $listUri  The path of the list: the write's path up to the record's id.
     * @param  string  $id  The record's id.
     * @param  array<string, string>  $headers  The write's headers, the caller's among them.
     * @return array<string, string>
     */
    protected function withRowTagOfEveryPage(string $listUri, string $id, array $headers): array
    {
        return $this->withRowTagOf($listUri, 'id', $id, $headers);
    }

    /**
     * Where a write takes the tag of a record that has no read of one, the list that gives its row and how its
     * row is known there (API-26): a check-in in its session's check-ins, a time entry in its
     * class's entries, a session request in its person's requests, a category in the categories
     * in use, an instructor of a program in the program's instructors, and a membership's switch row in the
     * list of the move off the import source. Null for any other record.
     *
     * @param  string  $named  The name the write's `If-Match` names.
     * @param  Route  $route  The write's route, bound to its path.
     * @return ?array{0: string, 1: \Closure(array<mixed>): bool} The list's path, and whether a row is the record's.
     */
    private function rowOfWritten(string $named, Route $route): ?array
    {
        $value = static fn (string $parameter): string => $route->originalParameter($parameter) ?? '';
        $byId = static fn (string $id): \Closure => static fn (array $row): bool => ($row['id'] ?? null) === $id;

        return match ($named) {
            'checkInId' => ['/api/v1/sessions/'.DB::table('check_ins')->join('registrations', 'registrations.id', '=', 'check_ins.registration_id')->join('sessions', 'sessions.id', '=', 'registrations.session_id')->where('check_ins.public_id', $value('checkInId'))->value('sessions.public_id').'/checkIns?limit=200', $byId($value('checkInId'))],
            'timeEntry' => ['/api/v1/sessions/'.$value('sessionId').'/timeEntries?limit=200', static fn (array $row): bool => is_array($row['instructor'] ?? null) && ($row['instructor']['id'] ?? null) === $value('personId')],
            'sessionRequestId' => ['/api/v1/people/'.DB::table('session_requests')->join('people', 'people.id', '=', 'session_requests.person_id')->where('session_requests.public_id', $value('sessionRequestId'))->value('people.public_id').'/sessionRequests?limit=200', $byId($value('sessionRequestId'))],
            'categoryId' => ['/api/v1/categories?limit=200', $byId($value('categoryId'))],
            'roleGrantId' => ['/api/v1/roleGrants?limit=200', $byId($value('roleGrantId'))],
            'freeMonthGrantId' => ['/api/v1/memberships/'.DB::table('free_month_grants')->join('memberships', 'memberships.id', '=', 'free_month_grants.membership_id')->where('free_month_grants.public_id', $value('freeMonthGrantId'))->value('memberships.public_id').'/freeMonthGrants?limit=200', $byId($value('freeMonthGrantId'))],
            'programInstructor' => ['/api/v1/programs/'.$value('programId').'/instructors?limit=200', static fn (array $row): bool => is_array($row['person'] ?? null) && ($row['person']['id'] ?? null) === $value('personId')],
            'billerSwitch' => ['/api/v1/billerSwitches?limit=200', static fn (array $row): bool => is_array($row['membership'] ?? null) && ($row['membership']['id'] ?? null) === $value('membershipId')],
            default => null,
        };
    }

    /**
     * Where a write takes the tag of a record given in several shapes and its read gives the caller none, the
     * lists of its other shapes, in the order a client of the caller finds them, and how its row is known in each
     * (API-26): a registration as the roster gives it in its session's roster, as an instructor of
     * the class finds it, and as its person's no-shows give it, as an admin who decides no-shows finds it. None
     * for any other record.
     *
     * @param  string  $named  The name the write's `If-Match` names.
     * @param  Route  $route  The write's route, bound to its path.
     * @return list<array{0: string, 1: \Closure(array<mixed>): bool}> Each list's path, and whether a row is the record's.
     */
    private function otherShapesOfWritten(string $named, Route $route): array
    {
        if ($named !== 'registrationId') {
            return [];
        }
        $id = $route->originalParameter($named) ?? '';
        $row = DB::table('registrations')->join('sessions', 'sessions.id', '=', 'registrations.session_id')->join('people', 'people.id', '=', 'registrations.person_id')
            ->where('registrations.public_id', $id)->first(['sessions.public_id as session', 'people.public_id as person']);

        return [
            ['/api/v1/sessions/'.($row->session ?? '').'/registrations?limit=200', static fn (array $item): bool => ($item['id'] ?? null) === $id],
            ['/api/v1/people/'.($row->person ?? '').'/noShows?limit=200', static fn (array $item): bool => is_array($item['registration'] ?? null) && ($item['registration']['id'] ?? null) === $id],
        ];
    }

    /**
     * The headers of a write whose record has no read of one, with `If-Match` set to the `etag` of its row in
     * a list the same caller is given now, page by page; the headers as they are where no row is it.
     *
     * @param  string  $listUri  The path of the list.
     * @param  \Closure(array<mixed>): bool  $isRecord  Whether a row is the record's.
     * @param  array<string, string>  $headers  The write's headers, the caller's among them.
     * @return array<string, string>
     */
    private function withTagOfRow(string $listUri, \Closure $isRecord, array $headers): array
    {
        $cursor = null;
        do {
            $page = $this->call('GET', $listUri.($cursor === null ? '' : '&cursor='.rawurlencode($cursor)), [], [], [], $this->transformHeadersToServerVars(array_diff_key($headers, ['Idempotency-Key' => true])));
            $items = $page->json('items');
            foreach (is_array($items) ? $items : [] as $item) {
                if (is_array($item) && $isRecord($item) && is_string($item[RecordTag::FIELD] ?? null)) {
                    return [...$headers, RequireIfMatch::HEADER => $item[RecordTag::FIELD]];
                }
            }
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $headers;
    }

    /**
     * Pay an invoice with its payer's saved method as a client that read it first: with the tag of the
     * invoice and the amount due its read gave the same caller ({@see shownToPay()}).
     *
     * @param  string  $invoiceId  The invoice's public id.
     * @param  array<string, string>  $headers  The write's headers, the caller's among them.
     * @return TestResponse<Response>
     */
    protected function payInvoiceFromRead(string $invoiceId, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoiceId.'/pay', $this->shownToPay($invoiceId, $headers), $headers);
    }

    /**
     * The body of paying an invoice with its payer's saved method as a client that read it sends it
     * (PAY-16): as `expectedTotal`, the amount due the invoice's read gives the caller. Where the
     * read gives the caller no amount, the amount sent is nothing, in the invoice's currency, which the call
     * holds them to as it holds anyone.
     *
     * @param  string  $invoiceId  The invoice's public id.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return array{expectedTotal: array{amount: int, currency: string}}
     */
    protected function shownToPay(string $invoiceId, array $headers): array
    {
        $due = $this->call('GET', '/api/v1/invoices/'.$invoiceId, [], [], [], $this->transformHeadersToServerVars(array_diff_key($headers, ['Idempotency-Key' => true, RequireIfMatch::HEADER => true])))->json('amountDue');

        return ['expectedTotal' => is_array($due) && is_int($due['amount'] ?? null) && is_string($due['currency'] ?? null)
            ? ['amount' => $due['amount'], 'currency' => $due['currency']]
            : ['amount' => 0, 'currency' => (string) DB::table('invoices')->where('public_id', $invoiceId)->value('currency')]];
    }

    /**
     * The headers of a write whose record has no read of one and takes the tag of its row of a list
     * (API-26): those given, with `If-Match` set to the `etag` of the row whose field has the
     * value, on whichever page of the list it stands, as the list gives it to the same caller now. Where no row
     * has it, or the list refuses the caller, the headers are given as they are.
     *
     * @param  string  $listUri  The path of the list.
     * @param  string  $field  The field of a row that names the record: `key`.
     * @param  string  $value  Its value.
     * @param  array<string, string>  $headers  The write's headers, the caller's among them.
     * @return array<string, string>
     */
    protected function withRowTagOf(string $listUri, string $field, string $value, array $headers): array
    {
        $server = $this->transformHeadersToServerVars(array_diff_key($headers, ['Idempotency-Key' => true]));
        $cursor = null;
        do {
            $page = $this->call('GET', $cursor === null ? $listUri : $listUri.(str_contains($listUri, '?') ? '&' : '?').'cursor='.rawurlencode($cursor), [], [], [], $server)->json();
            foreach (is_array($page['items'] ?? null) ? $page['items'] : [] as $item) {
                if (is_array($item) && ($item[$field] ?? null) === $value && is_string($item[RecordTag::FIELD] ?? null)) {
                    return [...$headers, RequireIfMatch::HEADER => $item[RecordTag::FIELD]];
                }
            }
            $cursor = is_string($page['nextCursor'] ?? null) ? $page['nextCursor'] : null;
        } while ($cursor !== null);

        return $headers;
    }

    /**
     * The headers of a write whose record has no read of one and takes the tag it carries where an answer nests
     * it (API-26), such as a signature among an agreement's signatures: those given, with
     * `If-Match` set to the `etag` of the record whose `id` is the one given, found anywhere in the answer the
     * same caller is given now. Where none has it, the headers are given as they are.
     *
     * @param  string  $uri  The path of the read or the list that answers the record.
     * @param  string  $id  The record's id, or its key.
     * @param  array<string, string>  $headers  The write's headers, the caller's among them.
     * @param  string  $field  The field that names the record: `id`, or `key` for a record named by a key.
     * @return array<string, string>
     */
    protected function withTagFoundIn(string $uri, string $id, array $headers, string $field = 'id'): array
    {
        $find = static function (mixed $answer) use (&$find, $id, $field): ?string {
            if (! is_array($answer)) {
                return null;
            }
            if (($answer[$field] ?? null) === $id && is_string($answer[RecordTag::FIELD] ?? null)) {
                return $answer[RecordTag::FIELD];
            }
            foreach ($answer as $value) {
                $found = $find($value);
                if ($found !== null) {
                    return $found;
                }
            }

            return null;
        };
        $tag = $find($this->call('GET', $uri, [], [], [], $this->transformHeadersToServerVars(array_diff_key($headers, ['Idempotency-Key' => true])))->json());

        return $tag === null ? $headers : [...$headers, RequireIfMatch::HEADER => $tag];
    }

    /**
     * Walk a list to its end, each page asked for the list's total (API-5), and hold that every page says
     * the same total, that every page but the last is full, and that the total is the number of items the
     * walk was given: a caller cut to part of a list is told how many of it they are given, and no more.
     *
     * @param  string  $listUri  The list's address, with any filter of its own.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  int  $limit  The size of each page.
     * @return list<array<string, mixed>> The items walked, in order.
     */
    protected function walkedWithTotal(string $listUri, array $headers, int $limit = 1): array
    {
        $items = [];
        $totals = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $listUri.(str_contains($listUri, '?') ? '&' : '?').http_build_query(['limit' => $limit, 'returnTotalSize' => 'true', ...($cursor === null ? [] : ['cursor' => $cursor])]), headers: $headers)->assertStatus(200);
            /** @var list<array<string, mixed>> $given */
            $given = (array) $page->json('items');
            $cursor = $page->json('nextCursor');
            if (is_string($cursor)) {
                $this->assertCount($limit, $given, "{$listUri}: every page but the last is full.");
            }
            $items = [...$items, ...$given];
            $totals[] = [$page->json('totalSize'), $page->json('totalSizeIsMore')];
        } while (is_string($cursor));
        $this->assertSame([[count($items), false]], array_values(array_unique($totals, SORT_REGULAR)), "{$listUri}: every page says the total, and it is what the walk was given.");

        return $items;
    }

    /**
     * Call an operation with a body that is not JSON, a file's bytes or a form, and check the answer
     * against its declarations.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  string  $body  The body as it is sent.
     * @param  string  $contentType  What it is said to be.
     * @param  array<string, string>  $headers  Headers to send, such as `Authorization`.
     * @return TestResponse<Response>
     */
    protected function callOperationWithBody(string $method, string $uri, string $body, string $contentType, array $headers = []): TestResponse
    {
        $server = [...$this->transformHeadersToServerVars($headers), 'CONTENT_TYPE' => $contentType];
        $parameters = [];
        if ($contentType === 'application/x-www-form-urlencoded') {
            // A form is read into the request's fields, as PHP reads one that arrives.
            parse_str($body, $parameters);
        }
        $response = $this->call($method, $uri, $parameters, [], [], $server, $body);
        $this->assertRespondsAsDeclared($response);

        return $response;
    }

    /**
     * Everything about an answer that its operation's contract does not allow, the operation described
     * once a process.
     *
     * @param  Route  $route  The operation's route.
     * @param  string  $controller  The operation's controller, which names the operation with the route.
     * @param  int  $status  The answer's status.
     * @param  string  $content  The answer's body as sent.
     * @return list<string>
     */
    private function problemsAsDeclared(Route $route, string $controller, int $status, string $content): array
    {
        $described = $this->described($route, $controller);
        if (is_array($described)) {
            return $described;
        }

        return $this->app->make(ResponseSchemaCheck::class)->problemsOf($described, $status, $content);
    }

    /**
     * The operation as the contract writes it, described once a process; or why it cannot be written.
     *
     * @param  Route  $route  The operation's route.
     * @param  string  $controller  The operation's controller, which names the operation with the route.
     * @return DescribedOperation|list<string>
     */
    private function described(Route $route, string $controller): DescribedOperation|array
    {
        $key = $route->methods()[0].' '.$route->uri().' '.$controller;
        if (! isset(self::$described[$key])) {
            try {
                self::$described[$key] = $this->app->make(ResponseSchemaCheck::class)->describe($route);
            } catch (ContractError $error) {
                return ['the operation cannot be written into the contract: '.implode('; ', $error->problems)];
            }
        }

        return self::$described[$key];
    }

    /**
     * Check that every header of an answer is one its response declares, the frame names for every answer, or HTTP
     * gives it (API-1). A call that reached no operation is not checked.
     *
     * @param  TestResponse<Response>  $response  The answer.
     */
    protected function assertHeadersAsDeclared(TestResponse $response): void
    {
        $route = $response->baseRequest instanceof Request ? $response->baseRequest->route() : null;
        $operations = $this->app->make(OperationDeclarations::class);
        if (! $route instanceof Route || ! $operations->isOperation($route)) {
            return;
        }
        $described = $this->described($route, $operations->read($route)->controller);
        $names = array_map('strval', array_keys($response->headers->allPreserveCase()));
        $this->assertSame([], is_array($described) ? $described : $this->app->make(ResponseSchemaCheck::class)->headerProblemsOf($described, $response->getStatusCode(), $names), 'Every header of the answer is declared.');
    }

    /**
     * Check one answer against what the operation it reached declares.
     *
     * @param  TestResponse<Response>  $response  The answer.
     */
    protected function assertRespondsAsDeclared(TestResponse $response): void
    {
        $this->assertMatchesRegularExpression(PublicId::PATTERN, (string) $response->headers->get(TraceRequest::HEADER), 'Every answer carries its request id.');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'), 'Every answer to the API carries no-store.');

        $route = $response->baseRequest instanceof Request ? $response->baseRequest->route() : null;
        $operations = $this->app->make(OperationDeclarations::class);
        $declaration = $route instanceof Route && $operations->isOperation($route) ? $operations->read($route) : null;
        $status = $response->getStatusCode();
        $content = $response->baseResponse instanceof StreamedResponse ? (string) $response->streamedContent() : (string) $response->getContent();
        if ($route instanceof Route && $declaration !== null) {
            $this->assertSame([], $this->problemsAsDeclared($route, $declaration->controller, $status, $content), 'The answer is what its operation declares in the contract.');
            $this->assertHeadersAsDeclared($response);
        }
        $decoded = str_starts_with($content, '{') ? json_decode($content, false) : null;
        $tag = $decoded instanceof \stdClass ? ($decoded->{RecordTag::FIELD} ?? null) : null;
        $this->assertSame(is_string($tag) ? $tag : null, $response->headers->get(EntityTagHeader::HEADER), 'An answer whose body is one record carries its tag as ETag, and no other answer carries one.');

        if ($status >= 200 && $status < 300) {
            $this->assertNotNull($declaration, 'Only an operation answers with a success.');
            // A range of a file is answered 206, by an operation that declares it answers one.
            $ranged = $status === 206 && class_exists($declaration->controller) && (new \ReflectionClass($declaration->controller))->getAttributes(RespondsWithFileRange::class) !== [];
            $this->assertSame($ranged ? 206 : ($declaration->responseStatus ?? ($content === '' && ! $response->baseResponse instanceof OpaqueResponse ? 204 : 200)), $status, 'The answer has the status the operation declares.');
            // A text document is the text its operation declares, which the check of the contract above holds it to.
            $text = str_starts_with((string) $response->headers->get('Content-Type'), 'text/');
            if ($content !== '' && ! $text && ! $response->baseResponse instanceof OpaqueResponse && ! $response->baseResponse instanceof StreamedResponse) {
                $this->assertInstanceOf(\stdClass::class, json_decode($content, false, 512, JSON_THROW_ON_ERROR), 'A body is a JSON object, but for a plugin\'s own answer or a text document.');
            }

            return;
        }

        $envelope = json_decode($content, false, 512, JSON_THROW_ON_ERROR);
        $this->assertInstanceOf(\stdClass::class, $envelope);
        $this->assertSame(['error'], array_keys((array) $envelope), 'A refusal is the one envelope.');
        $error = $envelope->error;
        $this->assertInstanceOf(\stdClass::class, $error);
        $code = RefusalCode::tryFrom((string) $error->code);
        $fields = match ($code) {
            RefusalCode::PermissionMissing => ['code', 'message', 'devMessage', 'fields', 'permission'],
            RefusalCode::AudienceExcludes => ['code', 'message', 'devMessage', 'fields', 'audience'],
            RefusalCode::CertificationRequired => ['code', 'message', 'devMessage', 'fields', 'certifications'],
            // A submission of attendance names the registrations the caller is given, which may be none.
            RefusalCode::RequirementsNotMet => match (true) {
                property_exists($error, 'registrations') => ['code', 'message', 'devMessage', 'fields', 'registrations'],
                property_exists($error, 'certifications') => ['code', 'message', 'devMessage', 'fields', 'certifications'],
                default => ['code', 'message', 'devMessage', 'fields'],
            },
            RefusalCode::AlreadyCheckedIn => ['code', 'message', 'devMessage', 'fields', 'checkIn'],
            RefusalCode::CancelsLinked => ['code', 'message', 'devMessage', 'fields', 'linked'],
            RefusalCode::ChangeRequestPending => ['code', 'message', 'devMessage', 'fields', 'changeRequest'],
            RefusalCode::NotRegistered => ['code', 'message', 'devMessage', 'fields', 'seatFree'],
            RefusalCode::CredentialNotAccepted => ['code', 'message', 'devMessage', 'fields', 'reason'],
            RefusalCode::PriceChanged => ['code', 'message', 'devMessage', 'fields', 'total'],
            RefusalCode::RegistrationBlocked => ['code', 'message', 'devMessage', 'fields', 'blockedUntil'],
            RefusalCode::TooEarly => ['code', 'message', 'devMessage', 'fields', 'opensAt'],
            default => ['code', 'message', 'devMessage', 'fields'],
        };
        $this->assertSame($fields, array_keys((array) $error), 'The envelope has exactly its four fields, a missing permission names it in a fifth, a set the caller is not in names it in a fifth, certifications a class requires or whose requirements are not met name them in a fifth, a class\'s attendance not submitted for want of requirements names the registrations given in a fifth, a person checked in already carries the check-in in a fifth, a cancel that later registrations rest on names them in a fifth, a class with a request waiting carries the request in a fifth, a person scanned who is not registered says whether a seat is free in a fifth, a scanned code not taken says why in a fifth, a price not the one shown carries the total in a fifth, a person blocked from registering carries when the block ends in a fifth, and a check-in or Start session asked too early carries when it is taken in a fifth.');
        if ($code === RefusalCode::PermissionMissing) {
            $this->assertNotNull(Permission::tryFrom((string) $error->permission), 'The missing permission is a key of the catalogue.');
        }
        if ($code === RefusalCode::AudienceExcludes) {
            $this->assertInstanceOf(\stdClass::class, $error->audience, 'The set is an object.');
            $this->assertSame(['set', 'recordId'], array_keys((array) $error->audience), 'The set names its key and the record it names, or null.');
            $this->assertNotNull(PeopleSetKey::tryFrom((string) $error->audience->set), 'The set is a key of the catalogue.');
        }
        $this->assertIsString($error->message);
        $this->assertIsString($error->devMessage);
        $this->assertInstanceOf(\stdClass::class, $error->fields, 'fields is an object.');
        $this->assertNotNull($code, "The code {$error->code} is in the catalogue.");
        $this->assertSame(RefusalResponse::statusOf($code->type()), $status, 'A refusal has the status of its type.');
        if ($declaration !== null) {
            $this->assertContains($code, $declaration->answerableRefusals(), "The operation {$declaration->operationId} can answer {$code->value}.");
        }
    }

    /**
     * Laravel's test response of a call, whose assertions of an answer compare it without its tags where
     * the test expects none ({@see ApiTestResponse}).
     *
     * @param  Response  $response  The response; its parent declares no type.
     * @param  ?Request  $request  The request it answered; its parent declares no type.
     * @return ApiTestResponse<Response>
     */
    #[\Override]
    protected function createTestResponse(mixed $response, mixed $request): ApiTestResponse
    {
        $made = ApiTestResponse::fromBaseResponse($response, $request);
        $made->withExceptions($this->app->bound(LoggedExceptionCollection::class) ? $this->app->make(LoggedExceptionCollection::class) : new LoggedExceptionCollection);

        return $made;
    }

    /**
     * An answer, or a part of one, without the version tag of any record in it and without the address of the
     * picture beside any person it mentions, at every depth: what a test compares whole, since the tag is made
     * from the whole record (API-26) and the address is worked out at each read from the
     * person's picture, which its own tests hold ({@see ResponseWriter::PHOTO_URL}).
     *
     * @param  array<mixed>|\stdClass|scalar|null  $answer  The answer as `json()` or `json_decode()` gives it, or a value in it.
     * @param  list<string>  $fields  The fields left out; both unless a test names one it expects.
     * @return mixed The same, without any `etag` or `photoUrl`.
     */
    public static function withoutTags(mixed $answer, array $fields = [RecordTag::FIELD, ResponseWriter::PHOTO_URL]): mixed
    {
        if ($answer instanceof \stdClass) {
            $without = new \stdClass;
            foreach (get_object_vars($answer) as $name => $value) {
                if (! in_array($name, $fields, true)) {
                    $without->{$name} = self::withoutTags($value, $fields);
                }
            }

            return $without;
        }
        if (! is_array($answer)) {
            return $answer;
        }
        $without = [];
        foreach ($answer as $name => $value) {
            if (! in_array($name, $fields, true)) {
                $without[$name] = self::withoutTags($value, $fields);
            }
        }

        return $without;
    }
}
