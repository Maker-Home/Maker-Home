<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Contracts\SignIn\SinglePurposeLinks;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\Documents\Document;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Documents\DocumentBook;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\RoleGrantService;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\ActedBy;
use App\Support\Documents\DocumentWriting;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use App\Support\Seams\SinglePurposeLinkTypes;
use App\Support\SignIn\LinkSubject;
use App\Support\SignIn\LinkSubjects;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * readDocumentNeighbors (docs/design.md ADM-1, CNT-1, CNT-2, CNT-7): a document's place in the list of documents
 * under the list's own filters, as listing the documents gives it to the caller. The documents on either side are
 * those beside it on the list's own pages, two of one title told apart by when each was made; for every type of
 * caller they are the rows a walk of the list gives that caller, so the two cannot drift. Each filter keeps its
 * own list, and a document the filter no longer keeps holds its place by its title; a course's or a
 * certification's list is in its order, and a document it does not carry has nothing beside it. A caller with no
 * credential steps through the documents for everyone alone, a member through those and their sets', a caller who
 * reads every document through every one; a personal token as its person, a key by its permissions, and a caller
 * whose powers are not live as the list gives them then. The document the path names is refused as reading it is,
 * counted the same; a steward who writes a document the list does not give them reads its place outside the list.
 * An unknown document is not found, and a field the list does not take as a filter is refused.
 *
 * Each test's documents are titled to come first in the list, so a walk from its start reaches them at once,
 * whatever else the shared database holds. The walk of the list for every type of caller takes seconds, so it is
 * in the group slow, which the default run leaves out and a landing runs.
 */
final class ReadDocumentNeighborsTest extends AttachedDocumentsTestCase
{
    /** The start of the titles of this test's own documents: it sorts before any title the other tests leave. */
    private const string FIRST = '00000000000000000000000000000000';

    public function test_the_documents_on_either_side_are_those_beside_it_on_the_lists_own_pages(): void
    {
        [, $viewer] = $this->signedIn([Permission::MessagesDocumentView]);
        $prefix = $this->prefix();
        $made = [];
        foreach (['Delta', 'Alpha', 'Charlie', 'Alpha', 'Bravo'] as $word) {
            $made[] = $this->made("{$prefix} {$word}");
        }

        $walked = $this->assertStepsAsListed('', $viewer, $prefix, $made);

        $this->assertCount(5, array_intersect($walked, $this->idsOf($made)));
        $firstAlpha = $this->neighborsOf($made[1], '', $viewer);
        $this->assertSame([$made[3]->public_id, "{$prefix} Alpha"], [$firstAlpha->json('next.id'), $firstAlpha->json('next.name')], 'Two of one title are told apart by when each was made, and a neighbor is named by its title.');
        $this->assertSame($made[4]->public_id, $this->neighborsOf($made[3], '', $viewer)->json('next.id'));
    }

    #[Group('slow')]
    public function test_for_every_type_of_caller_each_documents_neighbors_are_the_rows_beside_it_on_every_page_of_the_list(): void
    {
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::PublicReading), 1000);
        $plan = $this->fixture->plan();
        $role = $this->role();
        $prefix = $this->prefix();
        $documents = [
            'everyone' => $this->made("{$prefix} A"),
            'members' => $this->made("{$prefix} B", new PeopleSetChoice(PeopleSetKey::GoodStanding)),
            'role' => $this->made("{$prefix} C", new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id)),
            'plan' => $this->made("{$prefix} D", new PeopleSetChoice(PeopleSetKey::OnPlan, $plan->public_id)),
            'retired' => $this->made("{$prefix} E", new PeopleSetChoice(PeopleSetKey::GoodStanding)),
            'everyoneToo' => $this->made("{$prefix} F"),
        ];
        $this->retired($documents['retired']);
        [$member, $asMember] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding($plan));
        [$holder, $asHolder] = $this->signedIn();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($holder, $role, null, ActedBy::system()));
        $forEveryone = ['everyone', 'everyoneToo'];
        $callers = [
            'nobody' => [[], $forEveryone],
            'nonMember' => [$this->signedIn()[1], $forEveryone],
            'member' => [$asMember, [...$forEveryone, 'members', 'plan']],
            'roleHolder' => [$asHolder, [...$forEveryone, 'role']],
            'viewAll' => [$this->signedIn([Permission::MessagesDocumentView])[1], array_keys($documents)],
            'keyViewAll' => [$this->key([Permission::MessagesDocumentView]), array_keys($documents)],
            'keyRead' => [$this->keyMadeAlone([Permission::MessagesDocumentMineView]), $forEveryone],
            'personalToken' => [$this->signedInWithPersonalToken(person: $member)[1], [...$forEveryone, 'members', 'plan']],
            'linkToken' => [$this->linkToken($member), $forEveryone],
            'lapsedAdmin' => [$this->lapsedAdmin(), $forEveryone],
        ];

        foreach ($callers as $who => [$headers, $given]) {
            $walked = $this->assertStepsAsListed('', $headers, $prefix, array_values($documents), $who);
            $ours = array_keys(array_filter($documents, static fn (Document $document): bool => in_array($document->public_id, $walked, true)));
            $this->assertEqualsCanonicalizing($given, $ours, "{$who} steps through the documents the list gives them.");
        }
    }

    public function test_each_filter_keeps_its_own_list_and_a_document_it_no_longer_keeps_holds_its_place_by_its_title(): void
    {
        [, $viewer] = $this->signedIn([Permission::MessagesDocumentView]);
        $prefix = $this->prefix();
        $made = [
            $this->made("{$prefix} A"),
            $this->made("{$prefix} B", inMenu: false),
            $this->agreement("{$prefix} C"),
            $this->made("{$prefix} D"),
            $this->made("{$prefix} E", inMenu: false),
        ];

        foreach (['inMenu=true', 'inMenu=false', 'signing=true', 'signing=false'] as $filter) {
            $this->assertStepsAsListed($filter, $viewer, $prefix, $made, $filter);
        }
        $outside = $this->neighborsOf($made[3], 'inMenu=false', $viewer)->assertStatus(200);
        $this->assertSame([$made[1]->public_id, $made[4]->public_id, false, null], [$outside->json('previous.id'), $outside->json('next.id'), $outside->json('inList'), $outside->json('place')]);
        $unsigned = $this->neighborsOf($made[2], 'signing=false', $viewer);
        $this->assertSame([$made[1]->public_id, $made[3]->public_id, false, null], [$unsigned->json('previous.id'), $unsigned->json('next.id'), $unsigned->json('inList'), $unsigned->json('place')]);
    }

    public function test_a_course_or_a_certification_keeps_its_own_order_and_a_document_it_does_not_carry_has_nothing_beside_it(): void
    {
        [, $viewer] = $this->signedIn([Permission::MessagesDocumentView]);
        $prefix = $this->prefix();
        [$a, $b, $c, $loose] = [$this->made("{$prefix} A"), $this->made("{$prefix} B"), $this->made("{$prefix} C"), $this->made("{$prefix} D")];
        $certification = $this->certificationIn(null);
        $this->carriedBy($certification, [$c, $a, $b]);
        $course = $this->course();
        $this->carriedByCourse($course, [$b, $c]);

        $byCertification = 'certificationId='.$certification->public_id;
        $this->assertSame([$c->public_id, $a->public_id, $b->public_id], $this->walkedWhole($byCertification, $viewer));
        $this->assertStepsAsListed($byCertification, $viewer, null, [$a, $b, $c], 'the certification');
        $middle = $this->neighborsOf($a, $byCertification, $viewer);
        $this->assertSame([$c->public_id, $b->public_id, 2, 3], [$middle->json('previous.id'), $middle->json('next.id'), $middle->json('place'), $middle->json('totalSize')]);
        $byCourse = 'courseId='.$course->public_id;
        $this->assertStepsAsListed($byCourse, $viewer, null, [$b, $c], 'the course');
        foreach ([[$loose, $byCertification], [$a, $byCourse], [$a, 'courseId='.$this->unknownId()->value], [$a, 'certificationId='.$this->unknownId()->value]] as [$document, $filter]) {
            $none = $this->neighborsOf($document, $filter, $viewer)->assertStatus(200);
            $this->assertSame([null, null, false, null, 0], [$none->json('previous'), $none->json('next'), $none->json('inList'), $none->json('place'), $none->json('totalSize')], $filter);
        }
    }

    public function test_a_caller_with_no_credential_steps_through_the_documents_for_everyone_alone(): void
    {
        $prefix = $this->prefix();
        $first = $this->made("{$prefix} A");
        $between = $this->made("{$prefix} B", new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $last = $this->made("{$prefix} C");

        $this->assertStepsAsListed('', [], $prefix, [$first, $between, $last]);

        $this->assertSame($last->public_id, $this->neighborsOf($first, '', [])->json('next.id'), 'A document for a set is never a neighbor.');
        $this->assertSame($this->listTotal('', []), $this->neighborsOf($first, '', [])->json('totalSize'), 'Nor is it counted.');
    }

    public function test_a_member_steps_through_the_documents_for_everyone_and_their_sets_and_never_a_retired_one(): void
    {
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $prefix = $this->prefix();
        $made = [$this->made("{$prefix} A"), $this->made("{$prefix} B", new PeopleSetChoice(PeopleSetKey::GoodStanding)), $this->made("{$prefix} C", new PeopleSetChoice(PeopleSetKey::GoodStanding)), $this->made("{$prefix} D")];
        $this->retired($made[2]);

        $this->assertStepsAsListed('', $member, $prefix, $made);

        $this->assertSame($made[3]->public_id, $this->neighborsOf($made[1], '', $member)->json('next.id'));
    }

    public function test_a_caller_who_reads_every_document_steps_through_retired_ones_and_every_set(): void
    {
        [, $viewer] = $this->signedIn([Permission::MessagesDocumentView]);
        $prefix = $this->prefix();
        $made = [$this->made("{$prefix} A"), $this->made("{$prefix} B", new PeopleSetChoice(PeopleSetKey::RoleHolders, $this->role()->public_id)), $this->made("{$prefix} C"), $this->made("{$prefix} D")];
        $this->retired($made[2]);

        $this->assertStepsAsListed('', $viewer, $prefix, $made);

        $retired = $this->neighborsOf($made[2], '', $viewer);
        $this->assertSame([$made[1]->public_id, $made[3]->public_id, true], [$retired->json('previous.id'), $retired->json('next.id'), $retired->json('inList')]);
    }

    public function test_the_documents_path_is_refused_as_reading_it_is_and_counted_the_same(): void
    {
        [$member, $asMember] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $retired = $this->made($this->prefix().' Retired');
        $this->retired($retired);
        $role = $this->role();
        $forRole = $this->made($this->prefix().' Role', new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id));
        $forMembers = $this->made($this->prefix().' Members', new PeopleSetChoice(PeopleSetKey::GoodStanding));

        foreach ([[$retired, 'permissionMissing'], [$forRole, 'audienceExcludes']] as [$document, $code]) {
            $before = $this->refusalsCounted();
            $read = $this->callOperation('GET', self::pathOf($document), headers: $asMember)->assertStatus(403)->assertJsonPath('error.code', $code);
            $counted = $this->refusalsCounted() - $before;
            $placed = $this->neighborsOf($document, '', $asMember)->assertStatus(403);

            $this->assertSame($read->json('error'), $placed->json('error'), "{$code}: refused as reading it is.");
            $this->assertSame(['error'], array_keys((array) $placed->json()));
            $this->assertSame($counted, $this->refusalsCounted() - $before - $counted, "{$code}: counted as reading it counts it.");
        }
        $this->neighborsOf($retired, '', $asMember)->assertJsonPath('error.permission', 'messages.document.view');
        $this->neighborsOf($forRole, '', $asMember)->assertJsonPath('error.audience.set', 'roleHolders');
        $this->neighborsOf($forMembers, '', $this->linkToken($member))->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }

    public function test_a_steward_reads_the_place_of_a_document_they_write_outside_their_list(): void
    {
        $area = $this->newArea();
        $certification = $this->certificationIn($area);
        $prefix = $this->prefix();
        $before = $this->made("{$prefix} A");
        $written = $this->procedure(self::holdersOf($certification), title: "{$prefix} B");
        $after = $this->made("{$prefix} C");
        $this->carriedBy($certification, [$written]);
        [, $steward] = $this->stewardOf(HoldingLimitType::Area, $area->public_id);

        $placed = $this->neighborsOf($written, '', $steward);
        $this->assertSame(200, $placed->getStatusCode(), (string) $placed->getContent());

        $this->assertSame([$before->public_id, $after->public_id, false, null], [$placed->json('previous.id'), $placed->json('next.id'), $placed->json('inList'), $placed->json('place')]);
        $this->assertSame($this->listTotal('', $steward), $placed->json('totalSize'));
    }

    public function test_a_personal_token_steps_as_its_person_and_a_key_by_its_permissions(): void
    {
        [$member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $prefix = $this->prefix();
        $made = [$this->made("{$prefix} A"), $this->made("{$prefix} B", new PeopleSetChoice(PeopleSetKey::GoodStanding)), $this->made("{$prefix} C")];
        $this->retired($made[2]);
        $token = $this->signedInWithPersonalToken(person: $member)[1];
        $key = $this->key([Permission::MessagesDocumentView]);

        $this->assertSame([$made[0]->public_id, $made[1]->public_id], array_values(array_intersect($this->assertStepsAsListed('', $token, $prefix, $made), $this->idsOf($made))));
        $this->assertSame($this->idsOf($made), array_values(array_intersect($this->assertStepsAsListed('', $key, $prefix, $made), $this->idsOf($made))));
    }

    public function test_a_caller_whose_powers_are_not_live_is_given_what_the_list_gives_them_then(): void
    {
        $lapsed = $this->lapsedAdmin();
        $prefix = $this->prefix();
        $made = [$this->made("{$prefix} A"), $this->made("{$prefix} B", new PeopleSetChoice(PeopleSetKey::GoodStanding)), $this->made("{$prefix} C")];

        $this->assertStepsAsListed('', $lapsed, $prefix, $made);

        $this->assertSame($made[2]->public_id, $this->neighborsOf($made[0], '', $lapsed)->json('next.id'));
    }

    public function test_an_unknown_document_is_not_found_a_field_the_list_does_not_filter_by_is_refused_and_no_credential_is_needed(): void
    {
        $document = $this->made($this->prefix().' Kept');
        $path = '/api/v1/documents/'.$document->public_id.'/neighbors';

        $this->callOperation('GET', $path)->assertStatus(200)->assertJsonPath('inList', true);
        $unknown = $this->unknownId()->value;
        $this->assertSame($this->callOperation('GET', '/api/v1/documents/'.$unknown)->assertStatus(404)->json('error'), $this->callOperation('GET', '/api/v1/documents/'.$unknown.'/neighbors')->assertStatus(404)->assertJsonPath('error.code', 'notFound')->json('error'), 'An unknown id is answered as reading it answers it.');
        foreach (['cursor' => 'abc', 'limit' => '2', 'sort' => 'title'] as $field => $value) {
            $this->callOperation('GET', "{$path}?{$field}={$value}")->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
    }

    /**
     * Walk a list from its start and hold each of some documents the walk passes to its place: the rows on either
     * side of it, its place and the list's total. The walk stops once it has passed the documents' titles.
     *
     * @param  string  $filter  The list's query, without a page.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  ?string  $prefix  The start of the documents' titles; null where the list is kept to a record and walked whole.
     * @param  list<Document>  $documents  The documents.
     * @param  string  $case  The case, for a failure.
     * @return list<string> The ids the walk passed, in order.
     */
    private function assertStepsAsListed(string $filter, array $headers, ?string $prefix, array $documents, string $case = ''): array
    {
        $walked = $prefix === null ? $this->walkedWhole($filter, $headers) : $this->walkedPast($filter, $headers, $prefix);
        $total = $this->listTotal($filter, $headers);
        foreach ($documents as $document) {
            $place = array_search($document->public_id, $walked, true);
            if ($place === false) {
                continue;
            }
            $placed = $this->neighborsOf($document, $filter, $headers)->assertStatus(200);
            $this->assertSame($walked[$place - 1] ?? null, $placed->json('previous.id'), "{$case}: before {$document->public_id}.");
            $this->assertSame($walked[$place + 1] ?? null, $placed->json('next.id'), "{$case}: after {$document->public_id}.");
            $this->assertSame([$place + 1, $total, true, false], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList'), $placed->json('totalSizeIsMore')], "{$case}: the place of {$document->public_id}.");
            $this->assertStringContainsString('no-store', (string) $placed->headers->get('Cache-Control'));
        }

        return $walked;
    }

    /**
     * The ids a list answers a caller, two to a page from its start, until a page passes the titles that start so.
     *
     * @param  string  $filter  The list's query, without a page.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  string  $prefix  The start of the titles.
     * @return list<string>
     */
    private function walkedPast(string $filter, array $headers, string $prefix): array
    {
        $ids = [];
        $cursor = null;
        $entered = false;
        do {
            $page = $this->callOperation('GET', $this->listPath($filter, 2, $cursor), headers: $headers)->assertStatus(200);
            $passed = false;
            foreach ((array) $page->json('items') as $item) {
                $item = (array) $item;
                $ids[] = (string) $item['id'];
                $ours = str_starts_with((string) $item['title'], $prefix);
                $passed = $passed || ($entered && ! $ours);
                $entered = $entered || $ours;
            }
            $next = $page->json('nextCursor');
            $cursor = is_string($next) && ! $passed ? $next : null;
        } while ($cursor !== null);

        return $ids;
    }

    /**
     * Every id a list answers a caller, two to a page.
     *
     * @param  string  $filter  The list's query, without a page.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return list<string>
     */
    private function walkedWhole(string $filter, array $headers): array
    {
        $ids = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $this->listPath($filter, 2, $cursor), headers: $headers)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                $ids[] = (string) ((array) $item)['id'];
            }
            $next = $page->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);

        return $ids;
    }

    /**
     * The total the list counts for a caller.
     *
     * @param  string  $filter  The list's query, without a page.
     * @param  array<string, string>  $headers  The caller's headers.
     */
    private function listTotal(string $filter, array $headers): int
    {
        return (int) $this->callOperation('GET', $this->listPath($filter, 1, null).'&returnTotalSize=true', headers: $headers)->assertStatus(200)->json('totalSize');
    }

    /**
     * The list's path with a filter and a page.
     *
     * @param  string  $filter  The list's query.
     * @param  int  $limit  The size of a page.
     * @param  ?string  $cursor  The cursor of the page; null for the first.
     */
    private function listPath(string $filter, int $limit, ?string $cursor): string
    {
        return '/api/v1/documents?'.($filter === '' ? '' : $filter.'&').'limit='.$limit.($cursor === null ? '' : '&cursor='.urlencode($cursor));
    }

    /**
     * A document's place, read with a filter.
     *
     * @param  Document  $document  The document.
     * @param  string  $filter  The list's query.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    private function neighborsOf(Document $document, string $filter, array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/documents/'.$document->public_id.'/neighbors'.($filter === '' ? '' : '?'.$filter), headers: $headers);
    }

    /**
     * The start of this test's titles: it sorts first, and is the test's own.
     */
    private function prefix(): string
    {
        return self::FIRST.' '.bin2hex(random_bytes(4));
    }

    /**
     * A document of a title, made by the system.
     *
     * @param  string  $title  Its title.
     * @param  ?PeopleSetChoice  $audience  Who it is for; null for everyone.
     * @param  bool  $inMenu  Whether it is listed in the menu.
     */
    private function made(string $title, ?PeopleSetChoice $audience = null, bool $inMenu = true): Document
    {
        $made = $this->app->make(DocumentBook::class)->create(new DocumentWriting($title, "Text.\n"), $audience, $inMenu, ActedBy::system());
        $this->assertInstanceOf(Document::class, $made);

        return $made;
    }

    /**
     * A document of a title that must be signed.
     *
     * @param  string  $title  Its title.
     */
    private function agreement(string $title): Document
    {
        $signed = $this->app->make(DocumentBook::class)->setSigning($this->made($title), false, null, null);
        $this->assertInstanceOf(Document::class, $signed);

        return $signed;
    }

    /**
     * Retire a document.
     *
     * @param  Document  $document  The document.
     */
    private function retired(Document $document): void
    {
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(DocumentBook::class)->retire($document, ActedBy::system(), null));
    }

    /**
     * The public ids of some documents.
     *
     * @param  list<Document>  $documents  The documents.
     * @return list<string>
     */
    private function idsOf(array $documents): array
    {
        return array_map(static fn (Document $document): string => $document->public_id, $documents);
    }

    /**
     * An integration key given some permissions by the key part itself, for a permission no admin's role holds
     * for every record and so cannot hand on through the operation.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function keyMadeAlone(array $permissions): array
    {
        $made = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Key '.$this->ids->next()->value, $permissions, null, null, $this->ids->next()));

        return ['MH-Integration-Key' => $made->text->text()];
    }

    /**
     * The headers of a single-purpose link's token, a token that carries no roles, whose person is a member.
     *
     * @param  Person  $person  The person the link names.
     * @return array<string, string>
     */
    private function linkToken(Person $person): array
    {
        $this->app->instance(LinkSubjects::class, new LinkSubjects);
        $this->app->instance(SinglePurposeLinkTypes::class, new SinglePurposeLinkTypes);
        $this->app->forgetInstance(SinglePurposeLinkService::class);
        $this->app->forgetInstance(SinglePurposeLinks::class);
        $this->app->make(LinkSubjects::class)->add(SinglePurposeLinkSubject::RecoveryCase, static fn (string $id): ?LinkSubject => $id === $person->public_id ? new LinkSubject($person, $person) : null);
        $this->app->make(SinglePurposeLinkTypes::class)->own(SinglePurposeLinkType::PayOverdue, static fn (string $id): bool => true);
        $secret = $this->app->make(SinglePurposeLinks::class)->issue(SinglePurposeLinkType::PayOverdue, $person->public_id);
        $this->assertIsString($secret);

        return ['Authorization' => 'Bearer '.$this->callOperation('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(201)->json('token')];
    }

    /**
     * An admin whose role reads every document, signed in with no second factor proven, so the role's powers are
     * not live.
     *
     * @return array<string, string>
     */
    private function lapsedAdmin(): array
    {
        $made = $this->callers->signedIn(null, null, false);
        $this->give($made['person'], [Permission::MessagesDocumentView]);

        return $made['headers'];
    }

    /**
     * Every refusal for a missing permission counted so far (SEC-28).
     */
    private function refusalsCounted(): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->sum('count');
    }
}
