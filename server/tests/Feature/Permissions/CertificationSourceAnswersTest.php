<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\PermissionsWithin;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Services\Certifications\CertificationAnswers;
use App\Services\Memberships\MembershipDays;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;

/**
 * The answers that say where a permission comes from name a certification beside the roles
 * (docs/design.md PRM-3, PRM-5, PRM-8, CERT-6, SEC-10): what a person may do and who holds a permission
 * list each certification that gives it with where it gives it, until when its holding counts and when it
 * was last used, under the visibility the roles are under, and its name only to a caller who may see the
 * holding; and the admin's list of holdings keeps to the certifications that carry permissions, each
 * holding with what it carries and its last use, for a caller who sees the roles of every person alone.
 * The clock is stopped at the start of each test.
 */
final class CertificationSourceAnswersTest extends CertificationSourcesTestCase
{
    public function test_what_a_person_may_do_names_each_certification_beside_the_roles_with_where_until_when_and_its_last_use(): void
    {
        [$holder, $own] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $everywhere = $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView], validityDays: self::VALIDITY_DAYS);
        $teaching = $this->carrying([Permission::CertificationsCertificationHoldingCreate], PermissionsWithin::Course);
        $course = $this->courseTaughtBy($teaching);
        $this->grantTo($holder, $everywhere);
        $this->grantTo($holder, $teaching);
        $until = CarbonImmutable::createFromFormat('!Y-m-d', $this->app->make(MembershipDays::class)->today())?->addDays(self::VALIDITY_DAYS - 1)->format('Y-m-d');

        $rows = $this->rowsOf($this->callOperation('GET', '/api/v1/people/'.$holder->public_id.'/permissions?limit=200', headers: $own)->assertStatus(200));
        $both = $rows[Permission::MembersPersonIdentify, Permission::MembersPersonListView->value];
        $this->assertCount(1, $both['roles'], 'A permission given by both lists both.');
        $this->assertSame([['certificationId' => $everywhere->public_id, 'name' => $everywhere->name, 'within' => 'everywhere', 'countsUntil' => $until, 'lastUsedAt' => null]], ApiTestCase::withoutTags($both['certifications']));
        $this->assertSame([], $both['limitedTo']);
        $within = $rows[Permission::CertificationsCertificationHoldingCreate->value];
        $this->assertSame([], $within['roles'], 'A permission only a certification gives has no roles.');
        $this->assertSame([['certificationId' => $teaching->public_id, 'name' => $teaching->name, 'within' => 'course', 'countsUntil' => null, 'lastUsedAt' => null]], ApiTestCase::withoutTags($within['certifications']));
        $this->assertSame([['type' => 'course', 'recordId' => $course->public_id]], ApiTestCase::withoutTags($within['limitedTo']), 'The course it is given within is in the limits.');

        $this->powers->live = true;
        $this->assertTrue($this->answers()->forOperation($this->callerNow($holder), Permission::MembersPersonList));
        $used = $this->rowsOf($this->callOperation('GET', '/api/v1/people/'.$holder->public_id.'/permissions?limit=200', headers: $own)->assertStatus(200));
        $this->assertSame(now()->utc()->format('Y-m-d\TH:i:s'), substr((string) $used[Permission::MembersPersonIdentify, Permission::MembersPersonListView->value]['certifications'][0]['lastUsedAt'], 0, 19), 'A use stamps the holding that gave it.');
    }

    public function test_who_holds_a_permission_names_each_certification_and_a_holder_through_a_certification_alone_has_no_roles(): void
    {
        [, $as] = $this->signedIn([Permission::SystemRoleView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::CertificationsCertificationHoldingView]);
        $alone = $this->people->person();
        [$both] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $certification = $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $this->grantTo($alone, $certification);
        $this->grantTo($both, $certification);

        $holders = $this->holdersOf(Permission::MembersPersonList, $as);
        $this->assertSame([], $holders[$alone->public_id]['roles']);
        $this->assertSame([['certificationId' => $certification->public_id, 'name' => $certification->name, 'within' => 'everywhere', 'countsUntil' => null, 'lastUsedAt' => null]], ApiTestCase::withoutTags($holders[$alone->public_id]['certifications']));
        $this->assertCount(1, $holders[$both->public_id]['roles']);
        $this->assertSame($certification->public_id, $holders[$both->public_id]['certifications'][0]['certificationId']);
    }

    public function test_a_caller_who_may_not_see_the_holder_is_told_no_holding_and_one_who_may_not_see_the_holding_no_name(): void
    {
        $holder = $this->people->person();
        $certification = $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $this->grantTo($holder, $certification);
        [, $blind] = $this->signedIn([Permission::SystemRoleView]);
        [, $roles] = $this->signedIn([Permission::SystemRoleView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [, $holdings] = $this->signedIn([Permission::SystemRoleView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::CertificationsCertificationHoldingView]);

        $this->callOperation('GET', '/api/v1/people/'.$holder->public_id.'/permissions', headers: $blind)->assertStatus(404);
        $this->assertArrayNotHasKey($holder->public_id, $this->holdersOf(Permission::MembersPersonList, $blind));
        $unnamed = $this->rowsOf($this->callOperation('GET', '/api/v1/people/'.$holder->public_id.'/permissions?limit=200', headers: $roles)->assertStatus(200));
        $this->assertNull($unnamed[Permission::MembersPersonIdentify, Permission::MembersPersonListView->value]['certifications'][0]['name'], 'A caller who sees the roles and not the holding is told the source without its name.');
        $this->assertSame($certification->public_id, $unnamed[Permission::MembersPersonIdentify, Permission::MembersPersonListView->value]['certifications'][0]['certificationId']);
        $this->assertNull($this->holdersOf(Permission::MembersPersonList, $roles)[$holder->public_id]['certifications'][0]['name']);
        $this->assertSame($certification->name, $this->holdersOf(Permission::MembersPersonList, $holdings)[$holder->public_id]['certifications'][0]['name']);
    }

    public function test_the_list_of_holdings_keeps_to_those_that_carry_permissions_each_with_what_it_carries_and_its_last_use(): void
    {
        [, $as] = $this->signedIn([Permission::SystemRoleView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::CertificationsCertificationHoldingView]);
        $holder = $this->people->person();
        $carrying = $this->carrying([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $nothing = $this->carrying([]);
        $this->grantTo($holder, $carrying);
        $this->grantTo($holder, $nothing);
        $this->powers->live = true;
        $this->assertTrue($this->answers()->forOperation($this->callerNow($holder), Permission::MembersPersonList));

        $carriers = $this->holdingsOf($holder, '&carriesPermissions=true', $as);
        $this->assertSame([$carrying->public_id], array_column(array_column($carriers, 'certification'), 'id'));
        $carried = array_values(array_filter(Permission::cases(), static fn (Permission $permission): bool => in_array($permission->value, $carriers[0]['carries'], true)));
        $this->assertSame(array_map(static fn (Permission $permission): string => $permission->value, $carried), $carriers[0]['carries'], 'In the catalogue\'s order.');
        $this->assertContains(Permission::MembersPersonList->value, $carriers[0]['carries']);
        $this->assertContains(Permission::EventsEventManage->value, $carriers[0]['carries']);
        $this->assertSame(now()->utc()->format('Y-m-d\TH:i:s'), substr((string) $carriers[0]['lastUsedAt'], 0, 19));
        $none = $this->holdingsOf($holder, '&carriesPermissions=false', $as);
        $this->assertSame([$nothing->public_id], array_column(array_column($none, 'certification'), 'id'));
        $this->assertSame([], $none[0]['carries']);
        $this->assertNull($none[0]['lastUsedAt']);

        [, $steward] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::CertificationsCertificationHoldingView]);
        $shown = $this->holdingsOf($holder, '', $steward);
        $this->assertCount(2, $shown);
        $this->assertArrayNotHasKey('carries', $shown[0], 'What it carries and its last use are given only to a caller who sees the holder\'s roles.');
        $this->assertArrayNotHasKey('lastUsedAt', $shown[0]);
        $this->callOperation('GET', '/api/v1/certificationHoldings?carriesPermissions=true', headers: $steward)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::SystemRoleView, Permission::SystemRoleMineView->value);
    }

    public function test_the_holdings_of_a_page_are_answered_in_the_same_statements_however_many_it_holds(): void
    {
        [$admin] = $this->signedIn([Permission::SystemRoleView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::CertificationsCertificationHoldingView]);
        $caller = $this->callerNow($admin);
        $pages = [];
        foreach ([2, 6] as $count) {
            $pages[$count] = [];
            for ($i = 0; $i < $count; $i++) {
                $holder = $this->people->person();
                $permission = match ($i % 3) {
                    0 => Permission::CertificationsCertificationHoldingCreate,
                    1 => Permission::MembersPersonList,
                    default => Permission::EventsEventManage,
                };
                $pages[$count][] = $this->grantTo($holder, $this->carrying([$permission], $i % 3 === 0 ? PermissionsWithin::Course : null));
                if ($i % 3 === 0) {
                    $this->courseTaughtBy($pages[$count][$i]->certification);
                }
                $this->assertTrue($this->answers()->forOperation($this->callerNow($holder), $permission));
            }
        }
        $answers = $this->app->make(CertificationAnswers::class);
        $answers->holdingAnswers($pages[2], $caller);

        $statements = 0;
        DB::listen(static function () use (&$statements): void {
            $statements++;
        });
        $counts = [];
        foreach ($pages as $count => $holdings) {
            $read = $this->stored(CertificationHolding::class)->whereIn('id', array_map(static fn (CertificationHolding $holding): int => $holding->id, $holdings))->orderBy('id')->get()->all();
            $read = array_values($read);
            $statements = 0;
            $this->assertCount($count, $answers->holdingAnswers($read, $caller));
            $counts[$count] = $statements;
        }
        $this->assertSame($counts[2], $counts[6], 'The same statements for two holdings as for six.');
    }

    /**
     * Each permission of a person's list, by its key, as the answer gives it.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @return array<string, array<string, mixed>>
     */
    private function rowsOf(TestResponse $response): array
    {
        $rows = [];
        foreach ((array) $response->json('items') as $row) {
            $rows[(string) $row['permission']] = $row;
        }

        return $rows;
    }

    /**
     * Every holder of a permission a caller is given, page by page, by the person's id.
     *
     * @param  Permission  $permission  The permission.
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<string, array<string, mixed>>
     */
    private function holdersOf(Permission $permission, array $as): array
    {
        $holders = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/permissions/'.$permission->value.'/holders?limit=200'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            foreach ((array) $page->json('items') as $row) {
                $holders[(string) $row['person']['id']] = $row;
            }
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $holders;
    }

    /**
     * One person's holdings in the list of holdings a caller is given, with some more of its filters.
     *
     * @param  Person  $holder  The holder.
     * @param  string  $filters  More of the query, each beginning `&`.
     * @param  array<string, string>  $as  The caller's headers.
     * @return list<array<string, mixed>>
     */
    private function holdingsOf(Person $holder, string $filters, array $as): array
    {
        $found = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/certificationHoldings?limit=200'.$filters.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            foreach ((array) $page->json('items') as $row) {
                if ($row['person']['id'] === $holder->public_id) {
                    $found[] = $row;
                }
            }
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $found;
    }
}
