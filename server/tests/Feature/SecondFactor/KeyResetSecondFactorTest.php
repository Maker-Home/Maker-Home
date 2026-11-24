<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactor;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\IntegrationKeys\MadeKey;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyActsTestCase;

/**
 * An integration key resets another person's lost second factor (docs/design.md SEC-61, API-22): a key
 * given the permission resets it as an admin does, with the key as the audit entries' actor, and nothing
 * the reset keeps names who did it. A key acts within its maker's authority, so it never resets its
 * maker's own. A key without the permission is refused and nothing is removed. A person's reset is
 * unchanged.
 */
final class KeyResetSecondFactorTest extends KeyActsTestCase
{
    public function test_a_key_resets_another_persons_second_factor(): void
    {
        $made = $this->key([Permission::MembersSecondFactorReset, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $person = $this->withFactor();

        $this->reset($person, $made)->assertStatus(204)->assertHeader('Cache-Control', 'no-store');

        $this->assertFalse($this->app->make(SecondFactorService::class)->isSetUp($person));
        $this->assertSame([$person->public_id], array_map(static fn (array $facts): mixed => $facts['personId'] ?? null, $this->announced(HookName::SecondFactorReset)));
    }

    public function test_a_key_never_resets_its_makers_own_second_factor(): void
    {
        $made = $this->key([Permission::MembersSecondFactorReset, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $maker = $this->makerOf($made);
        $this->callers->signedIn($maker);

        $this->reset($maker, $made)->assertStatus(422)->assertJsonPath('error.code', 'ownSecondFactor');

        $this->assertTrue($this->app->make(SecondFactorService::class)->isSetUp($maker));
        $this->assertSame([], $this->announced(HookName::SecondFactorReset));
    }

    public function test_a_key_without_the_permission_is_refused_and_a_persons_reset_is_taken(): void
    {
        $made = $this->key([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [, $as] = $this->signedIn([Permission::MembersSecondFactorReset, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $person = $this->withFactor();

        $this->reset($person, $made)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertTrue($this->app->make(SecondFactorService::class)->isSetUp($person));
        $this->callOperation('POST', $this->path($person), headers: $as)->assertStatus(204);

        $this->assertFalse($this->app->make(SecondFactorService::class)->isSetUp($person));
    }

    /**
     * A person with a second factor set up.
     */
    private function withFactor(): Person
    {
        $person = $this->people->withSignIn();
        $this->callers->signedIn($person);
        $this->assertTrue($this->app->make(SecondFactorService::class)->isSetUp($person));

        return $person;
    }

    /**
     * Reset a person's factor through the API, as a key.
     *
     * @param  Person  $person  The person.
     * @param  MadeKey  $made  The key.
     * @return TestResponse<Response>
     */
    private function reset(Person $person, MadeKey $made): TestResponse
    {
        return $this->callOperation('POST', $this->path($person), headers: ['MH-Integration-Key' => $made->text->text()]);
    }

    /**
     * The operation's path for a person.
     *
     * @param  Person  $person  The person whose factor is reset.
     */
    private function path(Person $person): string
    {
        return '/api/v1/people/'.$person->public_id.'/secondFactors/reset';
    }

    /**
     * The facts of each hook of one name announced so far.
     *
     * @param  HookName  $name  The hook.
     * @return list<array<string, mixed>>
     */
    private function announced(HookName $name): array
    {
        $facts = [];
        foreach ($this->hooks->announced as [$hook, $about]) {
            if ($hook === $name) {
                $facts[] = $about;
            }
        }

        return $facts;
    }
}
