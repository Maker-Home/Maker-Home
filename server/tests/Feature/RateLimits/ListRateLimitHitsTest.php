<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TokenScope;
use App\Services\RateLimits\SecurityEvents;

/**
 * The operation listRateLimitHits (docs/design.md SEC-7, SEC-28): each source or target over a limit
 * now, one class's only when asked, a page at a time.
 */
final class ListRateLimitHitsTest extends RateLimitsTestCase
{
    public function test_the_hits_of_one_class_are_listed_with_their_wait_and_not_stored(): void
    {
        $this->freezeSecond();
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemRateLimitView);
        $events = $this->app->make(SecurityEvents::class);
        $subject = 'signInAddress:'.$this->ids->next()->value;
        $events->countOverLimit(RateLimitClass::SignIn, CountedBy::Target, $subject, now()->addSeconds(40));
        $events->countOverLimit(RateLimitClass::Checkout, CountedBy::Target, $subject, now()->addSeconds(40));

        $response = $this->callOperation('GET', '/api/v1/rateLimitHits?rateLimitClass=signIn&limit=200', headers: $as);

        $response->assertStatus(200);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['items', 'nextCursor'], array_keys((array) $response->json()));
        $mine = array_values(array_filter((array) $response->json('items'), static fn (mixed $hit): bool => is_array($hit) && $hit['subject'] === $subject));
        $this->assertCount(1, $mine);
        $this->assertSame('signIn', $mine[0]['rateLimitClass']);
        $this->assertSame('target', $mine[0]['countedBy']);
        $this->assertSame(now()->utc()->format('Y-m-d\TH:i:s\Z'), $mine[0]['limitedSince']);
        $this->assertSame(40, $mine[0]['waitSeconds']);
        $this->assertSame([], (array) $this->callOperation('GET', '/api/v1/rateLimitHits?rateLimitClass=noSuchClass', headers: $as)->json('items'));
    }

    public function test_an_undeclared_input_field_is_refused(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemRateLimitView);

        $this->callOperation('GET', '/api/v1/rateLimitHits?subject=x', headers: $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['subject']]]);
        $this->callOperation('GET', '/api/v1/rateLimitHits?rateLimitClass='.str_repeat('a', 41), headers: $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['rateLimitClass']]]);
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        [, $as] = $this->person();
        [$memberId, $personal] = $this->person(TokenScope::PersonalToken);
        $this->permissions->hold($memberId, Permission::SystemRateLimitView);

        $this->callOperation('GET', '/api/v1/rateLimitHits')->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('GET', '/api/v1/rateLimitHits', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/rateLimitHits', headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }
}
