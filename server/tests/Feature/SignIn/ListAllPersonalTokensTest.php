<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Services\SignIn\PersonalTokenService;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\IntegrationKeys\IntegrationKeysTestCase;

/**
 * The list of every personal token (docs/design.md API-18, SEC-10, SEC-21, PRM-12, PRM-15): a caller who
 * holds `members.personalToken.delete` apart from any one person is given every live token of the people whose
 * sign-in they are shown, the newest first, each with its person, and never a token's secret. A token
 * ended or revoked is left out; `personId` keeps to one person. A role that carries the permission and not
 * the sight of other people's sign-ins gives its holder only their own tokens, left out before the list is
 * paged, and a payer, a guardian or another adult of the household with that role is given none of the
 * person's. A caller without the permission is refused, a personal token is given what its person is, a
 * key what its permissions give, and a page costs the same statements however many rows it holds.
 */
final class ListAllPersonalTokensTest extends IntegrationKeysTestCase
{
    /** The list's path. */
    private const string PATH = '/api/v1/personalTokens';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->forgetInstance(PersonalTokenService::class);
        $this->freezeTime();
    }

    public function test_an_admin_is_given_every_live_token_of_every_person_newest_first_with_its_person_and_no_secret(): void
    {
        $one = $this->callers->withPersonalToken();
        $this->travel(1)->seconds();
        $other = $this->callers->withPersonalToken();
        $this->travel(1)->seconds();
        $again = $this->callers->withPersonalToken($one['person']);
        $this->callers->signedIn($one['person']);
        $admin = $this->revoker();

        $response = $this->callOperation('GET', self::PATH.'?limit=3', headers: $admin['headers'])->assertStatus(200);

        $this->assertSame([$again['session']->public_id, $other['session']->public_id, $one['session']->public_id], array_column((array) $response->json('items'), 'id'));
        $response->assertJsonPath('items.0.person', ['id' => $one['person']->public_id, 'name' => $one['person']->display_name])
            ->assertJsonPath('items.1.person.id', $other['person']->public_id)
            ->assertJsonPath('items.0.name', (string) $again['session']->name)
            ->assertJsonPath('items.0.lastUsedAt', null)
            ->assertJsonPath('items.0.scopes', ['everything']);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertNoSecretIn($response, [$one['token'], $other['token'], $again['token'], ...$this->oauthIdsOf($one['session'], $other['session'], $again['session'])]);
    }

    public function test_a_token_ended_or_revoked_is_left_out_and_one_used_says_when(): void
    {
        $ended = $this->callers->withPersonalToken();
        $this->travel(91)->days();
        $revoked = $this->callers->withPersonalToken($ended['person']);
        $live = $this->callers->withPersonalToken($ended['person']);
        $admin = $this->revoker();
        $this->callOperation('DELETE', '/api/v1/people/'.$ended['person']->public_id.'/personalTokens/'.$revoked['session']->public_id, headers: $admin['headers'])->assertStatus(204);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $live['headers'])->assertStatus(200);

        $items = (array) $this->callOperation('GET', self::PATH.'?personId='.$ended['person']->public_id, headers: $admin['headers'])->assertStatus(200)->json('items');

        $this->assertSame([$live['session']->public_id], array_column($items, 'id'));
        $this->assertSame(now()->utc()->format('Y-m-d\TH:i:s\Z'), $items[0]['lastUsedAt'] ?? null);
    }

    public function test_person_id_keeps_to_that_person_and_one_that_names_nobody_gives_an_empty_page(): void
    {
        $one = $this->callers->withPersonalToken();
        $this->callers->withPersonalToken();
        $admin = $this->revoker();

        $this->assertSame([$one['session']->public_id], $this->idsOf($this->callOperation('GET', self::PATH.'?personId='.$one['person']->public_id, headers: $admin['headers'])));
        $this->callOperation('GET', self::PATH.'?personId='.$this->ids->next()->value, headers: $admin['headers'])->assertStatus(200)->assertJsonPath('items', [])->assertJsonPath('nextCursor', null);
    }

    public function test_the_list_of_one_person_answers_the_same_rows_with_their_person(): void
    {
        $one = $this->callers->withPersonalToken();
        $two = $this->callers->withPersonalToken($one['person']);
        $admin = $this->revoker();

        $theirs = $this->callOperation('GET', '/api/v1/people/'.$one['person']->public_id.'/personalTokens', headers: $admin['headers'])->assertStatus(200);
        $all = $this->callOperation('GET', self::PATH.'?personId='.$one['person']->public_id, headers: $admin['headers'])->assertStatus(200);

        $this->assertSame([$two['session']->public_id, $one['session']->public_id], $this->idsOf($theirs));
        $this->assertSame($theirs->json('items'), $all->json('items'));
        $theirs->assertJsonPath('items.1.person', ['id' => $one['person']->public_id, 'name' => $one['person']->display_name]);
    }

    public function test_a_role_that_does_not_show_other_peoples_sign_in_gives_only_its_holders_own_and_the_pages_count_nobody_else(): void
    {
        $limited = $this->signedInWithRole([Permission::MembersPersonalTokenDelete, Permission::MembersPersonalTokenView, Permission::MembersSignInSessionDelete, Permission::MembersSignInSessionView]);
        $first = $this->callers->withPersonalToken($limited['person']);
        $others = [];
        foreach (range(1, 3) as $each) {
            $others[] = $this->callers->withPersonalToken();
        }
        $second = $this->callers->withPersonalToken($limited['person']);

        $page = $this->callOperation('GET', self::PATH.'?limit=2', headers: $limited['headers'])->assertStatus(200);

        $this->assertSame([$second['session']->public_id, $first['session']->public_id], $this->idsOf($page));
        $page->assertJsonPath('nextCursor', null);
        $this->callOperation('GET', self::PATH.'?personId='.$others[0]['person']->public_id, headers: $limited['headers'])->assertStatus(200)->assertJsonPath('items', []);
    }

    public function test_a_payer_a_guardian_and_another_adult_of_the_household_with_the_permission_are_given_none_of_the_persons_tokens(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->app->make(PersonFixture::class)->household();
        foreach ([$payer, $adult] as $holder) {
            $this->grantPermissions($holder, [Permission::MembersPersonalTokenDelete, Permission::MembersPersonalTokenView, Permission::MembersSignInSessionDelete, Permission::MembersSignInSessionView]);
        }
        $callers = [
            'a guardian' => [$payer, $minor],
            'a payer' => [$payer, $adult],
            'another adult of the household' => [$adult, $payer],
        ];

        foreach ($callers as $relationship => [$caller, $subject]) {
            $headers = $this->callers->admin($caller)['headers'];
            $token = $this->callers->withPersonalToken($subject);
            $this->callOperation('GET', self::PATH.'?personId='.$subject->public_id, headers: $headers)->assertStatus(200)->assertJsonPath('items', []);
            $this->assertNotContains($token['session']->public_id, $this->idsOf($this->callOperation('GET', self::PATH.'?limit=200', headers: $headers)), $relationship);
        }
    }

    public function test_a_caller_without_the_permission_apart_from_any_person_is_refused(): void
    {
        $this->callers->withPersonalToken();
        $manager = $this->admin(self::everyPermissionOf([Area::Members, Area::System], except: [Permission::MembersPersonalTokenDelete, Permission::MembersPersonalTokenView, Permission::MembersSignInSessionDelete, Permission::MembersSignInSessionView]));
        $member = $this->callers->signedIn();
        $this->callers->withPersonalToken($member['person']);

        foreach ([$manager['headers'], $member['headers']] as $headers) {
            $this->callOperation('GET', self::PATH, headers: $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
    }

    public function test_an_admin_whose_powers_are_not_live_is_asked_for_the_second_factor(): void
    {
        $admin = $this->revoker();
        $notLive = $this->callers->signedIn($admin['person'], secondFactor: false);

        $this->callOperation('GET', self::PATH, headers: $notLive['headers'])->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
    }

    public function test_a_personal_token_is_given_what_its_person_is_and_a_key_what_its_permissions_give(): void
    {
        $global = $this->admin([Permission::SystemGlobalAdmin]);
        $seeing = $this->makeKey($global['headers'], [Permission::MembersPersonView->value, Permission::MembersPersonPhotoView->value, Permission::MembersPrivatePhotoView->value, Permission::MembersPersonalTokenDelete->value, Permission::MembersPersonalTokenView->value, Permission::MembersSignInSessionDelete->value, Permission::MembersSignInSessionView->value], ['expiresAt' => now()->addDay()->utc()->format('Y-m-d\TH:i:s\Z')]);
        $blind = $this->makeKey($global['headers'], [Permission::MembersPersonalTokenDelete->value, Permission::MembersPersonalTokenView->value, Permission::MembersSignInSessionDelete->value, Permission::MembersSignInSessionView->value], ['expiresAt' => now()->addDay()->utc()->format('Y-m-d\TH:i:s\Z')]);
        $revoker = $this->revoker();
        $adminsToken = $this->callers->withPersonalToken($revoker['person']);
        $target = $this->callers->withPersonalToken();
        $path = self::PATH.'?personId='.$target['person']->public_id;

        $this->assertSame([$target['session']->public_id], $this->idsOf($this->callOperation('GET', $path, headers: $adminsToken['headers'])->assertStatus(200)));
        $this->assertSame([$target['session']->public_id], $this->idsOf($this->callOperation('GET', $path, headers: $this->withKey($seeing['key']))->assertStatus(200)));
        $this->callOperation('GET', $path, headers: $this->withKey($blind['key']))->assertStatus(200)->assertJsonPath('items', []);
        $this->callOperation('GET', self::PATH, headers: $this->withKey($blind['key']))->assertStatus(200)->assertJsonPath('items', []);
    }

    public function test_a_page_costs_the_same_statements_for_one_row_as_for_twenty(): void
    {
        foreach (range(1, 20) as $each) {
            $made = $this->callers->withPersonalToken();
            $this->callOperation('GET', '/api/v1/tokens/current', headers: $made['headers'])->assertStatus(200);
        }
        $global = $this->admin([Permission::SystemGlobalAdmin]);

        $statements = [];
        foreach ([1, 20] as $limit) {
            $path = self::PATH.'?limit='.$limit;
            $this->callOperation('GET', $path, headers: $global['headers'])->assertStatus(200);
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $this->callOperation('GET', $path, headers: $global['headers'])->assertStatus(200)->assertJsonCount($limit, 'items');
                $statements[] = count(DB::getQueryLog());
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
        }

        $this->assertSame($statements[0], $statements[1], 'Twenty rows cost what one does.');
    }

    public function test_a_caller_shown_everyones_sign_in_pays_the_same_for_three_holders_as_for_twenty(): void
    {
        $global = $this->admin([Permission::SystemGlobalAdmin]);
        $cost = [];
        foreach ([3, 17] as $more) {
            foreach (range(1, $more) as $each) {
                $this->callers->withPersonalToken();
            }
            $this->callOperation('GET', self::PATH.'?limit=2', headers: $global['headers'])->assertStatus(200);
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $this->callOperation('GET', self::PATH.'?limit=2', headers: $global['headers'])->assertStatus(200)->assertJsonCount(2, 'items');
                $log = DB::getQueryLog();
                $cost[] = ['statements' => count($log), 'values sent' => array_sum(array_map(static fn (array $entry): int => count((array) $entry['bindings']), $log))];
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
        }

        $this->assertSame($cost[0], $cost[1], 'Twenty holders cost what three do: no holder is read or sent back.');
    }

    /**
     * An admin signed in with their second factor live, whose role sees people and carries the permission.
     *
     * @return array{personId: string, headers: array<string, string>, session: SignInSession, person: Person}
     */
    private function revoker(): array
    {
        return $this->admin([Permission::MembersPersonView, Permission::MembersPersonalTokenDelete, Permission::MembersPersonalTokenView, Permission::MembersSignInSessionDelete, Permission::MembersSignInSessionView]);
    }

    /**
     * A person signed in with their second factor live, holding a role of this test's own that carries the
     * permissions given.
     *
     * @param  list<Permission>  $apart  The role's permissions.
     * @return array{person: Person, headers: array<string, string>}
     */
    private function signedInWithRole(array $apart): array
    {
        $signedIn = $this->callers->signedIn();
        $this->grantPermissions($signedIn['person'], $apart);

        return ['person' => $signedIn['person'], 'headers' => $signedIn['headers']];
    }

    /**
     * The ids of the tokens a page lists, in its order.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @return list<string>
     */
    private function idsOf(TestResponse $response): array
    {
        /** @var list<string> */
        return array_column((array) $response->assertStatus(200)->json('items'), 'id');
    }

    /**
     * The ids of the OAuth rows issued under sessions.
     *
     * @param  SignInSession  ...$sessions  The sessions.
     * @return list<string>
     */
    private function oauthIdsOf(SignInSession ...$sessions): array
    {
        $ids = array_map(static fn (SignInSession $session): string => $session->public_id, $sessions);

        /** @var list<string> */
        return array_values(DB::table('oauth_access_tokens')->whereIn('user_id', $ids)->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all());
    }

    /**
     * Assert that an answer holds none of the secrets given, anywhere in it, a person nested in a row
     * included, after showing it holds what was listed.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @param  list<string>  $secrets  The secrets.
     */
    private function assertNoSecretIn(TestResponse $response, array $secrets): void
    {
        $this->assertNotSame([], $secrets);
        $content = (string) $response->getContent();
        $this->assertStringContainsString('"person":{', $content);
        foreach ($secrets as $secret) {
            $this->assertNotSame('', $secret);
            $this->assertStringNotContainsString($secret, $content);
        }
    }
}
