<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\RateLimits\SecurityEventType;
use App\Services\RateLimits\SecurityAlerts;
use App\Services\RateLimits\SecurityEvents;
use App\Support\PublicId;
use App\Support\RateLimits\RateLimitSettings;
use Tests\ApiTestCase;

/**
 * The operation readSecurityEvent (docs/design.md SEC-28, QUE-2, SEC-10): an item of the security events
 * queue says what was refused, against what, how often and from when to when, read from its fold, and
 * still says it once the source has paused and its limit's wait is over.
 */
final class ReadSecurityEventTest extends RateLimitsTestCase
{
    public function test_an_item_says_what_was_counted_against_what_how_often_and_when_and_is_not_stored(): void
    {
        $this->freezeSecond();
        $settings = $this->useStaticSettings();
        $settings->set(RateLimitSettings::alertAt(SecurityEventType::OverLimit), 2);
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemBlockedAddressView);
        $this->permissions->hold($adminId, Permission::SystemSecurityEventView);
        $subject = $this->ownAddress();
        $first = now()->utc()->format('Y-m-d\TH:i:s\Z');
        $events = $this->app->make(SecurityEvents::class);
        for ($window = 0; $window < 3; $window++) {
            $events->countOverLimit(RateLimitClass::SignIn, CountedBy::Address, $subject, now()->addSeconds(30));
            $events->countOverLimit(RateLimitClass::SignIn, CountedBy::Address, $subject, now()->addSeconds(30));
            $last = now()->utc()->format('Y-m-d\TH:i:s\Z');
            $this->travel(1)->minutes();
        }
        $this->travel(10)->minutes();
        $id = $this->itemOf($subject);
        $this->permissions->reach($adminId, $id);

        $response = $this->callOperation('GET', '/api/v1/securityEvents/'.$id->value, headers: $as);

        $response->assertStatus(200);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame([
            'id' => $id->value,
            'type' => 'overLimit',
            'rateLimitClass' => 'signIn',
            'countedBy' => 'address',
            'subject' => $subject,
            'count' => 6,
            'firstCountedAt' => $first,
            'lastCountedAt' => $last,
        ], ApiTestCase::withoutTags($response->json()), 'Its limit\'s wait is long over, and it still says which address to block.');
    }

    public function test_an_item_the_caller_cannot_reach_is_answered_as_one_that_does_not_exist(): void
    {
        $this->useStaticSettings()->set(RateLimitSettings::alertAt(SecurityEventType::BadCredential), 1);
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemBlockedAddressView);
        $this->permissions->hold($adminId, Permission::SystemSecurityEventView);
        $subject = $this->ownAddress();
        $this->app->make(SecurityEvents::class)->countRefusal(SecurityEventType::BadCredential, $subject);
        $id = $this->itemOf($subject);

        $notReached = $this->callOperation('GET', '/api/v1/securityEvents/'.$id->value, headers: $as);
        $missing = $this->callOperation('GET', '/api/v1/securityEvents/'.$this->ids->next()->value, headers: $as);
        $malformed = $this->callOperation('GET', '/api/v1/securityEvents/notAnId', headers: $as);

        $notReached->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'system.securityEvent.view');
        $missing->assertStatus(403);
        $malformed->assertStatus(403);
        $this->assertSame($missing->getContent(), $notReached->getContent());
    }

    public function test_an_undeclared_input_field_is_refused(): void
    {
        $this->useStaticSettings()->set(RateLimitSettings::alertAt(SecurityEventType::BadCredential), 1);
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemBlockedAddressView);
        $this->permissions->hold($adminId, Permission::SystemSecurityEventView);
        $subject = $this->ownAddress();
        $this->app->make(SecurityEvents::class)->countRefusal(SecurityEventType::BadCredential, $subject);
        $id = $this->itemOf($subject);
        $this->permissions->reach($adminId, $id);

        $this->callOperation('GET', '/api/v1/securityEvents/'.$id->value.'?subject=x', headers: $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['subject']]]);
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        $this->useStaticSettings()->set(RateLimitSettings::alertAt(SecurityEventType::BadCredential), 1);
        $subject = $this->ownAddress();
        $this->app->make(SecurityEvents::class)->countRefusal(SecurityEventType::BadCredential, $subject);
        $id = $this->itemOf($subject);
        [, $as] = $this->person();

        $this->callOperation('GET', '/api/v1/securityEvents/'.$id->value)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('GET', '/api/v1/securityEvents/'.$id->value, headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    /**
     * The id of the queue's item about a subject's counts.
     *
     * @param  string  $subject  The subject.
     */
    private function itemOf(string $subject): PublicId
    {
        foreach ([[SecurityEventType::OverLimit, RateLimitClass::SignIn->value, CountedBy::Address->value], [SecurityEventType::BadCredential, null, null]] as [$type, $class, $countedBy]) {
            $id = $this->app->make(SecurityAlerts::class)->itemId($type, $class, $countedBy, $subject);
            if ($id !== null) {
                return $id;
            }
        }
        $this->fail('The subject\'s counts are an item.');
    }
}
