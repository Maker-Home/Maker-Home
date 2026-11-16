<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignInLinks;

use App\Enums\SignInPages\LinkType;
use App\Http\Middleware\TraceRequest;
use App\Services\SignInPages\SignInLinks;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who the audit trail says acted, for a link pressed and a password set through a frontend (docs/design.md
 * AUD-1, AUD-4, API-13): the system, with no credential of its own, for the cause of a sign-in a frontend
 * passed on, by the operation called, from the browser's address the frontend stated, vouched for by the
 * frontend's key.
 */
final class ActorsTest extends FrontendSignInLinksTestCase
{
    public function test_a_link_pressed_through_a_frontend_is_recorded_as_the_systems_doing_vouched_for_by_the_key(): void
    {
        $person = $this->people->withSignIn();
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkType::SignIn);

        $pressed = $this->press($this->opened(self::secretOf($issued->address)));

        $pressed->assertStatus(200);
        $this->assertActors($pressed, 'pressSignInLink', ['signInLink', 'signInSession']);
    }

    public function test_a_password_set_through_a_frontend_is_recorded_as_the_systems_doing_vouched_for_by_the_key(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkType::Reset);

        $set = $this->pass('newPasswords', ['password' => 'a long enough new password'], $this->opened(self::secretOf($issued->address)));

        $set->assertStatus(200);
        $this->assertActors($set, 'setPasswordFromLink', ['password', 'signInLink', 'signInSession']);
    }

    /**
     * That every audit entry a call wrote names the actor of a call a frontend passed on, and that the
     * entries include records of each type given.
     *
     * @param  TestResponse<Response>  $response  The call's answer.
     * @param  string  $operationId  The operation it called.
     * @param  list<string>  $types  Types of record it wrote.
     */
    private function assertActors(TestResponse $response, string $operationId, array $types): void
    {
        $entries = DB::table('audit_entries')->where('request_id', $response->headers->get(TraceRequest::HEADER))->get();
        $this->assertNotCount(0, $entries);
        foreach ($types as $type) {
            $this->assertContains($type, $entries->pluck('record_type')->all(), "The call wrote a {$type}.");
        }
        foreach ($entries as $entry) {
            $this->assertSame('system', $entry->actor_type);
            $this->assertNull($entry->actor_person_id);
            $this->assertNull($entry->actor_integration_key_id);
            $this->assertSame('frontendSignIn', $entry->cause);
            $this->assertSame($operationId, $entry->operation_id);
            $this->assertSame($this->statedAddress, $entry->stated_address);
            $this->assertSame('frontendKey', $entry->address_vouched_by);
            $this->assertSame($this->frontend->key->public_id, $entry->vouching_integration_key_id);
        }
    }
}
