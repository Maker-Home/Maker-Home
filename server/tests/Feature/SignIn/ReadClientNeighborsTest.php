<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\SignIn\ClientService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Roles\GrantsPermissions;

/**
 * readClientNeighbors (docs/design.md ADM-1, API-14): a registered client's place in the list of clients, the
 * newest first, as listing the clients gives it. The clients on either side are those beside it on the list's
 * own pages, with its place and the list's total, each named by its name; every caller the list answers steps
 * through it, a personal token and an integration key as a person holding the permission does; every caller
 * the list refuses is refused here in the same words and counted the same; and the call is refused for a
 * removed client, the client personal tokens are issued through, an id that names no client, and a field,
 * since the list takes no filter.
 */
final class ReadClientNeighborsTest extends SignInTestCase
{
    use GrantsPermissions;

    public function test_the_clients_on_either_side_are_those_beside_it_on_the_lists_own_pages(): void
    {
        $this->afterEveryClientOnRecord();
        [, $viewer] = $this->holding([Permission::SystemClientView]);
        $made = [$this->newestClient(), $this->newestClient(), $this->newestClient()];

        $walked = $this->assertStepsAsListed($viewer, $this->idsOf($made), 'a viewer');

        $this->assertSame(array_reverse($this->idsOf($made)), array_values(array_intersect($walked, $this->idsOf($made))), 'The newest first, among the clients this test made.');
        $middle = $this->neighborsOf($made[1]->public_id, $viewer)->assertStatus(200);
        $this->assertSame([$made[2]->name, $made[0]->name], [$middle->json('previous.name'), $middle->json('next.name')], 'A neighbor is named by its name, as the list gives it.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $middle->json()));
        $this->assertSame(['id', 'etag', 'name'], array_keys((array) $middle->json('previous')), 'A neighbor carries its id, its tag and its name, and nothing else.');
    }

    public function test_every_type_of_caller_the_list_answers_steps_through_it_and_every_caller_it_refuses_is_refused_in_the_same_words_and_counted_the_same(): void
    {
        $this->afterEveryClientOnRecord();
        $through = $this->callers->client();
        [$person, $asViewer] = $this->holding([Permission::SystemClientView], $through);
        $answered = [
            'a role that gives the permission' => $asViewer,
            'a personal token of that person' => $this->callers->withPersonalToken($person)['headers'],
            'an integration key given the permission' => $this->keyOf($person, [Permission::SystemClientView]),
        ];
        $narrowed = $this->callers->withPersonalToken($person, [TokenScope::MembersRead, TokenScope::RolePowers])['headers'];
        $refused = [
            'no credential' => [[], 401],
            'a person without the permission' => [$this->holding([Permission::SystemRoleView], $through)[1], 403],
            'a person who may only register clients' => [$this->holding([Permission::SystemClientCreate], $through)[1], 403],
            'a personal token whose person lacks it' => [$this->callers->withPersonalToken()['headers'], 403],
            'an integration key without it' => [$this->keyOf($person, [Permission::SystemRoleView]), 403],
            'a personal token narrowed to reading members, of a person who holds the permission' => [$narrowed, 403],
        ];
        // The clients stepped through are made last, so they are the newest.
        $made = [$this->newestClient(), $this->newestClient()];
        foreach ($answered as $who => $headers) {
            $walked = $this->assertStepsAsListed($headers, $this->idsOf($made), $who);
            $this->assertSame(array_reverse($this->idsOf($made)), array_values(array_intersect($walked, $this->idsOf($made))), "{$who} steps through the clients the list gives them.");
        }

        foreach ($refused as $who => [$headers, $status]) {
            $before = $this->refusalsCounted();
            $listed = $this->callOperation('GET', '/api/v1/clients', headers: $headers)->assertStatus($status);
            $countedByList = $this->refusalsCounted() - $before;
            $placed = $this->neighborsOf($made[0]->public_id, $headers)->assertStatus($status);

            $this->assertSame($listed->json('error'), $placed->json('error'), "{$who}: refused as the list refuses them.");
            $this->assertSame(['error'], array_keys((array) $placed->json()), "{$who}: nothing of the list is answered.");
            $this->assertSame($countedByList, $this->refusalsCounted() - $before - $countedByList, "{$who}: counted as the list counts it.");
        }
        $this->neighborsOf($made[0]->public_id, [])->assertJsonPath('error.code', 'noCredential');
        $this->neighborsOf($made[0]->public_id, $refused['a person without the permission'][0])->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'system.client.view');
    }

    public function test_a_client_in_no_list_is_not_found_and_the_read_takes_no_field(): void
    {
        [, $viewer] = $this->holding([Permission::SystemClientView]);
        $client = $this->callers->client()['client'];
        $removed = $this->callers->client()['client'];
        $clients = $this->app->make(ClientService::class);
        $clients->remove($removed);
        $path = '/api/v1/clients/'.$client->public_id.'/neighbors';

        $this->neighborsOf($removed->public_id, $viewer)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->neighborsOf($clients->personalAccessClient()->public_id, $viewer)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->neighborsOf('Unknown'.bin2hex(random_bytes(12)), $viewer)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        foreach (['cursor' => 'abc', 'limit' => '2', 'returnTotalSize' => 'true'] as $field => $value) {
            $this->callOperation('GET', "{$path}?{$field}={$value}", headers: $viewer)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
    }

    /**
     * Move the test's time past the newest client on record, so the clients the test makes are the newest and
     * the list starts with them: other tests leave clients of theirs, some made at a time they moved ahead of
     * the machine's clock, and a walk past all of those would meet the rate limit.
     */
    private function afterEveryClientOnRecord(): void
    {
        $newest = DB::table('oauth_clients')->max('created_at');
        if (is_string($newest) && CarbonImmutable::parse($newest)->greaterThanOrEqualTo(CarbonImmutable::now())) {
            $this->travelTo(CarbonImmutable::parse($newest)->addSecond());
        }
    }

    /**
     * A client made a second after the last, so the list, the newest first, places it before every other.
     */
    private function newestClient(): Client
    {
        $this->travel(1)->seconds();

        return $this->callers->client()['client'];
    }

    /**
     * Walk the list from its start, two to a page, until the page that passes the clients given, and hold each
     * of them to its place: the rows on either side, its place, the list's total, and an answer that is not
     * stored. The clients are the newest, so the list starts with them.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  list<string>  $clients  The clients' ids, the oldest first.
     * @param  string  $case  The case, for a failure.
     * @return list<string> The ids the walk passed, in order.
     */
    private function assertStepsAsListed(array $headers, array $clients, string $case): array
    {
        $walked = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/clients?limit=2'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                $walked[] = (string) ((array) $item)['id'];
            }
            // The list holds the clients other tests made too: the walk goes on until it has passed every client
            // of this test and one more, which is the last one's neighbor, and no further, for the rate limit.
            $places = array_keys(array_intersect($walked, $clients));
            $passed = $places !== [] && count($places) === count($clients) && max($places) < count($walked) - 1;
            $next = $page->json('nextCursor');
            $cursor = is_string($next) && ! $passed ? $next : null;
        } while ($cursor !== null);
        $total = (int) $this->callOperation('GET', '/api/v1/clients?limit=1&returnTotalSize=true', headers: $headers)->assertStatus(200)->json('totalSize');
        foreach ($clients as $client) {
            $place = array_search($client, $walked, true);
            $this->assertIsInt($place, "{$case}: {$client} is listed.");
            $placed = $this->neighborsOf($client, $headers)->assertStatus(200);
            $this->assertSame($walked[$place - 1] ?? null, $placed->json('previous.id'), "{$case}: before {$client}.");
            $this->assertSame($walked[$place + 1] ?? null, $placed->json('next.id'), "{$case}: after {$client}.");
            $this->assertSame([$place + 1, $total, true, false], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList'), $placed->json('totalSizeIsMore')], "{$case}: the place of {$client}.");
            $this->assertStringContainsString('no-store', (string) $placed->headers->get('Cache-Control'));
        }

        return $walked;
    }

    /**
     * A person holding a role of exactly these permissions, signed in through a client.
     *
     * @param  list<Permission>  $permissions  What the role gives.
     * @param  ?array{client: Client, secret: string, redirectUri: string}  $through  The client they sign in through; a new one when null.
     * @return array{0: Person, 1: array<string, string>} The person, and the headers of their token.
     */
    private function holding(array $permissions, ?array $through = null): array
    {
        $person = $this->people->withSignIn();
        $this->grantPermissions($person, $permissions);

        return [$person, $this->callers->signedIn($person, $through)['headers']];
    }

    /**
     * A key a person made, given some of their permissions.
     *
     * @param  Person  $maker  Who made it.
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function keyOf(Person $maker, array $permissions): array
    {
        $made = $this->app->make(IntegrationKeyService::class)->make('Key '.bin2hex(random_bytes(6)), $permissions, CarbonImmutable::now()->addDays(30), null, $maker->publicId());

        return ['MH-Integration-Key' => $made->text->text()];
    }

    /**
     * The public ids of clients.
     *
     * @param  list<Client>  $clients  The clients.
     * @return list<string>
     */
    private function idsOf(array $clients): array
    {
        return array_map(static fn (Client $client): string => $client->public_id, $clients);
    }

    /**
     * A client's place.
     *
     * @param  string  $clientId  The client's id.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    private function neighborsOf(string $clientId, array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/clients/'.$clientId.'/neighbors', headers: $headers);
    }

    /**
     * Every refusal for a missing permission counted so far (SEC-28).
     */
    private function refusalsCounted(): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->sum('count');
    }
}
