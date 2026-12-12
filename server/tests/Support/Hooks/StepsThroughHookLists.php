<?php

declare(strict_types=1);

namespace Tests\Support\Hooks;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\RoleDefinition;
use Carbon\CarbonImmutable;
use Database\Fixtures\CallerFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the tests of the reads of a place in the hooks' three lists share (docs/design.md ADM-1): callers on the
 * real permission function, each given a role of exactly the permissions a test names, a personal token of
 * such a person and a key such a person made; a walk of a list held to the read of each record's place in it;
 * and the refusals for a missing permission counted so far. The test that uses it calls operations through
 * `callOperation()` and makes its own records, the newest of their list.
 */
trait StepsThroughHookLists
{
    /**
     * A person signed in through a new client with a second factor just given, holding a role of exactly
     * these permissions.
     *
     * @param  list<Permission>  $permissions  What the role gives.
     * @return array{person: Person, headers: array<string, string>}
     */
    protected function holding(array $permissions): array
    {
        $signedIn = $this->app->make(CallerFixture::class)->admin();
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.bin2hex(random_bytes(8)), $permissions));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($signedIn['person'], $role, null, ActedBy::system()));

        return ['person' => $signedIn['person'], 'headers' => $signedIn['headers']];
    }

    /**
     * A key a person made, given some permissions, with an end.
     *
     * @param  Person  $maker  Who made it.
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    protected function keyOf(Person $maker, array $permissions): array
    {
        $made = $this->app->make(IntegrationKeyService::class)->make('Key '.bin2hex(random_bytes(6)), $permissions, CarbonImmutable::now()->addDays(30)->toDateTimeImmutable(), null, $maker->publicId());

        return ['MH-Integration-Key' => $made->text->text()];
    }

    /**
     * Walk a list from its start, fifty to a page, under a filter, until the page that passes every record
     * given, and hold each of them to its place: the rows on either side, its place, the list's total, and an
     * answer that is not stored. The records given are the newest of the list, so the walk stops near its
     * start.
     *
     * @param  string  $list  The list's path, as `/api/v1/webhookDeliveries`.
     * @param  list<string>  $ids  The records' ids, each kept by the filter.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  string  $filter  The filter, as a query; empty for none.
     * @param  string  $case  The case, for a failure.
     * @return list<string> The ids the walk passed, in order.
     */
    protected function assertStepsAsListed(string $list, array $ids, array $headers, string $filter, string $case): array
    {
        $and = $filter === '' ? '' : '&'.$filter;
        $walked = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $list.'?limit=50'.$and.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                $walked[] = (string) ((array) $item)['id'];
            }
            $next = $page->json('nextCursor');
            $cursor = is_string($next) && array_diff($ids, $walked) !== [] ? $next : null;
        } while ($cursor !== null);
        $total = (int) $this->callOperation('GET', $list.'?limit=1&returnTotalSize=true'.$and, headers: $headers)->assertStatus(200)->json('totalSize');
        foreach ($ids as $id) {
            $place = array_search($id, $walked, true);
            $this->assertIsInt($place, "{$case}: {$id} is listed.");
            $placed = $this->placeIn($list, $id, $headers, $filter)->assertStatus(200);
            $this->assertSame($walked[$place - 1] ?? null, $placed->json('previous.id'), "{$case}: before {$id}.");
            $this->assertSame($walked[$place + 1] ?? null, $placed->json('next.id'), "{$case}: after {$id}.");
            $this->assertSame([$place + 1, $total, true, false], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList'), $placed->json('totalSizeIsMore')], "{$case}: the place of {$id}.");
            $this->assertStringContainsString('no-store', (string) $placed->headers->get('Cache-Control'));
        }

        return $walked;
    }

    /**
     * Hold each caller to the list's refusal: the same status and the same error, nothing of the list, and
     * counted as the list counts it.
     *
     * @param  string  $list  The list's path.
     * @param  string  $id  A record of the list.
     * @param  array<string, array{0: array<string, string>, 1: int}>  $refused  Each caller's headers and the status the list refuses them with, by case.
     */
    protected function assertRefusedAsListed(string $list, string $id, array $refused): void
    {
        foreach ($refused as $who => [$headers, $status]) {
            $before = $this->refusalsCounted();
            $listed = $this->callOperation('GET', $list, headers: $headers)->assertStatus($status);
            $countedByList = $this->refusalsCounted() - $before;
            $placed = $this->placeIn($list, $id, $headers)->assertStatus($status);

            $this->assertSame($listed->json('error'), $placed->json('error'), "{$who}: refused as the list refuses them.");
            $this->assertSame(['error'], array_keys((array) $placed->json()), "{$who}: nothing of the list is answered.");
            $this->assertSame($countedByList, $this->refusalsCounted() - $before - $countedByList, "{$who}: counted as the list counts it.");
        }
    }

    /**
     * A record's place in a list.
     *
     * @param  string  $list  The list's path.
     * @param  string  $id  The record's id.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  string  $filter  The list's filter, as a query; empty for none.
     * @return TestResponse<Response>
     */
    protected function placeIn(string $list, string $id, array $headers, string $filter = ''): TestResponse
    {
        return $this->callOperation('GET', $list.'/'.$id.'/neighbors'.($filter === '' ? '' : '?'.$filter), headers: $headers);
    }

    /**
     * Every refusal for a missing permission counted so far (SEC-28).
     */
    protected function refusalsCounted(): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->sum('count');
    }
}
