<?php

declare(strict_types=1);

namespace Tests\Feature\Pages;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Memberships\Membership;
use App\Models\Pages\Page;
use App\Models\Pages\PageVersion;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use Illuminate\Support\Facades\DB;

/**
 * The operations on pages (docs/design.md CNT-1 to CNT-4): making and changing a page keeps every version
 * with who made it; a page for a set of people is read by the people in it and refused to anyone else
 * with its audience named, and its files with it; a page for everyone is read by anyone at its public
 * address; each answered as it declares, refusing a field it does not declare and an id it does not know,
 * never stored along the way.
 */
final class PageOperationsTest extends PagesTestCase
{
    public function test_a_page_is_made_as_its_first_version_under_the_admin_audited_and_answered_as_declared(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MessagesPageManage, Permission::MessagesPageViewAll]);

        $response = $this->callOperation('POST', '/api/v1/pages', ['title' => 'Workshop rules', 'body' => "# Before you start\r\n\r\n- Sign in.", 'audience' => ['set' => 'goodStanding']], [...$as, 'Idempotency-Key' => 'page-'.$this->unknownId()->value]);

        $response->assertStatus(201);
        $this->assertSame(['id', 'title', 'body', 'audience', 'version', 'changedAt', 'retiredAt', 'files'], array_keys((array) $response->json()));
        $response->assertJsonPath('title', 'Workshop rules')->assertJsonPath('body', "# Before you start\n\n- Sign in.")
            ->assertJsonPath('audience', ['set' => 'goodStanding', 'recordId' => null])->assertJsonPath('version', 1)->assertJsonPath('retiredAt', null)->assertJsonPath('files', []);
        $id = (string) $response->json('id');
        $entry = DB::table('audit_entries')->where('record_kind', 'page')->where('record_public_id', $id)->sole();
        $this->assertSame(['created', $admin->public_id, 'createPage'], [$entry->action, $entry->actor_person_id, $entry->operation_id]);
        $this->callOperation('GET', "/api/v1/pages/{$id}/versions", headers: $as)->assertStatus(200)
            ->assertJsonPath('items.0.number', 1)->assertJsonPath('items.0.madeByPersonId', $admin->public_id)->assertJsonCount(1, 'items');
    }

    public function test_a_page_is_made_once_under_one_idempotency_key_and_not_at_all_without_one(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesPageManage]);
        $body = ['title' => 'Once '.$this->unknownId()->value, 'body' => 'Text.', 'audience' => null];
        $headers = [...$as, 'Idempotency-Key' => 'page-'.$this->unknownId()->value];

        $this->callOperation('POST', '/api/v1/pages', $body, $as)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $first = $this->callOperation('POST', '/api/v1/pages', $body, $headers)->assertStatus(201);
        $second = $this->callOperation('POST', '/api/v1/pages', $body, $headers)->assertStatus(201);

        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertSame(1, DB::table('page_versions')->where('title', $body['title'])->count());
    }

    public function test_a_change_keeps_the_version_before_it_and_a_change_that_changes_nothing_makes_none(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MessagesPageManage, Permission::MessagesPageViewAll]);
        $page = $this->pages->page(new PeopleSetChoice(PeopleSetKey::GoodStanding), "The first words.\n");
        $path = '/api/v1/pages/'.$page->public_id;

        $this->callOperation('PATCH', $path, ['body' => "The second words.\r\nAnd a line.", 'audience' => null], $as)->assertStatus(200)
            ->assertJsonPath('version', 2)->assertJsonPath('body', "The second words.\nAnd a line.")->assertJsonPath('audience', null);
        $this->callOperation('PATCH', $path, ['body' => "The second words.\nAnd a line."], $as)->assertStatus(200)->assertJsonPath('version', 2);

        $this->callOperation('GET', $path.'/versions/1', headers: $as)->assertStatus(200)
            ->assertJsonPath('body', "The first words.\n")->assertJsonPath('audience.set', 'goodStanding')->assertJsonPath('madeByPersonId', null);
        $this->callOperation('GET', $path.'/versions/2', headers: $as)->assertStatus(200)
            ->assertJsonPath('body', "The second words.\nAnd a line.")->assertJsonPath('madeByPersonId', $admin->public_id);
        $this->callOperation('GET', $path.'/versions', headers: $as)->assertStatus(200)->assertJsonCount(2, 'items')
            ->assertJsonPath('items.0.number', 1)->assertJsonPath('items.1.number', 2);
        $this->assertSame(2, $this->rowsOf('page_versions', $page->id));
    }

    public function test_an_input_the_page_does_not_take_is_refused_and_changes_nothing(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesPageManage]);
        $headers = [...$as, 'Idempotency-Key' => 'page-'.$this->unknownId()->value];
        $body = ['title' => 'Refused', 'body' => 'Text.', 'audience' => null];
        $page = $this->pages->page();
        $before = DB::table('pages')->count();

        $this->callOperation('POST', '/api/v1/pages', [...$body, 'version' => 3], $headers)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['version']]]);
        $this->callOperation('POST', '/api/v1/pages', [...$body, 'title' => ''], $headers)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['title']]]);
        $this->callOperation('POST', '/api/v1/pages', [...$body, 'body' => "Bell \x07 rings."], $headers)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['body']]]);
        $this->callOperation('POST', '/api/v1/pages', [...$body, 'audience' => ['set' => 'onPlan']], $headers)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['audience']]]);
        $this->callOperation('POST', '/api/v1/pages', [...$body, 'audience' => ['set' => 'goodStanding', 'recordId' => $this->unknownId()->value]], $headers)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['audience']]]);
        $this->callOperation('POST', '/api/v1/pages', [...$body, 'audience' => ['set' => 'roleHolders', 'recordId' => $this->unknownId()->value]], $headers)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['audience']]]);
        $this->callOperation('PATCH', '/api/v1/pages/'.$page->public_id, [], $as)->assertStatus(400);
        $this->callOperation('PATCH', '/api/v1/pages/'.$page->public_id, ['audience' => ['set' => 'onPlan', 'recordId' => $this->unknownId()->value]], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');

        $this->assertSame($before, DB::table('pages')->count());
        $this->assertSame(1, $this->rowsOf('page_versions', $page->id));
    }

    public function test_a_members_page_is_read_by_a_member_and_refused_to_a_lapsed_member_with_its_audience_named(): void
    {
        [, $good] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        [, $lapsed] = $this->memberSignedIn(fn (): Membership => $this->fixture->lapsed());
        $page = $this->pages->page(new PeopleSetChoice(PeopleSetKey::GoodStanding), 'For members.');
        $path = '/api/v1/pages/'.$page->public_id;

        $this->callOperation('GET', $path, headers: $good)->assertStatus(200)->assertJsonPath('body', 'For members.')->assertJsonPath('audience.set', 'goodStanding');
        $refused = $this->callOperation('GET', $path, headers: $lapsed)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $this->assertStringContainsString('members in good standing', (string) $refused->json('error.message'));
        $this->callOperation('GET', $path)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');

        $this->assertContains($page->public_id, $this->listed('/api/v1/pages', $good));
        $this->assertNotContains($page->public_id, $this->listed('/api/v1/pages', $lapsed));
        $this->assertNotContains($page->public_id, $this->listed('/api/v1/publicPages', []));
        $this->callOperation('GET', '/api/v1/publicPages/'.$page->public_id)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_a_personal_token_is_refused_a_page_for_a_set_with_its_audience_named_since_it_reaches_through_own_alone(): void
    {
        $holder = $this->stored(Person::class)->whereKey($this->fixture->inGoodStanding()->person_id)->firstOrFail();
        [, $personal] = $this->signedIn(scope: TokenScope::PersonalToken, person: $holder);
        $page = $this->pages->page(new PeopleSetChoice(PeopleSetKey::GoodStanding));

        // The permission function gives a token that reaches nobody else only `own` (API-18), so the
        // scope readPage declares for a personal token reaches no page for a set: the lead's to decide.
        $this->callOperation('GET', '/api/v1/pages/'.$page->public_id, headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $this->assertNotContains($page->public_id, $this->listed('/api/v1/pages', $personal));
    }

    public function test_a_page_for_a_role_is_read_by_its_holders_alone(): void
    {
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Readers '.$this->ids->next()->value, new AreaLevels($levels), []));
        [$holder, $asHolder] = $this->signedIn();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($holder, $role, null, null));
        [, $other] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $page = $this->pages->page(new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id));

        $this->callOperation('GET', '/api/v1/pages/'.$page->public_id, headers: $asHolder)->assertStatus(200)->assertJsonPath('audience.recordId', $role->public_id);
        $this->callOperation('GET', '/api/v1/pages/'.$page->public_id, headers: $other)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $this->assertContains($page->public_id, $this->listed('/api/v1/pages', $asHolder));
        $this->assertNotContains($page->public_id, $this->listed('/api/v1/pages', $other));
    }

    public function test_a_members_pages_file_is_refused_the_same_way_and_has_no_guessable_address(): void
    {
        [, $good] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        [, $lapsed] = $this->memberSignedIn(fn (): Membership => $this->fixture->lapsed());
        $page = $this->pages->page(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $bytes = $this->pagesPicture();
        [$file] = $this->pages->file($page, 'plan.png', $bytes);
        [$otherFile] = $this->pages->file($this->pages->page(new PeopleSetChoice(PeopleSetKey::GoodStanding)));
        $path = '/api/v1/pages/'.$page->public_id.'/files/'.$file->public_id;

        $read = $this->callOperation('GET', $path, headers: $good)->assertStatus(200);
        $this->assertSame($bytes, $read->streamedContent());
        $this->assertSame('image/png', $read->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment; filename=plan.png', (string) $read->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $read->headers->get('X-Content-Type-Options'));
        $this->callOperation('GET', $path, headers: $lapsed)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $this->callOperation('GET', '/api/v1/publicPages/'.$page->public_id.'/files/'.$file->public_id)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/pages/'.$page->public_id.'/files/'.$otherFile->public_id, headers: $good)->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->assertMatchesRegularExpression('/^[0-9A-Za-z]{22}$/', $file->public_id, 'The address holds a random id, never a count or the name.');
        $this->callOperation('GET', '/api/v1/pages/'.$page->public_id, headers: $good)->assertStatus(200)
            ->assertJsonPath('files.0.id', $file->public_id)->assertJsonPath('files.0.name', 'plan.png')->assertJsonPath('files.0.type', 'png')->assertJsonPath('files.0.sizeBytes', strlen($bytes));
    }

    public function test_a_page_for_everyone_is_read_by_anyone_at_its_public_address_and_not_at_the_members_one(): void
    {
        [, $good] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $page = $this->pages->page(null, 'For everyone.');
        $bytes = $this->pagesPicture();
        [$file] = $this->pages->file($page, 'map.png', $bytes);

        $this->assertContains($page->public_id, $this->listed('/api/v1/publicPages', []));
        $this->callOperation('GET', '/api/v1/publicPages/'.$page->public_id)->assertStatus(200)->assertJsonPath('body', 'For everyone.')->assertJsonPath('audience', null);
        $this->assertSame($bytes, $this->callOperation('GET', '/api/v1/publicPages/'.$page->public_id.'/files/'.$file->public_id)->assertStatus(200)->streamedContent());
        $this->callOperation('GET', '/api/v1/pages/'.$page->public_id, headers: $good)->assertStatus(404);
        $this->assertNotContains($page->public_id, $this->listed('/api/v1/pages', $good));
    }

    public function test_a_pages_text_with_markup_is_kept_as_written_and_answered_only_as_json_text(): void
    {
        $body = "# Notice\n<script>alert(1)</script> <b>bold</b> & <img src=x onerror=alert(2)>";
        $page = $this->pages->page(null, $body);

        $response = $this->callOperation('GET', '/api/v1/publicPages/'.$page->public_id)->assertStatus(200);

        $this->assertSame($body, $response->json('body'));
        $this->assertStringStartsWith('application/json', (string) $response->headers->get('Content-Type'));
        $this->assertSame($body, $this->stored(PageVersion::class)->where('page_id', $page->id)->value('body'));
    }

    public function test_a_file_put_again_at_its_name_keeps_its_id_a_file_not_taken_is_refused_and_a_removed_file_is_gone(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesPageManage]);
        $page = $this->pages->page();
        $path = '/api/v1/pages/'.$page->public_id.'/files/';
        $first = $this->pagesPicture();
        $second = $this->pagesPicture();

        $put = $this->putFile($path.'hall.png', $first, $as)->assertStatus(200)->assertJsonPath('name', 'hall.png')->assertJsonPath('type', 'png');
        $id = (string) $put->json('id');
        $this->putFile($path.'hall.png', $second, $as)->assertStatus(200)->assertJsonPath('id', $id)->assertJsonPath('sizeBytes', strlen($second));
        $this->assertSame($second, $this->callOperation('GET', '/api/v1/publicPages/'.$page->public_id.'/files/'.$id)->streamedContent());
        $this->assertSame(1, DB::table('stored_files')->where('purpose', 'pageFile')->where('owner_id', $page->id)->count(), 'The file it replaced is removed.');

        $this->putFile($path.'program.bin', "MZ\x90\x00\x03\x00\x00\x00".random_bytes(200), $as)->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        $markup = $this->putFile($path.'notes.html', '<html><script>alert(1)</script></html>', $as)->assertStatus(200)->assertJsonPath('type', 'text');
        $served = $this->callOperation('GET', '/api/v1/publicPages/'.$page->public_id.'/files/'.$markup->json('id'))->assertStatus(200);
        $this->assertStringStartsWith('text/plain', (string) $served->headers->get('Content-Type'), 'Markup in a file is served as the text it is, never as a page.');
        $this->assertStringStartsWith('attachment;', (string) $served->headers->get('Content-Disposition'));
        $this->callOperation('DELETE', $path.$markup->json('id'), headers: $as)->assertStatus(204);
        $this->putFile($path.'..', $first, $as)->assertStatus(404);
        $this->putFile($path.'hall.png?name=other', $first, $as)->assertStatus(400);

        $this->callOperation('DELETE', $path.$id, headers: $as)->assertStatus(204);
        $this->callOperation('GET', '/api/v1/publicPages/'.$page->public_id.'/files/'.$id)->assertStatus(404);
        $this->assertSame(0, $this->rowsOf('page_files', $page->id));
        $this->assertSame(0, DB::table('stored_files')->where('purpose', 'pageFile')->where('owner_id', $page->id)->count());
    }

    public function test_retiring_a_page_removes_its_files_keeps_its_versions_and_shows_it_to_nobody(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesPageManage, Permission::MessagesPageViewAll]);
        [, $good] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $page = $this->pages->page(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $open = $this->pages->page();
        $this->pages->file($page);
        $this->pages->file($open);
        $path = '/api/v1/pages/'.$page->public_id;

        $retired = $this->callOperation('DELETE', $path, headers: $as)->assertStatus(200)->assertJsonPath('files', []);
        $this->assertNotNull($retired->json('retiredAt'));
        $this->callOperation('DELETE', $path, headers: $as)->assertStatus(200)->assertJsonPath('retiredAt', $retired->json('retiredAt'));
        $this->callOperation('DELETE', '/api/v1/pages/'.$open->public_id, headers: $as)->assertStatus(200);

        $this->assertSame(0, DB::table('stored_files')->where('purpose', 'pageFile')->whereIn('owner_id', [$page->id, $open->id])->count());
        $this->callOperation('GET', $path, headers: $good)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/publicPages/'.$open->public_id)->assertStatus(404);
        $this->assertNotContains($page->public_id, $this->listed('/api/v1/pages', $good));
        $this->assertNotContains($open->public_id, $this->listed('/api/v1/publicPages', []));
        $this->callOperation('PATCH', $path, ['title' => 'Back again'], $as)->assertStatus(409)->assertJsonPath('error.code', 'pageRetired');
        $this->putFile($path.'/files/late.png', $this->pagesPicture(), $as)->assertStatus(409)->assertJsonPath('error.code', 'pageRetired');
        $this->callOperation('GET', $path.'/versions/1', headers: $as)->assertStatus(200);
        $this->assertContains($page->public_id, $this->listed('/api/v1/managedPages', $as));
        $this->assertSame(1, $this->stored(Page::class)->whereKey($page->id)->count());
    }

    public function test_the_operations_are_refused_without_their_permission_and_the_admins_with_a_personal_token(): void
    {
        $page = $this->pages->page(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        [, $member] = $this->signedIn();
        [, $personal] = $this->signedIn([Permission::MessagesPageManage, Permission::MessagesPageViewAll], TokenScope::PersonalToken);
        $create = ['title' => 'Taken over', 'body' => '', 'audience' => null];

        $this->callOperation('POST', '/api/v1/pages', $create, [...$member, 'Idempotency-Key' => 'page-'.$this->unknownId()->value])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', '/api/v1/pages', $create, [...$personal, 'Idempotency-Key' => 'page-'.$this->unknownId()->value])->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('PATCH', '/api/v1/pages/'.$page->public_id, ['title' => 'Taken over'], $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('DELETE', '/api/v1/pages/'.$page->public_id, headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/managedPages', headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/pages/'.$page->public_id.'/versions', headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->putFile('/api/v1/pages/'.$page->public_id.'/files/a.png', $this->pagesPicture(), $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame(1, $this->rowsOf('page_versions', $page->id));
        $this->assertSame(0, $this->rowsOf('page_files', $page->id));
    }

    public function test_an_unknown_page_version_or_file_is_not_found(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesPageManage, Permission::MessagesPageViewAll]);
        [, $good] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $page = $this->pages->page();
        $unknown = $this->unknownId()->value;

        foreach (['/api/v1/publicPages/'.$unknown, '/api/v1/publicPages/'.$page->public_id.'/files/'.$unknown] as $path) {
            $this->callOperation('GET', $path)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        }
        $this->callOperation('GET', '/api/v1/pages/'.$unknown, headers: $good)->assertStatus(404);
        $this->callOperation('PATCH', '/api/v1/pages/'.$unknown, ['title' => 'No page'], $as)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/pages/'.$page->public_id.'/versions/2', headers: $as)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/pages/'.$page->public_id.'/versions/0', headers: $as)->assertStatus(404);
        $this->callOperation('DELETE', '/api/v1/pages/'.$page->public_id.'/files/'.$unknown, headers: $as)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/publicPages?cursor=madeUp')->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
        $this->callOperation('GET', '/api/v1/pages?cursor=madeUp', headers: $good)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
    }

    /**
     * The ids of every page a list answers a caller, following its cursor.
     *
     * @param  string  $path  The list's path.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return list<string>
     */
    private function listed(string $path, array $headers): array
    {
        $ids = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', $path.'?limit=200'.($cursor === null ? '' : '&cursor='.$cursor), headers: $headers)->assertStatus(200);
            foreach ((array) $response->json('items') as $item) {
                $ids[] = (string) ((array) $item)['id'];
            }
            $next = $response->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);

        return $ids;
    }

    /**
     * A small picture of the test's own.
     */
    private function pagesPicture(): string
    {
        return "\x89PNG\r\n\x1A\n\0\0\0\rIHDR".random_bytes(600);
    }
}
