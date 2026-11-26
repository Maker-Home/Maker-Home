<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Contracts\People\PersonMerger;
use App\Contracts\SignIn\SinglePurposeLinks;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TokenScope;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\Documents\Document;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Models\Permissions\RoleGrant;
use App\Services\Documents\DocumentBook;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\People\SuspensionService;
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
 * Who may read a document (docs/design.md CNT-1, CNT-2, CNT-3, API-18, API-25): the one list, the one read and
 * the one read of a file, each asked of every caller against every audience. A document for everyone is read by
 * every caller. A document for members, a role or a plan is read by the people in the set and by a caller who
 * reads every document; a personal token is refused that its scope excludes it, and anyone else, a caller with
 * no credential and a key included, that it is for the set, with nothing of the document in the answer. A
 * retired document is read by a caller who reads every document alone, anyone else being refused it, and its
 * file by nobody. Whether an
 * audience can still be chosen is given only to a caller who reads every document, and the caller may change
 * a document where they manage documents and it is not retired. The list keeps to the menu as its filter
 * asks, is by title and then by when each was made across its cursor, and costs the same however many
 * documents it holds; the read costs the same however many files a document holds.
 *
 * Its tests of every caller against every document take seconds, so they are in the group slow, which the
 * default run leaves out and a landing runs: `mh test phpunit integration --group slow`.
 */
final class DocumentReadersTest extends DocumentsTestCase
{
    /**
     * The start of the titles of this test's own documents, which are in the menu: it sorts before any title of a
     * document in the menu that the other tests leave in the shared database, so a list of those from its start
     * reaches this test's documents first and asks of no other.
     */
    private const string FIRST = '00000000000000000000000000000000';

    /** The statements one call of the list costs a caller who reads every document, likewise. */
    private const int LIST_STATEMENTS_FOR_EVERY = 18;

    /** The statements one read of a document costs a caller who reads every document, whatever its files number, with the two that read what carries it. */
    private const int READ_STATEMENTS = 22;

    /** What each caller is answered for each document: read, refused for the audience or the scope, not found, or its credential refused. */
    private const array TABLE = [
        'nobody' => ['everyone' => 'read', 'members' => 'audience', 'role' => 'audience', 'plan' => 'audience', 'retired' => 'refused'],
        'nonMember' => ['everyone' => 'read', 'members' => 'audience', 'role' => 'audience', 'plan' => 'audience', 'retired' => 'refused'],
        'member' => ['everyone' => 'read', 'members' => 'read', 'role' => 'audience', 'plan' => 'read', 'retired' => 'refused'],
        'roleHolder' => ['everyone' => 'read', 'members' => 'audience', 'role' => 'read', 'plan' => 'audience', 'retired' => 'refused'],
        'viewAll' => ['everyone' => 'read', 'members' => 'read', 'role' => 'read', 'plan' => 'read', 'retired' => 'read'],
        'manage' => ['everyone' => 'read', 'members' => 'read', 'role' => 'read', 'plan' => 'read', 'retired' => 'read'],
        'keyViewAll' => ['everyone' => 'read', 'members' => 'read', 'role' => 'read', 'plan' => 'read', 'retired' => 'read'],
        'keyManage' => ['everyone' => 'read', 'members' => 'read', 'role' => 'read', 'plan' => 'read', 'retired' => 'read'],
        'keyRead' => ['everyone' => 'read', 'members' => 'audience', 'role' => 'audience', 'plan' => 'audience', 'retired' => 'refused'],
        // A personal token reads as its person does: the member's, here.
        'personalToken' => ['everyone' => 'read', 'members' => 'read', 'role' => 'audience', 'plan' => 'read', 'retired' => 'refused'],
        'linkToken' => ['everyone' => 'read', 'members' => 'scope', 'role' => 'scope', 'plan' => 'scope', 'retired' => 'refused'],
        'lapsedAdmin' => ['everyone' => 'read', 'members' => 'audience', 'role' => 'audience', 'plan' => 'audience', 'retired' => 'refused'],
        // A suspended person's token no longer works at all, and says nothing of any document.
        'suspended' => ['everyone' => 'credential', 'members' => 'credential', 'role' => 'credential', 'plan' => 'credential', 'retired' => 'credential'],
        // A member merged into another person is that person now, who holds the membership the merge moved.
        'merged' => ['everyone' => 'read', 'members' => 'read', 'role' => 'audience', 'plan' => 'read', 'retired' => 'refused'],
    ];

    /** The callers who read every document, and so are told whether an audience is in use: managing documents reads every one, by a role's levels and for a key alike. */
    private const array READ_EVERY = ['viewAll', 'manage', 'keyViewAll', 'keyManage'];

    /** The callers who manage documents, and so may change one that is not retired. */
    private const array MANAGE = ['manage', 'keyManage'];

    #[Group('slow')]
    public function test_the_read_answers_each_caller_each_document_as_who_may_read_says(): void
    {
        // The test makes more refusals from one caller than the failure limit allows.
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::Admin), 1000);
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::PublicReading), 1000);
        [$documents, $callers] = $this->world();

        foreach (self::TABLE as $who => $row) {
            foreach ($row as $what => $cell) {
                $response = $this->callOperation('GET', '/api/v1/documents/'.$documents[$what]->public_id, headers: $callers[$who]);
                $this->assertAnswered($response, $cell, $who, $what, $documents[$what]);
                if ($cell === 'read') {
                    $response->assertJsonPath('id', $documents[$what]->public_id)->assertJsonStructure(['body', 'files']);
                }
            }
        }
    }

    #[Group('slow')]
    public function test_the_read_of_a_file_answers_each_caller_as_its_document_does_and_a_retired_ones_file_is_not_found(): void
    {
        // The test makes more refusals from one caller than the failure limit allows.
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::Admin), 1000);
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::PublicReading), 1000);
        [$documents, $callers, $files] = $this->world();

        foreach (self::TABLE as $who => $row) {
            foreach ($row as $what => $cell) {
                $response = $this->callOperation('GET', '/api/v1/documents/'.$documents[$what]->public_id.'/files/'.$files[$what], headers: $callers[$who]);
                // A retired document holds no file: one who reads it is told there is none, anyone else is refused it.
                $expected = $what === 'retired' && $cell === 'read' ? 'notFound' : $cell;
                $this->assertRefusedOrGiven($response, $expected, "{$who} fetching the file of {$what}", $documents[$what]);
                if ($expected === 'read') {
                    $this->assertSame('attachment; filename=plan.png', $response->headers->get('Content-Disposition'));
                    $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
                }
            }
        }
    }

    #[Group('slow')]
    public function test_the_list_holds_for_each_caller_the_documents_they_may_read_each_cut_as_the_read_cuts_it(): void
    {
        [$documents, $callers] = $this->world();

        foreach (self::TABLE as $who => $row) {
            if (in_array('credential', $row, true)) {
                $this->callOperation('GET', '/api/v1/documents', headers: $callers[$who])->assertStatus(401)->assertJsonPath('error.code', 'noCredential');

                continue;
            }
            $listed = $this->listed('/api/v1/documents', $callers[$who], array_map(static fn (Document $document): string => $document->public_id, $documents));
            $expected = array_keys(array_filter($row, static fn (string $cell): bool => $cell === 'read'));
            $this->assertEqualsCanonicalizing($expected, array_keys($listed), "{$who} is listed what they may read.");
            foreach ($listed as $what => $item) {
                $this->assertArrayNotHasKey('body', $item, 'A row leaves the body out.');
                $this->assertArrayNotHasKey('files', $item, 'A row leaves the files out.');
                $this->assertCut($item, $who, $what);
            }
        }
    }

    public function test_the_menu_filter_keeps_exactly_what_it_says_and_a_retired_document_is_listed_nowhere(): void
    {
        [, $viewer] = $this->signedIn([Permission::MessagesDocumentView, Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $listed = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $unlisted = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $retired = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $this->callOperation('PATCH', '/api/v1/documents/'.$unlisted->public_id, ['inMenu' => false], $this->withTagOf('/api/v1/documents/'.$unlisted->public_id, $viewer))->assertStatus(200);
        $this->callOperation('DELETE', '/api/v1/documents/'.$retired->public_id, headers: $this->withTagOf('/api/v1/documents/'.$retired->public_id, $viewer))->assertStatus(200)->assertJsonPath('inMenu', false);
        $ours = ['listed' => $listed->public_id, 'unlisted' => $unlisted->public_id, 'retired' => $retired->public_id];

        $this->assertSame(['listed'], array_keys($this->listed('/api/v1/documents?inMenu=true', $viewer, $ours)));
        $this->assertEqualsCanonicalizing(['unlisted', 'retired'], array_keys($this->listed('/api/v1/documents?inMenu=false', $viewer, $ours)));
        $this->assertEqualsCanonicalizing(['listed', 'unlisted', 'retired'], array_keys($this->listed('/api/v1/documents', $viewer, $ours)));
        $this->assertSame(['listed'], array_keys($this->listed('/api/v1/documents?inMenu=true', $member, $ours)));
        $this->assertSame(['unlisted'], array_keys($this->listed('/api/v1/documents?inMenu=false', $member, $ours)));
        $this->assertFalse($this->listed('/api/v1/documents?inMenu=false', $viewer, $ours)['retired']['inMenu']);
        $this->callOperation('GET', '/api/v1/documents?inMenu=sometimes', headers: $viewer)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['inMenu']]]);
    }

    public function test_the_list_is_by_title_then_by_when_each_was_made_across_its_cursor(): void
    {
        [, $viewer] = $this->signedIn([Permission::MessagesDocumentView]);
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $tag = bin2hex(random_bytes(4));
        $made = [];
        foreach ([['Mu', null], ['Alpha', PeopleSetKey::GoodStanding], ['Zeta', null], ['Alpha', null], ['Beta', PeopleSetKey::GoodStanding], ['Alpha', PeopleSetKey::GoodStanding]] as [$word, $set]) {
            $made[] = $this->made(self::FIRST." {$tag} {$word}", $set === null ? null : new PeopleSetChoice($set))->public_id;
        }
        $ours = array_flip($made);
        // By title, the three of one title in the order they were made.
        $expected = array_map(static fn (int $index): string => $made[$index], [1, 3, 5, 4, 0, 2]);

        foreach ([$viewer, $member] as $caller) {
            $this->assertSame($expected, array_map(strval(...), array_keys($this->listedInOrder($caller, $ours))));
        }
    }

    public function test_every_page_but_the_last_is_full_and_a_document_for_a_set_the_caller_is_not_in_is_on_no_page(): void
    {
        [, $nonmember] = $this->signedIn([]);
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $tag = bin2hex(random_bytes(4));
        $forEveryone = [];
        $forMembers = [];
        foreach ([null, PeopleSetKey::GoodStanding, PeopleSetKey::GoodStanding, null, PeopleSetKey::GoodStanding, null, PeopleSetKey::GoodStanding] as $set) {
            $made = $this->made(self::FIRST." {$tag} ".$this->ids->next()->value, $set === null ? null : new PeopleSetChoice($set))->public_id;
            $set === null ? $forEveryone[] = $made : $forMembers[] = $made;
        }

        $toNonmember = array_column($this->walkFull('/api/v1/documents?inMenu=true', $nonmember, 2), 'id');
        $this->assertSame([], array_values(array_intersect($forMembers, $toNonmember)), 'A document for members is on no page of a nonmember.');
        $this->assertEqualsCanonicalizing($forEveryone, array_values(array_intersect($toNonmember, $forEveryone)));
        $toMember = array_column($this->walkFull('/api/v1/documents?inMenu=true', $member, 2), 'id');
        $this->assertEqualsCanonicalizing([...$forEveryone, ...$forMembers], array_values(array_intersect($toMember, [...$forEveryone, ...$forMembers])));
        $this->assertSame($toNonmember, array_column($this->walkedWithTotal('/api/v1/documents?inMenu=true', $nonmember, 2), 'id'), 'A document for a set the caller is not in is not counted.');
        $this->assertSame($toMember, array_column($this->walkedWithTotal('/api/v1/documents?inMenu=true', $member, 2), 'id'));
    }

    public function test_the_list_costs_the_same_for_three_documents_as_for_thirty_and_the_read_the_same_for_one_file_as_for_five(): void
    {
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        [, $viewer] = $this->signedIn([Permission::MessagesDocumentView, Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $tag = bin2hex(random_bytes(4));
        $make = function (int $count) use ($tag): void {
            for ($made = 0; $made < $count; $made++) {
                // Titled to come first, so a page of as many as there are holds these alone.
                $this->made(self::FIRST." {$tag} ".$this->ids->next()->value, $made % 2 === 0 ? null : new PeopleSetChoice(PeopleSetKey::GoodStanding));
            }
        };
        $make(3);
        // A first call of each caller warms what every later call has.
        $this->listCall($member, 3);
        $this->listCall($viewer, 3);
        $fewForMember = $this->statementsOf(fn (): TestResponse => $this->listCall($member, 3));
        $fewForEvery = $this->statementsOf(fn (): TestResponse => $this->listCall($viewer, 3));
        $make(27);
        $manyForMember = $this->statementsOf(fn (): TestResponse => $this->listCall($member, 30));
        $manyForEvery = $this->statementsOf(fn (): TestResponse => $this->listCall($viewer, 30));

        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $this->documents->file($document, 'one.png');
        $path = '/api/v1/documents/'.$document->public_id;
        $this->callOperation('GET', $path, headers: $viewer)->assertStatus(200);
        $oneFile = $this->statementsOf(fn (): TestResponse => $this->callOperation('GET', $path, headers: $viewer)->assertStatus(200)->assertJsonCount(1, 'files'));
        foreach (['two.png', 'three.png', 'four.png', 'five.png'] as $name) {
            $this->documents->file($document, $name);
        }
        $fiveFiles = $this->statementsOf(fn (): TestResponse => $this->callOperation('GET', $path, headers: $viewer)->assertStatus(200)->assertJsonCount(5, 'files'));

        $this->assertSame($fewForMember, $manyForMember, 'A member\'s list asks every document for a set before its page, once for each audience, so it costs what the audiences on record cost, whatever the documents number.');
        $this->assertSame([self::LIST_STATEMENTS_FOR_EVERY, self::LIST_STATEMENTS_FOR_EVERY], [$fewForEvery, $manyForEvery], 'The list of every document.');
        $this->assertSame([self::READ_STATEMENTS, self::READ_STATEMENTS], [$oneFile, $fiveFiles], 'The read.');
    }

    public function test_a_field_only_a_permission_shows_is_given_to_a_personal_token_only_where_its_person_gave_it_that_area(): void
    {
        [$person] = $this->signedIn([Permission::MessagesDocumentView]);
        $document = $this->documents->document(null, 'For everyone.');
        $path = '/api/v1/documents/'.$document->public_id;
        $whole = $this->callers->withPersonalToken($person)['headers'];
        $withMessages = $this->callers->withPersonalToken($person, [TokenScope::MessagesRead, TokenScope::RolePowers])['headers'];
        $withEvents = $this->callers->withPersonalToken($person, [TokenScope::EventsRead, TokenScope::RolePowers])['headers'];

        $this->callOperation('GET', $path, headers: $whole)->assertStatus(200)->assertJsonPath('audienceInUse', true);
        $this->callOperation('GET', $path, headers: $withMessages)->assertStatus(200)->assertJsonPath('audienceInUse', true);
        $this->assertArrayNotHasKey('audienceInUse', (array) $this->callOperation('GET', $path, headers: $withEvents)->assertStatus(200)->json(), 'A token narrowed to another area is not shown it.');
    }

    public function test_a_signed_in_callers_answers_and_a_sets_files_are_not_stored_along_the_way(): void
    {
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        [$file] = $this->documents->file($document);
        $path = '/api/v1/documents/'.$document->public_id;

        foreach ([$path, $path.'/files/'.$file->public_id, '/api/v1/documents'] as $uri) {
            $response = $this->callOperation('GET', $uri, headers: $member)->assertStatus(200);
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), $uri);
        }
    }

    /**
     * The documents of every audience, each with a file put before any was retired, and a caller of each type.
     *
     * @return array{0: array<string, Document>, 1: array<string, array<string, string>>, 2: array<string, string>} The documents and the callers by name, and each document's file id.
     */
    private function world(): array
    {
        $plan = $this->fixture->plan();
        $role = $this->role();
        $documents = [
            'everyone' => $this->documents->document(null, 'For everyone.'),
            'members' => $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding), 'For members.'),
            'role' => $this->documents->document(new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id), 'For a role.'),
            'plan' => $this->documents->document(new PeopleSetChoice(PeopleSetKey::OnPlan, $plan->public_id), 'For a plan.'),
            'retired' => $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding), 'Retired.'),
        ];
        $files = [];
        foreach ($documents as $what => $document) {
            $files[$what] = $this->documents->file($document, 'plan.png')[0]->public_id;
        }
        $this->app->make(DocumentBook::class)->retire($documents['retired'], ActedBy::system(), null);
        $documents['retired']->refresh();

        [$member, $asMember] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding($plan));
        [$holder, $asHolder] = $this->signedIn();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($holder, $role, null, ActedBy::system()));
        $callers = [
            'nobody' => [],
            'nonMember' => $this->signedIn()[1],
            'member' => $asMember,
            'roleHolder' => $asHolder,
            'viewAll' => $this->signedIn([Permission::MessagesDocumentView])[1],
            'manage' => $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate])[1],
            'keyViewAll' => $this->key([Permission::MessagesDocumentView]),
            'keyManage' => $this->key([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]),
            'keyRead' => $this->keyMadeAlone([Permission::MessagesDocumentMineView]),
            'personalToken' => $this->signedInWithPersonalToken(person: $member)[1],
            'linkToken' => $this->linkToken($member),
            'lapsedAdmin' => $this->lapsedAdmin(),
            'suspended' => $this->suspended($plan),
            'merged' => $this->merged($plan),
        ];

        return [$documents, $callers, $files];
    }

    /**
     * The headers of a single-purpose link's token whose person is a member: a link's subject stands in for the
     * person, as the recovery part's own case would.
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
     * An integration key given some permissions by the key part itself, for a permission no admin's role holds for
     * every record and so cannot hand on through the operation.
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
     * A member of a plan, signed in, then suspended.
     *
     * @param  Plan  $plan  Their plan.
     * @return array<string, string>
     */
    private function suspended(Plan $plan): array
    {
        [$person, $headers] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding($plan));
        $this->assertInstanceOf(Suspension::class, $this->app->make(SuspensionService::class)->suspend($person, 'Held for review.', ActedBy::person($this->people->person())));

        return $headers;
    }

    /**
     * A member of a plan, signed in, then merged into a person with no membership, whom the merge gives theirs.
     *
     * @param  Plan  $plan  Their plan.
     * @return array<string, string>
     */
    private function merged(Plan $plan): array
    {
        [$person, $headers] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding($plan));
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($this->people->person(), $person));

        return $headers;
    }

    /**
     * Hold a read's answer to its cell: the document cut for the caller, or the refusal, which says nothing of
     * the document but, for its audience, the set it is for.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @param  string  $cell  What the caller is to be answered.
     * @param  string  $who  The caller.
     * @param  string  $what  The document.
     * @param  Document  $document  The document.
     */
    private function assertAnswered(TestResponse $response, string $cell, string $who, string $what, Document $document): void
    {
        $this->assertRefusedOrGiven($response, $cell, "{$who} reading {$what}", $document);
        if ($cell === 'read') {
            $this->assertCut((array) $response->json(), $who, $what);
        }
    }

    /**
     * Hold an answer to what it is to be: given, or refused with the cell's code and nothing of the document.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @param  string  $cell  What it is to be.
     * @param  string  $case  The case, for the failure.
     * @param  Document  $document  The document.
     */
    private function assertRefusedOrGiven(TestResponse $response, string $cell, string $case, Document $document): void
    {
        [$status, $code] = match ($cell) {
            'read' => [200, null],
            'audience' => [403, 'audienceExcludes'],
            'scope' => [403, 'scopeExcludes'],
            'credential' => [401, 'noCredential'],
            'refused' => [403, 'permissionMissing'],
            default => [404, 'notFound'],
        };
        $this->assertSame($status, $response->getStatusCode(), $case.': '.$response->getContent());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), $case);
        if ($code === null) {
            return;
        }
        $this->assertSame($code, $response->json('error.code'), $case);
        $this->assertSame(['error'], array_keys((array) $response->json()), $case);
        $content = (string) $response->getContent();
        $this->assertStringNotContainsString($this->current($document)->title, $content, $case.': the title is not told.');
        $this->assertStringNotContainsString($this->current($document)->body, $content, $case.': the text is not told.');
        if ($code === 'audienceExcludes') {
            $this->assertSame($document->audience_set, $response->json('error.audience.set'), $case.': the set is named.');
        } else {
            $this->assertNull($response->json('error.audience'), $case.': no set is named.');
        }
    }

    /**
     * Hold a document as it is answered to a caller to what that caller is given of it.
     *
     * @param  array<array-key, mixed>  $item  The document as answered.
     * @param  string  $who  The caller.
     * @param  string  $what  The document.
     */
    private function assertCut(array $item, string $who, string $what): void
    {
        if (in_array($who, self::READ_EVERY, true)) {
            $this->assertTrue($item['audienceInUse'] ?? null, "{$who} on {$what}: told the audience is in use.");
        } else {
            $this->assertArrayNotHasKey('audienceInUse', $item, "{$who} on {$what}: not told whether the audience is in use.");
        }
        $this->assertSame(in_array($who, self::MANAGE, true) && $what !== 'retired', ((array) $item['yours'])['mayChange'], "{$who} on {$what}: whether they may change it.");
    }

    /**
     * The documents of some that a list answers a caller, following its cursor, by what they are.
     *
     * @param  string  $path  The list's path, with any filter.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  array<string, string>  $ours  The documents' ids, by what they are.
     * @return array<string, array<array-key, mixed>> Each of them the list holds, as it holds it.
     */
    private function listed(string $path, array $headers, array $ours): array
    {
        $byId = array_flip($ours);
        $found = [];
        foreach ($this->walk($path, $headers, 200) as $item) {
            $id = (string) $item['id'];
            if (isset($byId[$id])) {
                $found[$byId[$id]] = $item;
            }
        }

        return $found;
    }

    /**
     * The documents of some that the list of the documents in the menu answers a caller, two to a page, in the
     * order it answers them, following its cursor from the start until each of them is found or the list ends.
     * They are titled to come first, so the calls are as many as they need, whatever else the database holds.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  array<string, int>  $ours  The documents, by id.
     * @return array<string, true> In the list's order, by id.
     */
    private function listedInOrder(array $headers, array $ours): array
    {
        $found = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/documents?inMenu=true&limit=2'.($cursor === null ? '' : '&cursor='.$cursor), headers: $headers)->assertStatus(200);
            foreach ((array) $response->json('items') as $item) {
                $id = (string) ((array) $item)['id'];
                if (isset($ours[$id])) {
                    $found[$id] = true;
                }
            }
            $next = $response->json('nextCursor');
            $cursor = is_string($next) && count($found) < count($ours) ? $next : null;
        } while ($cursor !== null);

        return $found;
    }

    /**
     * Every item a list answers, following its cursor.
     *
     * @param  string  $path  The list's path, with any filter.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  int  $limit  The size of a page.
     * @return list<array<array-key, mixed>>
     */
    private function walk(string $path, array $headers, int $limit): array
    {
        $items = [];
        $cursor = null;
        do {
            $separator = str_contains($path, '?') ? '&' : '?';
            $response = $this->callOperation('GET', $path.$separator.'limit='.$limit.($cursor === null ? '' : '&cursor='.$cursor), headers: $headers)->assertStatus(200);
            foreach ((array) $response->json('items') as $item) {
                $items[] = (array) $item;
            }
            $next = $response->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);

        return $items;
    }

    /**
     * Every item a list answers, following its cursor, each page but the last holding a whole page.
     *
     * @param  string  $path  The list's path, with any filter.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  int  $limit  The size of a page.
     * @return list<array<array-key, mixed>>
     */
    private function walkFull(string $path, array $headers, int $limit): array
    {
        $items = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', $path.'&limit='.$limit.($cursor === null ? '' : '&cursor='.$cursor), headers: $headers)->assertStatus(200);
            $page = (array) $response->json('items');
            $next = $response->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
            if ($cursor !== null) {
                $this->assertCount($limit, $page, 'A page that is not the last is full.');
            }
            foreach ($page as $item) {
                $items[] = (array) $item;
            }
        } while ($cursor !== null);

        return $items;
    }

    /**
     * A document with a title of the test's own.
     *
     * @param  string  $title  Its title.
     * @param  ?PeopleSetChoice  $audience  Who it is for; null for everyone.
     */
    private function made(string $title, ?PeopleSetChoice $audience): Document
    {
        $made = $this->app->make(DocumentBook::class)->create(new DocumentWriting($title, ''), $audience, true, ActedBy::system());
        $this->assertNotInstanceOf(Refusal::class, $made);

        return $made;
    }

    /**
     * One call of the list of the documents in the menu, a page of a size.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  int  $limit  The size of the page.
     * @return TestResponse<Response>
     */
    private function listCall(array $headers, int $limit): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/documents?inMenu=true&limit='.$limit, headers: $headers)->assertStatus(200)->assertJsonCount($limit, 'items');
    }

    /**
     * How many statements some work sends to the database.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
