<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Http\Requests\Charges\ListChargesRequest;
use App\Http\Requests\Charges\ReadChargeNeighborsRequest;
use App\Http\Requests\PaymentReports\ReadDisputeNeighborsRequest;
use App\Http\Requests\Payments\ReadPaymentNeighborsRequest;
use App\Http\Requests\Recovery\ListRecoveryCasesRequest;
use App\Http\Requests\Recovery\ReadRecoveryCaseNeighborsRequest;
use App\Http\Requests\Refunds\ListRefundOrdersRequest;
use App\Http\Requests\Refunds\ReadRefundOrderNeighborsRequest;
use App\Models\People\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the tests of a record's place in a list of every payer's records share (docs/design.md ADM-1, PAY-5,
 * PAY-11, PAY-16, PAY-35, R129, SEC-10, SEC-28): the payments, the charges, the orders to give money back,
 * the disputes and the cases of failed payments. Each list is
 * given only to a caller who sees the money and the name of every payer, and its neighbors read is held to
 * it: walked against the list's own pages for each type of caller the list answers, and refused, in the
 * list's words and counted as the list counts it, to each caller the list refuses.
 */
abstract class PayerListNeighborsTestCase extends PaymentReportsTestCase
{
    /** What a caller of every payer's records holds beside the list's own permission: every payer's money and name. */
    protected const array EVERY_PAYER = [Permission::MoneyAccountView, Permission::MembersPersonView];

    /** The callers of {@see callersTheListRefuses()} who hold the list's permission and are refused at the path's record. */
    private const array REFUSED_AT_THE_RECORD = ['an admin who holds the list and not every payer\'s money', 'an admin who sees every payer\'s money and not their names'];

    /**
     * Call an operation, forgetting the form requests of the lists and their reads after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach ([ReadPaymentNeighborsRequest::class, ListChargesRequest::class, ReadChargeNeighborsRequest::class, ListRefundOrdersRequest::class, ReadRefundOrderNeighborsRequest::class, ReadDisputeNeighborsRequest::class, ListRecoveryCasesRequest::class, ReadRecoveryCaseNeighborsRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * Each type of caller the list answers, by what the case calls it: a person whose role gives the list's
     * permission and every payer's money and name, that person's personal token, an integration key given
     * them, and a person who may also change the records.
     *
     * @param  Permission  $list  The list's own permission.
     * @param  Permission  $change  A permission to change the list's records.
     * @return array<string, array<string, string>> The headers of each.
     */
    protected function callersOfTheList(Permission $list, Permission $change): array
    {
        [$viewer, $asViewer] = $this->signedIn([$list, ...self::EVERY_PAYER]);

        return [
            'a role that gives the list' => $asViewer,
            'a personal token of that person' => $this->signedInWithPersonalToken(person: $viewer)[1],
            'an integration key given the list' => $this->keyWith([$list, ...self::EVERY_PAYER]),
            'a person who may change the records too' => $this->signedIn([$list, $change, ...self::EVERY_PAYER])[1],
        ];
    }

    /**
     * Each type of caller the list refuses, with the status it answers them: no credential, the payer
     * themselves, an adult of the payer's household, an admin who holds none of the money permissions, one
     * who holds the list's permission and not every payer's money, one who sees every payer's money and not
     * their names, a personal token whose person holds nothing, an integration key given another list, an
     * admin whose powers are not live, and personal tokens narrowed away from the list or to reading money.
     *
     * @param  Permission  $list  The list's own permission.
     * @param  Person  $payer  A payer of a record of the list.
     * @param  Person  $adult  An adult of that payer's household.
     * @return array<string, array<string, string>> The headers of each.
     */
    protected function callersTheListRefuses(Permission $list, Person $payer, Person $adult): array
    {
        [$viewer] = $this->signedIn([$list, ...self::EVERY_PAYER]);
        $lapsed = $this->callers->signedIn(null, null, false);
        $this->give($lapsed['person'], [$list, ...self::EVERY_PAYER]);

        return [
            'no credential' => [],
            'the payer themselves' => $this->signedIn(person: $payer)[1],
            'an adult of the payer\'s household' => $this->signedIn(person: $adult)[1],
            'an admin who holds no money permission' => $this->signedIn([Permission::MembersPersonView])[1],
            'an admin who holds the list and not every payer\'s money' => $this->signedIn([$list, Permission::MembersPersonView])[1],
            'an admin who sees every payer\'s money and not their names' => $this->signedIn([$list, Permission::MoneyAccountView])[1],
            'a personal token whose person holds nothing' => $this->signedInWithPersonalToken()[1],
            'an integration key given another list' => $this->keyWith([Permission::MoneyInvoiceView, ...self::EVERY_PAYER]),
            'an admin whose powers are not live' => $lapsed['headers'],
            'a personal token narrowed to reading members, of a person the list answers' => $this->callers->withPersonalToken($viewer, [TokenScope::MembersRead, TokenScope::RolePowers])['headers'],
            'a personal token narrowed to reading money, of a person the list answers' => $this->callers->withPersonalToken($viewer, [TokenScope::MoneyRead, TokenScope::RolePowers])['headers'],
        ];
    }

    /**
     * Hold a neighbors read to its list for each caller given: the read answers what the list answers, the
     * same status and the same error, nothing of the list beside a refusal, and counts a refusal exactly as
     * the list counts it. A caller who holds the list's permission and does not see every payer's money or
     * name is refused at the path's record, before anything of the list is read: the same status, code and
     * permission as the list, in the words of reading the record, which are those of an id that names nothing,
     * so the refusal tells nobody whether the record exists.
     *
     * @param  string  $list  The list's path, with its filters from `?` where any.
     * @param  string  $neighbors  The read's path for a record of the list, with the same filters.
     * @param  string  $record  The path of reading that record.
     * @param  array<string, array<string, string>>  $callers  The headers of each caller, by what the case calls it.
     */
    protected function assertAnsweredAsTheList(string $list, string $neighbors, string $record, array $callers): void
    {
        foreach ($callers as $who => $headers) {
            $before = $this->refusalsCounted();
            $listed = $this->callOperation('GET', $list, headers: $headers);
            $countedByList = $this->refusalsCounted() - $before;
            $placed = $this->callOperation('GET', $neighbors, headers: $headers);
            $countedByRead = $this->refusalsCounted() - $before - $countedByList;

            $this->assertSame($listed->getStatusCode(), $placed->getStatusCode(), "{$who}: answered as the list answers them.");
            $this->assertSame($countedByList, $countedByRead, "{$who}: counted as the list counts it.");
            if (in_array($who, self::REFUSED_AT_THE_RECORD, true)) {
                $this->assertSame([$listed->json('error.code'), $listed->json('error.permission')], [$placed->json('error.code'), $placed->json('error.permission')], "{$who}: refused as the list refuses them.");
                $this->assertSame($this->callOperation('GET', $record, headers: $headers)->json('error'), $placed->json('error'), "{$who}: in the words of reading the record.");
            } else {
                $this->assertSame($listed->json('error'), $placed->json('error'), "{$who}: refused in the list's words.");
            }
            if ($placed->getStatusCode() !== 200) {
                $this->assertSame(['error'], array_keys((array) $placed->json()), "{$who}: nothing of the list is answered.");
            }
        }
    }

    /**
     * Hold a neighbors read to refuse, as its list refuses them, a caller who sees one payer's money and not
     * every payer's: the record's own payer, given the list's permission and every payer's name, who may be
     * given their own record and passes the path's check, and is refused by the list's sight in the list's
     * words and counted as the list counts it, so the read gives them no neighbor of another payer's.
     *
     * @param  Permission  $list  The list's own permission.
     * @param  Person  $payer  The payer of the record.
     * @param  string  $listPath  The list's path.
     * @param  string  $neighbors  The read's path for the payer's record.
     */
    protected function assertOnePayersSightIsRefusedAsTheListRefusesIt(Permission $list, Person $payer, string $listPath, string $neighbors): void
    {
        [, $as] = $this->signedIn([$list, Permission::MembersPersonView], person: $payer);
        $before = $this->refusalsCounted();
        $listed = $this->callOperation('GET', $listPath, headers: $as)->assertStatus(403);
        $countedByList = $this->refusalsCounted() - $before;
        $placed = $this->callOperation('GET', $neighbors, headers: $as);

        $this->assertSame([403, $listed->json('error')], [$placed->getStatusCode(), $placed->json('error')], 'The payer who sees their own money alone is refused in the list\'s words.');
        $this->assertSame(['error'], array_keys((array) $placed->json()), 'Nothing of the list is answered.');
        $this->assertSame($countedByList, $this->refusalsCounted() - $before - $countedByList, 'Counted as the list counts it.');
    }

    /**
     * Walk the list from its start, two to a page, and hold each record given to its place: the rows on either
     * side, its place, the list's total, and an answer that is not stored. The walk stops at the page that
     * passes a record not given, so the records are the newest of the list, or it walks the whole list.
     *
     * @param  string  $list  The list's path, with its filters from `?` where any.
     * @param  \Closure(string): string  $neighbors  The read's path, with the same filters, for a record's id.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  list<string>  $ids  The records' ids, as the list orders them or not.
     * @param  string  $case  The case, for a failure.
     * @return list<string> The ids the walk passed, in order.
     */
    protected function assertStepsAsListed(string $list, \Closure $neighbors, array $headers, array $ids, string $case): array
    {
        $joiner = str_contains($list, '?') ? '&' : '?';
        $walked = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $list.$joiner.'limit=2'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            $passed = false;
            foreach ((array) $page->json('items') as $item) {
                $id = (string) ((array) $item)['id'];
                $walked[] = $id;
                $passed = $passed || ! in_array($id, $ids, true);
            }
            $next = $page->json('nextCursor');
            $cursor = is_string($next) && ! $passed ? $next : null;
        } while ($cursor !== null);
        $total = (int) $this->callOperation('GET', $list.$joiner.'limit=1&returnTotalSize=true', headers: $headers)->assertStatus(200)->json('totalSize');
        foreach ($ids as $id) {
            $place = array_search($id, $walked, true);
            $this->assertIsInt($place, "{$case}: {$id} is listed.");
            $placed = $this->callOperation('GET', $neighbors($id), headers: $headers)->assertStatus(200);
            $this->assertSame($walked[$place - 1] ?? null, $placed->json('previous.id'), "{$case}: before {$id}.");
            $this->assertSame($walked[$place + 1] ?? null, $placed->json('next.id'), "{$case}: after {$id}.");
            $this->assertSame([$place + 1, $total, true, false], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList'), $placed->json('totalSizeIsMore')], "{$case}: the place of {$id}.");
            $this->assertStringContainsString('no-store', (string) $placed->headers->get('Cache-Control'));
        }

        return $walked;
    }

    /**
     * Hold a neighbors read to refuse what its list does not take: the page's fields and a filter's value the
     * list refuses, and an id that names no record of the list as not found.
     *
     * @param  string  $neighbors  The read's path for a record of the list.
     * @param  string  $unknown  The read's path for an id that names nothing.
     * @param  array<string, string>  $badFilter  A filter's value the list refuses, by the filter's name.
     * @param  array<string, string>  $headers  The headers of a caller the list answers.
     */
    protected function assertTakesOnlyTheListsFilters(string $neighbors, string $unknown, array $badFilter, array $headers): void
    {
        $this->callOperation('GET', $unknown, headers: $headers)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        foreach (['cursor' => 'abc', 'limit' => '2', 'returnTotalSize' => 'true', 'sort' => 'id', 'undeclared' => '1', ...$badFilter] as $field => $value) {
            $this->callOperation('GET', "{$neighbors}?{$field}={$value}", headers: $headers)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
    }

    /**
     * An integration key given some permissions, made through the operation by an admin who holds them and
     * may give a key that reads personal data.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    protected function keyWith(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::ReportsReportRunExportPersonalData, ...$permissions]);
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
            'expiresAt' => $this->fixture->day(30).'T00:00:00Z',
        ], $admin);
        $this->assertSame(201, $made->getStatusCode(), (string) $made->getContent());

        return ['MH-Integration-Key' => (string) $made->json('key')];
    }

    /**
     * Every refusal for a missing permission counted so far (SEC-28).
     */
    protected function refusalsCounted(): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->sum('count');
    }
}
