<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Contracts\ActorContext;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\SettingGroup;
use App\Enums\SettingType;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Settings\SettingsStore;
use App\Support\SettingDeclaration;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingView;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\SignIn\SignInTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\Roles\GrantsPermissions;

/**
 * readSettingNeighbors (docs/design.md ADM-1, OPS-16): a setting's place in the list of settings, in name
 * order, as listing the settings gives it. The settings on either side are those beside it on the list's own
 * pages, with its place and the list's total, each named by its key and nothing of its value, a secret's least
 * of all; every caller the list answers steps through it, a personal token and an integration key as a person
 * holding the permission does; every caller the list refuses is refused here in the same words and counted the
 * same; and the call is refused for a key no part declares, as reading the setting is, and for a field, since
 * the list takes no filter.
 */
final class ReadSettingNeighborsTest extends SignInTestCase
{
    use GrantsPermissions;

    public function test_the_settings_on_either_side_are_those_beside_it_on_the_lists_own_pages_and_none_carries_a_value(): void
    {
        $viewer = $this->signedIn($this->holding([Permission::SystemSettingView]));
        $secret = $this->declare(SettingType::Text, true);
        $plain = $this->declare(SettingType::Integer, false);
        $value = 'Value'.bin2hex(random_bytes(12));
        $stored = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(SettingsStore::class)->set($secret, $value)));
        $this->assertInstanceOf(SettingView::class, $stored, 'The secret is stored.');

        $walked = $this->assertStepsAsListed($viewer, [$secret->name, $plain->name], 'a viewer');

        $this->assertSame($walked, array_values(array_unique($walked)), 'Each setting is listed once.');
        $first = $this->neighborsOf($walked[0], $viewer)->assertStatus(200);
        $last = $this->neighborsOf($walked[count($walked) - 1], $viewer)->assertStatus(200);
        $this->assertNull($first->json('previous'), 'The first setting has none before it.');
        $this->assertNull($last->json('next'), 'The last setting has none after it.');
        $placed = $this->neighborsOf($secret->name, $viewer)->assertStatus(200);
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $placed->json()));
        $this->assertSame(['id', 'etag', 'name'], array_keys((array) $placed->json('previous')), 'A neighbor carries its key, its tag and its name, and nothing else.');
        $this->assertSame($placed->json('previous.id'), $placed->json('previous.name'), 'A setting is named by its key, as the list names it.');
        foreach ([$secret->name, (string) $placed->json('previous.id'), (string) $placed->json('next.id')] as $key) {
            $this->assertFalse(str_contains((string) $this->neighborsOf($key, $viewer)->getContent(), $value), 'No answer carries the value of a secret.');
        }
    }

    public function test_every_type_of_caller_the_list_answers_steps_through_it_and_every_caller_it_refuses_is_refused_in_the_same_words_and_counted_the_same(): void
    {
        $person = $this->holding([Permission::SystemSettingView]);
        $answered = [
            'a role that gives the permission' => $this->signedIn($person),
            'a personal token of that person' => $this->callers->withPersonalToken($person)['headers'],
            'an integration key given the permission' => $this->keyOf($person, [Permission::SystemSettingView]),
        ];
        $refused = [
            'no credential' => [[], 401],
            'a person without the permission' => [$this->signedIn($this->holding([Permission::SystemRoleView])), 403],
            'a personal token whose person lacks it' => [$this->callers->withPersonalToken()['headers'], 403],
            'an integration key without it' => [$this->keyOf($person, []), 403],
            'a personal token narrowed to reading members, of a person who holds the permission' => [$this->callers->withPersonalToken($person, [TokenScope::MembersRead])['headers'], 403],
        ];
        $setting = $this->declare(SettingType::Boolean, false);
        foreach ($answered as $who => $headers) {
            $this->assertStepsAsListed($headers, [$setting->name], $who);
        }

        foreach ($refused as $who => [$headers, $status]) {
            $before = $this->refusalsCounted();
            $listed = $this->callOperation('GET', '/api/v1/settings', headers: $headers)->assertStatus($status);
            $countedByList = $this->refusalsCounted() - $before;
            $placed = $this->neighborsOf($setting->name, $headers)->assertStatus($status);

            $this->assertSame($listed->json('error'), $placed->json('error'), "{$who}: refused as the list refuses them.");
            $this->assertSame(['error'], array_keys((array) $placed->json()), "{$who}: nothing of the list is answered.");
            $this->assertSame($countedByList, $this->refusalsCounted() - $before - $countedByList, "{$who}: counted as the list counts it.");
        }
        $this->neighborsOf($setting->name, $refused['a person without the permission'][0])->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'system.setting.view');
    }

    public function test_a_key_no_part_declares_is_refused_as_reading_the_setting_is_and_the_read_takes_no_field(): void
    {
        $viewer = $this->signedIn($this->holding([Permission::SystemSettingView]));
        $setting = $this->declare(SettingType::Text, false);
        $path = '/api/v1/settings/'.$setting->name.'/neighbors';

        foreach (['undeclared'.bin2hex(random_bytes(6)), 'Not-a-key'] as $key) {
            $read = $this->callOperation('GET', '/api/v1/settings/'.$key, headers: $viewer);
            $placed = $this->neighborsOf($key, $viewer)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
            $this->assertSame([$read->status(), $read->json('error')], [$placed->status(), $placed->json('error')], 'Refused as reading the setting is.');
        }
        foreach (['cursor' => 'abc', 'limit' => '2', 'returnTotalSize' => 'true'] as $field => $value) {
            $this->callOperation('GET', "{$path}?{$field}={$value}", headers: $viewer)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
    }

    /**
     * Walk the whole list, a hundred to a page, and hold each of the settings given to its place: the settings
     * on either side, its place, the list's total, and an answer that is not stored.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  list<string>  $settings  The settings' keys.
     * @param  string  $case  The case, for a failure.
     * @return list<string> The keys the walk passed, in order.
     */
    private function assertStepsAsListed(array $headers, array $settings, string $case): array
    {
        $walked = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/settings?limit=100'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                $walked[] = (string) ((array) $item)['key'];
            }
            $next = $page->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);
        $total = (int) $this->callOperation('GET', '/api/v1/settings?limit=1&returnTotalSize=true', headers: $headers)->assertStatus(200)->json('totalSize');
        foreach ($settings as $setting) {
            $place = array_search($setting, $walked, true);
            $this->assertIsInt($place, "{$case}: {$setting} is listed.");
            $placed = $this->neighborsOf($setting, $headers)->assertStatus(200);
            $this->assertSame($walked[$place - 1] ?? null, $placed->json('previous.id'), "{$case}: before {$setting}.");
            $this->assertSame($walked[$place + 1] ?? null, $placed->json('next.id'), "{$case}: after {$setting}.");
            $this->assertSame([$place + 1, $total, true, false], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList'), $placed->json('totalSizeIsMore')], "{$case}: the place of {$setting}.");
            $this->assertStringContainsString('no-store', (string) $placed->headers->get('Cache-Control'));
        }

        return $walked;
    }

    /**
     * A setting of this test's own, declared as a part declares one.
     *
     * @param  SettingType  $type  Its type.
     * @param  bool  $secret  Whether it is a secret.
     */
    private function declare(SettingType $type, bool $secret): SettingDeclaration
    {
        $default = match ($type) {
            SettingType::Text => '',
            SettingType::Integer => 1,
            SettingType::Boolean => false,
            SettingType::Structured => [],
        };
        $declaration = new SettingDeclaration('sample'.bin2hex(random_bytes(6)), $type, $default, $secret);
        $this->app->make(SettingDeclarations::class)->declare($declaration, SettingGroup::SysSettings);

        return $declaration;
    }

    /**
     * The headers of a person signed in through a new client.
     *
     * @param  Person  $person  The person.
     * @return array<string, string>
     */
    private function signedIn(Person $person): array
    {
        return $this->callers->signedIn($person)['headers'];
    }

    /**
     * A person holding a role of exactly these permissions.
     *
     * @param  list<Permission>  $permissions  What the role gives.
     */
    private function holding(array $permissions): Person
    {
        $person = $this->people->withSignIn();
        $this->grantPermissions($person, $permissions);

        return $person;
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
     * A setting's place.
     *
     * @param  string  $settingKey  The setting's key.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    private function neighborsOf(string $settingKey, array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/settings/'.$settingKey.'/neighbors', headers: $headers);
    }

    /**
     * Every refusal for a missing permission counted so far (SEC-28).
     */
    private function refusalsCounted(): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->sum('count');
    }
}
