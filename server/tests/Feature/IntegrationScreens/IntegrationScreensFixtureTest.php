<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationScreens;

use App\Contracts\ActorContext;
use App\Enums\Catalogue\HookName;
use App\Models\Hooks\WebhookSubscription;
use App\Services\Hooks\WebhookSubscriptions;
use App\Services\Permissions\RoleHoldings;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SignInPages\Passwords;
use Database\Fixtures\IntegrationScreensFixture;
use Tests\Support\FakeActorContext;
use Tests\TestCase;

/**
 * The fixture the browser specs of the providers, hooks, notifications and imports screens build with
 * (docs/codingStandards.md, Tests): its admin signs in with the password given and an authenticator app, holds the global admin
 * permission with no end, and its subscription is stored at an address of its own, sent one hook and no
 * personal data.
 */
final class IntegrationScreensFixtureTest extends TestCase
{
    private const string PASSWORD = 'a sample password long enough';

    public function test_its_admin_signs_in_with_the_password_and_is_a_lasting_system_admin(): void
    {
        $made = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): array => $this->app->make(IntegrationScreensFixture::class)->admin(self::PASSWORD));

        $this->assertTrue($this->app->make(Passwords::class)->matches($made['person'], self::PASSWORD));
        $this->assertStringContainsString('@', $made['address']);
        $this->assertContains($made['person']->id, $this->app->make(RoleHoldings::class)->lastingSystemAdmins());
        $this->assertTrue($this->app->make(SecondFactorService::class)->isSetUp($made['person']));
        $this->assertNotSame('', $made['authenticatorSecret']);
        $this->assertCount(10, $made['recoveryCodes']);
    }

    public function test_its_subscriptions_are_stored_each_at_an_address_of_its_own(): void
    {
        $fixture = $this->app->make(IntegrationScreensFixture::class);
        $first = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): array => $fixture->subscription());
        $second = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): array => $fixture->subscription());

        $stored = $this->app->make(WebhookSubscriptions::class)->find($first['subscription']->publicId()->value);
        $this->assertNotNull($stored);
        $this->assertSame($first['address'], $stored->address);
        $this->assertFalse($stored->carries_personal_data);
        $this->assertSame(['person.created'], $stored->hooks);
        $listening = array_map(static fn (WebhookSubscription $subscription): int => $subscription->id, $this->app->make(WebhookSubscriptions::class)->listeningTo(HookName::PersonCreated));
        $this->assertContains($stored->id, $listening);
        $this->assertNotSame($first['address'], $second['address']);
        $this->assertMatchesRegularExpression('#^https://hooks-[a-z0-9]{12}\.example\.org/in$#', $second['address']);
    }
}
