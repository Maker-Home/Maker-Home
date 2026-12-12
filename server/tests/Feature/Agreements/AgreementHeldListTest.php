<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Contracts\Memberships\MembershipRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\MembershipWriter;
use App\Http\Requests\People\ListPeopleRequest;
use App\Models\Documents\Document;
use App\Models\Memberships\Membership;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The lists kept to one standing as an agreement holds it (docs/design.md MEM-6, API-5): a member whose
 * paid cover an agreement holds at pending is in the list of people pending and not in the list of those
 * in good standing, and their membership likewise, since both lists ask the one function that decides
 * standing before their pages.
 */
final class AgreementHeldListTest extends AgreementsTestCase
{
    public function test_a_member_held_at_pending_by_an_agreement_is_listed_pending_and_not_in_good_standing(): void
    {
        $this->holdFrom($this->fixture->day(0));
        $agreement = $this->agreement();
        foreach ($this->stored(Document::class)->whereNotNull('signing_holds_memberships_from')->whereNull('retired_at')->whereKeyNot($agreement->id)->get() as $other) {
            $this->repository->change($other, false, $other->signing_lifetime_days);
        }
        $this->travelTo(CarbonImmutable::now()->addDay());
        $word = 'Held'.bin2hex(random_bytes(4));
        $held = $this->people->person(name: "{$word} held");
        $signed = $this->people->person(name: "{$word} signed");
        $memberships = $this->app->make(MembershipRepository::class);
        $plan = $this->fixture->plan();
        $kept = [];
        foreach ([$held, $signed] as $person) {
            $membership = $memberships->create(new NewMembership($person, $plan));
            $this->assertInstanceOf(Membership::class, $membership);
            $this->assertNotInstanceOf(Refusal::class, $memberships->recordPeriod($membership, $this->fixture->day(0), $this->fixture->day(30), MembershipWriter::Payment));
            $kept[$person->id] = $membership;
        }
        $this->sign($agreement, $signed);
        [, $as] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersMembershipView]);

        $this->assertSame([$held->public_id], $this->ids('/api/v1/people?search='.$word.'&standing=pending', $as));
        $this->assertSame([$signed->public_id], $this->ids('/api/v1/people?search='.$word.'&standing=good', $as));
        $this->assertSame([$kept[$held->id]->public_id], $this->ids('/api/v1/memberships?planId='.$plan->public_id.'&standing=pending', $as));
        $this->assertSame([$kept[$signed->id]->public_id], $this->ids('/api/v1/memberships?planId='.$plan->public_id.'&standing=good', $as));
    }

    /**
     * Call an operation, as the base class does, forgetting the list of people's form request after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(ListPeopleRequest::class);

        return $response;
    }

    /**
     * The ids of a list's one page.
     *
     * @param  string  $path  The list's path and query.
     * @param  array<string, string>  $as  The caller's headers.
     * @return list<string>
     */
    private function ids(string $path, array $as): array
    {
        return array_values(array_map(static fn (mixed $item): string => is_array($item) ? (string) $item['id'] : '', (array) $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->json('items')));
    }
}
