<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\Authorizer;
use App\Contracts\IntegrationKeyVerifier;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\People\SuspensionRepository;
use App\Contracts\Permissions\KeyPermissions;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Services\People\PersonListing;
use App\Services\Permissions\PermissionFunction;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Memberships\NewMembership;
use App\Support\People\NewPerson;
use App\Support\People\PersonFilter;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\MembershipFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api\RecordingKeyVerifier;
use Tests\Support\Permissions\FixedKeyPermissions;

/**
 * listPeople (docs/design.md ADM-1, API-5, SEC-10): the roll, searched, filtered and sorted only on the
 * fields it declares and only on fields the caller may see for everyone, each person carrying the
 * fields the caller may see for them, paged by cursor.
 */
final class ListPeopleTest extends PeopleOperationsTestCase
{
    /** What an admin who looks people up holds: the roll and a person's record. */
    private const array LOOKS_UP = [Permission::MembersPersonListView, Permission::MembersPersonView];

    public function test_a_search_finds_people_by_words_of_their_name_or_their_email_address(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $word = 'Zq'.$this->unknownId();
        $named = $this->asSomeone(fn (): Person => $this->fixture->person(30, "Sample {$word} Reader"));
        $mailed = $this->person();
        $this->callOperation('PATCH', '/api/v1/people/'.$mailed->public_id, ['email' => strtolower($word).'@example.org'], $this->withTagOf('/api/v1/people/'.$mailed->public_id, $this->signedIn($mailed)))->assertStatus(200);

        $found = $this->callOperation('GET', '/api/v1/people?search='.urlencode("{$word} reader"), headers: $as)->assertStatus(200);
        $both = $this->callOperation('GET', '/api/v1/people?search='.urlencode($word), headers: $as)->assertStatus(200);

        $this->assertSame([$named->public_id], $found->json('items.*.id'));
        $this->assertEqualsCanonicalizing([$named->public_id, $mailed->public_id], $both->json('items.*.id'));
        $this->assertArrayHasKey('email', (array) $found->json('items.0'));
        $byView = $this->callOperation('GET', '/api/v1/people?search='.urlencode($word), headers: $this->signedIn($this->staff(self::LOOKS_UP)))->assertStatus(200);
        $this->assertEqualsCanonicalizing([$named->public_id, $mailed->public_id], $byView->json('items.*.id'), 'Every admin who can look a person up sees their email address, and so finds by it.');
        $this->assertArrayHasKey('email', (array) $byView->json('items.0'));
    }

    public function test_a_search_by_email_finds_a_person_by_the_address_they_sign_in_with_beside_a_separate_one(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $person = $this->asSomeone(fn (): Person => $this->fixture->withSignIn());
        $signIn = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($person)?->value;

        $found = $this->callOperation('GET', '/api/v1/people?search='.urlencode($signIn), headers: $as)->assertStatus(200);

        $this->assertSame([$person->public_id], $found->json('items.*.id'));
    }

    public function test_a_search_finds_a_legal_name_and_the_list_sorts_by_either_name_for_an_admin_who_sees_them(): void
    {
        $as = $this->signedIn($this->staff(self::LOOKS_UP));
        $word = 'Zq'.$this->unknownId();
        $legal = $word.'legal';
        $people = $this->app->make(PersonRepository::class);
        $first = $this->asSomeone(fn (): Person => $people->create(new NewPerson("Bo {$legal}", displayName: "Ann {$word}")));
        $second = $this->asSomeone(fn (): Person => $people->create(new NewPerson("Al {$word}", displayName: "Yan {$word}")));

        $found = $this->callOperation('GET', '/api/v1/people?search='.urlencode($legal), headers: $as)->assertStatus(200);
        $this->assertSame([$first->public_id], $found->json('items.*.id'), 'A word of the legal name alone finds the person.');
        $this->assertSame(["Ann {$word}", "Bo {$legal}"], [$found->json('items.0.displayName'), $found->json('items.0.legalName')]);
        $search = '/api/v1/people?search='.urlencode($word);
        $this->assertSame([$first->public_id, $second->public_id], $this->callOperation('GET', $search, headers: $as)->assertStatus(200)->json('items.*.id'), 'The stated order is by display name.');
        $this->assertSame([$second->public_id, $first->public_id], $this->callOperation('GET', $search.'&sort=legalName', headers: $as)->assertStatus(200)->json('items.*.id'));
        $this->assertSame([$first->public_id, $second->public_id], $this->callOperation('GET', $search.'&sort=-legalName', headers: $as)->assertStatus(200)->json('items.*.id'));
        $this->callOperation('GET', $search.'&sort=name', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }

    public function test_the_legal_name_is_searched_only_where_the_caller_may_search_what_their_record_shows_admins(): void
    {
        $word = 'Zq'.$this->unknownId();
        $person = $this->asSomeone(fn (): Person => $this->app->make(PersonRepository::class)->create(new NewPerson("Legal {$word}", displayName: 'Shown Only')));
        $listing = $this->app->make(PersonListing::class);

        $this->assertSame([$person->id], $listing->query(new PersonFilter([$word], searchesProfile: true))->pluck('id')->all());
        $this->assertSame([], $listing->query(new PersonFilter([$word], searchesProfile: false))->pluck('id')->all(), 'A caller who may search names alone does not find a person by their legal name.');
        $this->assertSame([$person->id], $listing->query(new PersonFilter(['Shown', $word], searchesProfile: true))->pluck('id')->all());
    }

    public function test_a_search_treats_wildcards_as_text(): void
    {
        $as = $this->signedIn($this->staff(self::LOOKS_UP));
        $word = $this->unknownId();
        $this->asSomeone(fn (): Person => $this->fixture->person(30, "Percent {$word}"));

        $this->callOperation('GET', '/api/v1/people?search='.urlencode('%_'), headers: $as)->assertStatus(200)->assertJsonPath('items', []);
    }

    public function test_the_filters_keep_whom_they_name(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $word = 'Zq'.$this->unknownId();
        $plain = $this->asSomeone(fn (): Person => $this->fixture->person(30, "Plain {$word}"));
        $signsIn = $this->asSomeone(function () use ($word): Person {
            $person = $this->fixture->withSignIn();
            $this->app->make(PersonRepository::class)->setLegalName($person, "Signs {$word}");

            return $person;
        });
        $suspended = $this->asSomeone(fn (): Person => $this->fixture->person(30, "Suspended {$word}"));
        $this->asSomeone(fn (): Suspension|Refusal => $this->app->make(SuspensionRepository::class)->suspend($suspended, 'For the test.', ActedBy::person($plain)));
        $search = '/api/v1/people?search='.urlencode($word);

        $this->assertSame([$signsIn->public_id], $this->callOperation('GET', $search.'&hasSignIn=true', headers: $as)->assertStatus(200)->json('items.*.id'));
        $this->assertEqualsCanonicalizing([$plain->public_id, $suspended->public_id], $this->callOperation('GET', $search.'&hasSignIn=false', headers: $as)->json('items.*.id'));
        $this->assertSame([$suspended->public_id], $this->callOperation('GET', $search.'&suspended=true', headers: $as)->json('items.*.id'));
        $this->assertSame([$suspended->public_id], $this->callOperation('GET', $search.'&standing=suspended', headers: $as)->assertStatus(200)->json('items.*.id'));
    }

    public function test_the_list_is_sorted_and_paged_by_cursor(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $word = 'Zq'.$this->unknownId();
        $made = [];
        foreach (['Cy', 'Ab', 'Bo'] as $first) {
            $made[$first] = $this->asSomeone(fn (): Person => $this->fixture->person(30, "{$first} {$word}"));
        }
        $search = '/api/v1/people?search='.urlencode($word);

        $first = $this->callOperation('GET', $search.'&limit=2', headers: $as)->assertStatus(200);
        $second = $this->callOperation('GET', $search.'&limit=2&cursor='.$first->json('nextCursor'), headers: $as)->assertStatus(200);
        $backwards = $this->callOperation('GET', $search.'&sort=-displayName', headers: $as)->assertStatus(200);
        $newest = $this->callOperation('GET', $search.'&sort=-createdAt', headers: $as)->assertStatus(200);

        $this->assertSame([$made['Ab']->public_id, $made['Bo']->public_id], $first->json('items.*.id'));
        $this->assertSame([$made['Cy']->public_id], $second->json('items.*.id'));
        $this->assertNull($second->json('nextCursor'));
        $this->assertSame([$made['Cy']->public_id, $made['Bo']->public_id, $made['Ab']->public_id], $backwards->json('items.*.id'));
        $this->assertSame([$made['Bo']->public_id, $made['Ab']->public_id, $made['Cy']->public_id], $newest->json('items.*.id'));
        $this->callOperation('GET', $search.'&cursor=notacursor', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }

    public function test_a_filter_or_an_order_on_a_field_the_caller_may_not_see_is_refused_naming_the_permission(): void
    {
        [$narrow, $listOnly] = $this->keysHolding([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersPersonPhotoView], [Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $countedBefore = (int) DB::table('security_events')->where('type', 'permissionRefused')->sum('count');

        $this->callOperation('GET', '/api/v1/people?standing=good', headers: $narrow)->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.devMessage', fn (string $message): bool => str_contains($message, 'members.membership.view'));
        $this->callOperation('GET', '/api/v1/people?suspended=false', headers: $narrow)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/people?hasSignIn=true&sort=-createdAt&limit=1', headers: $narrow)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people?limit=1', headers: $listOnly)->assertStatus(403)
            ->assertJsonPath('error.devMessage', fn (string $message): bool => str_contains($message, 'members.person.view'));
        $this->assertSame($countedBefore + 3, (int) DB::table('security_events')->where('type', 'permissionRefused')->sum('count'), 'Each refusal is counted as a security event, as the layer counts its own.');
    }

    public function test_the_plan_filter_keeps_those_on_the_plan_and_leaves_out_the_rest(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $word = 'Zq'.$this->unknownId();
        [$onPlan, $onOther] = array_map(fn (string $first): Person => $this->asSomeone(fn (): Person => $this->fixture->person(30, "{$first} {$word}")), ['Ann', 'Ben']);
        $plan = $this->asSomeone(function () use ($onPlan, $onOther): Plan {
            $memberships = $this->app->make(MembershipFixture::class);
            $plan = $memberships->plan();
            $memberships->inGoodStanding($plan, $onPlan);
            $memberships->inGoodStanding($memberships->plan(), $onOther);

            return $plan;
        });
        $search = '/api/v1/people?search='.urlencode($word);

        $this->assertSame([$onPlan->public_id], $this->callOperation('GET', $search.'&planId='.$plan->public_id, headers: $as)->assertStatus(200)->json('items.*.id'));
    }

    public function test_the_first_term_filter_keeps_the_new_members_whose_first_term_waits_for_a_course(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $word = 'Zq'.$this->unknownId();
        [$waiting, $good, $unpaid] = array_map(fn (string $first): Person => $this->asSomeone(fn (): Person => $this->fixture->person(30, "{$first} {$word}")), ['Ann', 'Ben', 'Cy']);
        $this->asSomeone(function () use ($waiting, $good, $unpaid): bool {
            $memberships = $this->app->make(MembershipFixture::class);
            $memberships->firstTermWaiting(null, $waiting);
            $memberships->inGoodStanding(null, $good);
            $this->app->make(MembershipRepository::class)->create(new NewMembership($unpaid, $memberships->plan()));

            return true;
        });
        $search = '/api/v1/people?search='.urlencode($word).'&sort=displayName';

        $this->assertSame([$waiting->public_id], $this->callOperation('GET', $search.'&firstTermWaits=true', headers: $as)->assertStatus(200)->json('items.*.id'), 'Pending for a first term, not unpaid, not good (MEM-24).');
        $this->assertSame([$good->public_id, $unpaid->public_id], $this->callOperation('GET', $search.'&firstTermWaits=false', headers: $as)->assertStatus(200)->json('items.*.id'));
    }

    public function test_a_standing_filter_pages_one_at_a_time_past_people_of_no_standing(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $word = 'Zq'.$this->unknownId();
        $this->asSomeone(function () use ($word): void {
            for ($index = 0; $index < 101; $index++) {
                $this->fixture->person(30, sprintf('A%03d %s', $index, $word));
            }
        });
        $suspended = array_map(fn (string $first): Person => $this->asSomeone(function () use ($first, $word): Person {
            $named = $this->app->make(PersonRepository::class)->setLegalName($this->fixture->suspended(), "{$first} {$word}");
            $this->assertInstanceOf(Person::class, $named);

            return $named;
        }), ['Ya', 'Yb']);
        $search = '/api/v1/people?search='.urlencode($word).'&standing=suspended&limit=1';

        $first = $this->callOperation('GET', $search, headers: $as)->assertStatus(200);
        $this->assertSame([$suspended[0]->public_id], $first->json('items.*.id'));
        $second = $this->callOperation('GET', $search.'&cursor='.$first->json('nextCursor'), headers: $as)->assertStatus(200);
        $this->assertSame([$suspended[1]->public_id], $second->json('items.*.id'));
        $this->assertNull($second->json('nextCursor'));
    }

    public function test_people_made_within_one_second_are_paged_by_when_they_were_made_without_a_repeat_or_a_gap(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $word = 'Zq'.$this->unknownId();
        $this->travelTo(CarbonImmutable::now()->startOfSecond()->addMilliseconds(500));
        $made = array_map(fn (string $first): string => $this->asSomeone(fn (): Person => $this->fixture->person(30, "{$first} {$word}"))->public_id, ['Cy', 'Ab', 'Bo']);
        $search = '/api/v1/people?search='.urlencode($word).'&limit=1';

        foreach (['createdAt' => $made, '-createdAt' => array_reverse($made)] as $sort => $expected) {
            $seen = [];
            $cursor = null;
            do {
                $page = $this->callOperation('GET', $search.'&sort='.$sort.($cursor === null ? '' : '&cursor='.$cursor), headers: $as)->assertStatus(200);
                array_push($seen, ...$page->json('items.*.id'));
                $cursor = $page->json('nextCursor');
            } while (is_string($cursor) && count($seen) < 10);
            $this->assertSame($expected, $seen, "Sorted by {$sort}.");
        }
    }

    public function test_people_made_within_one_second_are_paged_without_a_repeat_or_a_gap_where_the_list_is_kept_to_one_standing(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $word = 'Zs'.$this->unknownId();
        $this->travelTo(CarbonImmutable::now()->startOfSecond()->addMilliseconds(500));
        $memberships = $this->app->make(MembershipFixture::class);
        $made = array_map(fn (string $first): string => $this->asSomeone(function () use ($first, $word, $memberships): Person {
            $person = $this->fixture->person(30, "{$first} {$word}");
            $memberships->inGoodStanding(null, $person);

            return $person;
        })->public_id, ['Cy', 'Ab', 'Bo']);
        $this->asSomeone(fn (): Person => $this->fixture->person(30, "Dee {$word}"));
        $search = '/api/v1/people?search='.urlencode($word).'&standing=good&limit=1';

        foreach (['createdAt' => $made, '-createdAt' => array_reverse($made)] as $sort => $expected) {
            $seen = [];
            $cursor = null;
            do {
                $page = $this->callOperation('GET', $search.'&sort='.$sort.($cursor === null ? '' : '&cursor='.$cursor), headers: $as)->assertStatus(200);
                array_push($seen, ...$page->json('items.*.id'));
                $cursor = $page->json('nextCursor');
            } while (is_string($cursor) && count($seen) < 10);
            $this->assertSame($expected, $seen, "Sorted by {$sort}.");
        }
    }

    public function test_a_blank_sort_standing_or_filter_is_refused_as_malformed(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));

        foreach (['sort=', 'standing=', 'suspended=', 'hasSignIn=%20', 'search=%20%20'] as $query) {
            $this->callOperation('GET', '/api/v1/people?'.$query, headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        }
    }

    public function test_a_member_may_not_list_the_roll_and_an_undeclared_field_is_refused(): void
    {
        $member = $this->signedIn($this->person());
        $as = $this->signedIn($this->staff(self::LOOKS_UP));

        $this->callOperation('GET', '/api/v1/people', headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/people?colour=red', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['colour']]]);
        $this->callOperation('GET', '/api/v1/people?search=a', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['search']]]);
    }

    /**
     * The headers of integration keys calling alone, each given exactly some permissions.
     *
     * @param  list<Permission>  ...$held  What each key holds.
     * @return list<array<string, string>>
     */
    private function keysHolding(array ...$held): array
    {
        $given = [];
        $headers = [];
        foreach ($held as $permissions) {
            $keyId = $this->ids->next();
            $given[$keyId->value] = $permissions;
            $token = $this->ids->next()->value;
            $this->callers->accept($token, new Caller(CredentialType::IntegrationKey, integrationKeyId: $keyId));
            $headers[] = ['Authorization' => 'Bearer '.$token];
        }
        $this->swap(KeyPermissions::class, new FixedKeyPermissions($given));
        // The keys are scripted and stored nowhere, so what the layer records of their reads is kept here.
        $this->swap(IntegrationKeyVerifier::class, new RecordingKeyVerifier);
        $this->app->forgetInstance(PermissionFunction::class);
        $this->app->forgetInstance(Authorizer::class);

        return $headers;
    }
}
