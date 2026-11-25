<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Enums\Catalogue\Permission;
use App\Models\Memberships\Plan;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A plan that is not joined online at its public read and at joining it (docs/design.md SEC-10, MEM-3,
 * MEM-4, PAY-67): a caller without `members.plan.view` is refused naming it, by the read and by joining
 * alike, since joining asks the read's rule first. A caller who holds it reads the plan, and is answered
 * that it is not found where they join it, as before. An id that names no plan is not found to everyone.
 * Who may be given a plan is a permission, so this part has its full set.
 */
final class PlanNotJoinedOnlineRefusedTest extends MembershipsTestCase
{
    public function test_a_plan_not_joined_online_is_refused_at_its_read_and_at_joining_naming_the_permission(): void
    {
        $plan = $this->notOnline();
        [, $member] = $this->signedIn();

        foreach (['a visitor' => [], 'a person signed in' => $member] as $who => $headers) {
            $bodies = [];
            foreach (['the read' => $this->callOperation('GET', '/api/v1/plans/'.$plan->public_id, headers: $headers), 'joining' => $this->join($plan->public_id, $headers)] as $call => $response) {
                $this->assertSame(403, $response->getStatusCode(), "{$who}, {$call}: ".$response->getContent());
                $response->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::MembersPlanView->value);
                $bodies[] = json_encode($response->json('error'));
            }
            $this->assertCount(1, array_unique($bodies), "{$who}: the read and joining are refused in the same words.");
        }
    }

    public function test_a_caller_who_views_plans_reads_it_and_is_told_it_is_not_found_to_join_and_an_unknown_id_is_not_found_to_all(): void
    {
        $plan = $this->notOnline();
        [, $viewer] = $this->signedIn([Permission::MembersPlanView]);

        $this->callOperation('GET', '/api/v1/plans/'.$plan->public_id, headers: $viewer)->assertStatus(200)->assertJsonPath('publicCanBuy', false);
        $this->join($plan->public_id, $viewer)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        foreach ([[], $viewer] as $headers) {
            $this->callOperation('GET', '/api/v1/plans/'.$this->unknownId()->value, headers: $headers)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
            $this->join($this->unknownId()->value, $headers)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        }
    }

    /**
     * A plan the public cannot buy, as the treasurer sets it.
     */
    private function notOnline(): Plan
    {
        $plan = $this->fixture->plan();
        [, $treasurer] = $this->signedIn([Permission::MembersPlanCreate, Permission::MembersPlanEdit]);
        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->public_id, ['publicCanBuy' => false], $treasurer)->assertStatus(200);

        return $plan;
    }

    /**
     * Join a plan online, as a visitor with their details or as the person signed in.
     *
     * @param  string  $planId  The plan's id.
     * @param  array<string, string>  $headers  Who asks; none for a visitor.
     * @return TestResponse<Response>
     */
    private function join(string $planId, array $headers): TestResponse
    {
        $tail = bin2hex(random_bytes(4));
        $body = $headers === [] ? ['legalName' => "Sample Visitor {$tail}", 'email' => "visitor-{$tail}@example.org", 'dateOfBirth' => '1990-01-01'] : [];

        return $this->callOperation('POST', '/api/v1/plans/'.$planId.'/purchases', $body, [...$headers, 'Idempotency-Key' => 'join-'.$this->unknownId()->value]);
    }
}
