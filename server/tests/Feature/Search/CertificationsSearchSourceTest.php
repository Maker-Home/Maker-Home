<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Catalogue\TokenScope;
use App\Http\Requests\Certifications\CreateCertificationRequest;
use App\Http\Requests\Certifications\ListCertificationsRequest;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use App\Support\Search\SearchHit;
use App\Support\Search\SearchResult;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\CallerFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The search source of the certifications part (docs/design.md ADM-13, D212, PRM-5, CERT-1), through the
 * whole API layer and the real records and the real permission function: a caller finds exactly the
 * certifications the list of them gives that caller. An admin who sees every one finds one by its name and
 * by its description; an area's steward only those managed from their area and the areas inside it; an
 * instructor only those their course grants or refreshes; a caller without the list's permission, and a
 * personal token its person narrowed away from the certifications, are given no group; one deleted is past.
 */
final class CertificationsSearchSourceTest extends RealSourcesTestCase
{
    public function test_an_admin_who_sees_every_certification_finds_one_by_its_name_and_by_its_description(): void
    {
        [, $admin] = $this->signedIn([Permission::CertificationsCertificationView, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate]);
        $word = $this->word();
        $about = $this->word();
        $id = $this->certification($admin, ['name' => "Bandsaw {$word}", 'description' => "The blade guard {$about}."]);
        $this->drain();

        $this->assertSame([$id], $this->foundIn($word, $admin, SearchGroup::Certifications));
        $this->assertSame([$id], $this->foundIn($about, $admin, SearchGroup::Certifications));
        $this->assertSame("Bandsaw {$word}", $this->lines(SearchGroup::Certifications, $word, $admin)->assertStatus(200)->json('items.0.title.text'));
        $this->assertHeldAsRebuilt(SearchGroup::Certifications, $id);
        $this->assertSame(['name', 'description'], array_keys($this->held(SearchGroup::Certifications, $id)->fields ?? []), 'A document holds the name and the description alone.');
    }

    public function test_a_steward_finds_only_those_managed_from_their_area_and_an_area_inside_it(): void
    {
        [, $admin] = $this->signedIn([Permission::CertificationsCertificationView, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate]);
        $areas = $this->app->make(AreaFixture::class);
        $shop = $areas->area('Shop');
        $room = $areas->area('Room', $shop);
        $elsewhere = $areas->area('Elsewhere');
        $word = $this->word();
        $ours = $this->certification($admin, ['name' => "Ours {$word}", 'areaId' => $shop->id]);
        $inside = $this->certification($admin, ['name' => "Inside {$word}", 'areaId' => $room->id]);
        $this->certification($admin, ['name' => "Theirs {$word}", 'areaId' => $elsewhere->id]);
        $this->certification($admin, ['name' => "Nobodys {$word}"]);
        $steward = $this->limited(HoldingLimitType::Area, $shop->id, Level::Manage);
        $this->drain();

        $found = $this->foundIn($word, $steward, SearchGroup::Certifications);

        $this->assertEqualsCanonicalizing([$ours, $inside], $found);
        $this->assertEqualsCanonicalizing($this->listed($steward), $found, 'A steward finds what the list gives them.');
        $this->assertCount(4, $this->foundIn($word, $admin, SearchGroup::Certifications));
    }

    public function test_an_instructor_finds_only_those_their_course_grants_or_refreshes(): void
    {
        [, $admin] = $this->signedIn([Permission::CertificationsCertificationView, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate]);
        $course = $this->ground->membersCourse($this->eventFixture->money(0))->id;
        $other = $this->ground->membersCourse($this->eventFixture->money(0))->id;
        $word = $this->word();
        $granted = $this->certification($admin, ['name' => "Granted {$word}", 'courseId' => $course]);
        $refreshed = $this->certification($admin, ['name' => "Refreshed {$word}", 'refresherCourseId' => $course]);
        $this->certification($admin, ['name' => "Other {$word}", 'courseId' => $other]);
        $instructor = $this->limited(HoldingLimitType::Course, $course, Level::Edit);
        $this->drain();

        $found = $this->foundIn($word, $instructor, SearchGroup::Certifications);

        $this->assertEqualsCanonicalizing([$granted, $refreshed], $found);
        $this->assertEqualsCanonicalizing($this->listed($instructor), $found, 'An instructor finds what the list gives them.');
    }

    public function test_a_caller_without_the_lists_permission_is_given_no_group_whatever_the_engine_holds(): void
    {
        [, $admin] = $this->signedIn([Permission::CertificationsCertificationView, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate]);
        [, $member] = $this->signedIn();
        [, $narrowAdmin] = $this->signedIn([Permission::EventsCourseView]);
        $word = $this->word();
        $id = $this->certification($admin, ['name' => "Lathe {$word}"]);
        $this->drain();

        foreach ([$member, $narrowAdmin] as $caller) {
            $this->assertFindsNothing($word, $caller, SearchGroup::Certifications);
            $this->assertNotContains('certifications', array_column((array) $this->search($word, $caller)->assertStatus(200)->json('items'), 'group'));
        }
        $this->assertSame([$id], $this->foundIn($word, $admin, SearchGroup::Certifications));
    }

    public function test_the_source_makes_no_ask_and_draws_no_line_for_a_caller_the_list_refuses(): void
    {
        [, $admin] = $this->signedIn([Permission::CertificationsCertificationView, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate]);
        [$member] = $this->signedIn();
        [$keeper] = $this->signedIn([Permission::CertificationsCertificationView]);
        $id = $this->certification($admin, ['name' => 'Drill press '.$this->word()]);
        $source = $this->source(SearchGroup::Certifications);
        $callers = $this->app->make(CallerFixture::class);

        $this->assertNull($source->ask($callers->caller($member), 'drill', 10, 0), 'No ask is made for a caller the list refuses.');
        $this->assertSame([], $source->lines($callers->caller($member), [new SearchHit($id)]), 'No line is drawn for a caller the list refuses, whatever the engine found.');
        $this->assertNotNull($source->ask($callers->caller($keeper), 'drill', 10, 0));
        $this->assertSame([$id], array_map(static fn (SearchResult $line): string => $line->id, $source->lines($callers->caller($keeper), [new SearchHit($id)])));
    }

    public function test_a_deleted_certification_is_past_and_drawn_greyed(): void
    {
        [, $admin] = $this->signedIn([Permission::CertificationsCertificationView, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate]);
        $word = $this->word();
        $offered = $this->certification($admin, ['name' => "Router {$word} one"]);
        $deleted = $this->certification($admin, ['name' => "Router {$word} {$word} two"]);
        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$deleted, null, $admin)->assertStatus(200);
        $this->drain();

        $lines = (array) $this->lines(SearchGroup::Certifications, $word, $admin)->assertStatus(200)->json('items');

        // The deleted one's name holds the words twice, so the engine ranks it first: the lines keep that
        // order, and the line says it is past, so it is drawn greyed and last.
        $this->assertSame([$deleted => true, $offered => false], array_column($lines, 'past', 'id'));
        $this->assertSame(['Deleted', null], array_map(static fn (array $line): mixed => $line['detail']['text'] ?? null, $lines));
        $this->assertHeldAsRebuilt(SearchGroup::Certifications, $deleted);
    }

    public function test_a_personal_token_its_person_narrowed_away_from_the_certifications_is_given_no_group(): void
    {
        [$person, $admin] = $this->signedIn([Permission::CertificationsCertificationView, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::EventsCourseView]);
        $word = $this->word();
        $id = $this->certification($admin, ['name' => "Welder {$word}"]);
        $this->drain();
        $narrowed = $this->callers->withPersonalToken($person, [TokenScope::SystemRead, TokenScope::EventsRead, TokenScope::RolePowers])['headers'];
        $whole = $this->callers->withPersonalToken($person)['headers'];

        $this->assertFindsNothing($word, $narrowed, SearchGroup::Certifications);
        $this->assertSame([$id], $this->foundIn($word, $whole, SearchGroup::Certifications), 'A token of everything finds what its person does.');
    }

    public function test_a_page_of_lines_costs_the_same_statements_however_many_lines_it_holds(): void
    {
        [, $admin] = $this->signedIn([Permission::CertificationsCertificationView, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate]);
        $few = $this->word();
        $many = $this->word();
        foreach (['Few '.$few => 2, 'Many '.$many => 6] as $stem => $count) {
            foreach (range(1, $count) as $n) {
                $this->certification($admin, ['name' => "{$stem} {$n}"]);
            }
        }
        $this->drain();
        $this->lines(SearchGroup::Certifications, $few, $admin)->assertStatus(200);

        [$forFew, $fewLines] = $this->statements(fn (): array => (array) $this->lines(SearchGroup::Certifications, $few, $admin)->assertStatus(200)->json('items'));
        [$forMany, $manyLines] = $this->statements(fn (): array => (array) $this->lines(SearchGroup::Certifications, $many, $admin)->assertStatus(200)->json('items'));

        $this->assertCount(2, $fewLines);
        $this->assertCount(6, $manyLines);
        $this->assertSame($forFew, $forMany);
    }

    /**
     * Call an operation, as the base class does, forgetting the certifications' form requests after it.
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
        $this->app->forgetInstance(CreateCertificationRequest::class);
        $this->app->forgetInstance(ListCertificationsRequest::class);

        return $response;
    }

    /**
     * Define a certification through the operation.
     *
     * @param  array<string, string>  $as  The headers of who defines it.
     * @param  array<string, mixed>  $fields  Its fields, its name among them.
     * @return string Its id.
     */
    private function certification(array $as, array $fields): string
    {
        return (string) $this->callOperation('POST', '/api/v1/certifications', $fields, [...$as, 'Idempotency-Key' => 'certification-'.$this->unknownId()->value])->assertStatus(201)->json('id');
    }

    /**
     * A person signed in whose one role, certifications at the level given, is limited to one record.
     *
     * @param  HoldingLimitType  $type  The type of record.
     * @param  string  $recordId  The record's id.
     * @param  Level  $level  The level in certifications.
     * @return array<string, string> The headers.
     */
    private function limited(HoldingLimitType $type, string $recordId, Level $level): array
    {
        [$person, $headers] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = $area === Area::Certifications ? $level : Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Limited '.$this->unknownId()->value, new AreaLevels($levels), []));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system(), new HoldingLimit($type, $recordId)));

        return $headers;
    }

    /**
     * The ids of every certification the list gives a caller.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @return list<string>
     */
    private function listed(array $as): array
    {
        return array_map(strval(...), array_column((array) $this->callOperation('GET', '/api/v1/certifications?limit=200', null, $as)->assertStatus(200)->json('items'), 'id'));
    }
}
