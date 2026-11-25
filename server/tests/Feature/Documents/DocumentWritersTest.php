<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TokenScope;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Audit\MigrationWindow;
use App\Services\Documents\DocumentBook;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Permissions\RoleDefinition;
use App\Support\Permissions\StartingRoles;
use App\Support\RateLimits\RateLimitSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who writes a document (docs/design.md CNT-7, AGR-1, PRM-2, PRM-11, PRM-15): a document that must be signed is
 * written by whoever manages agreements, and by nobody else, and any other document by whoever manages
 * documents. Each of the five writes of a document, and setting and clearing its signing, is called by each
 * type of caller on a document that must be signed and on one that need not: the starting role that manages the
 * members area and so agreements, the one that manages the messages area and so documents, a role that holds
 * both, a global admin, a member with no role, a holder of both whose powers have lapsed, a key given each
 * permission and both, and a personal token of each person. Each cell holds the status, the code and the
 * permission named. Whether each caller is told they may change each document, and what an agreement manager who
 * manages no documents reads and may make, follow.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class DocumentWritersTest extends SignedDocumentsTestCase
{
    /** The writes of a document and who each is written by: the document's writer, or whoever manages agreements. */
    private const array OPERATIONS = [
        'publish' => 'writer', 'change' => 'writer', 'changeAudience' => 'writer', 'retire' => 'writer', 'addFile' => 'writer', 'removeFile' => 'writer',
        'setSigning' => 'agreements', 'clearSigning' => 'agreements',
    ];

    /** The permission each write declares: the one a document that need not be signed asks of its writer. */
    private const array OWN = [
        'publish' => Permission::MessagesDocumentVersionCreate, 'change' => Permission::MessagesDocumentEdit, 'changeAudience' => Permission::MessagesDocumentEdit,
        'retire' => Permission::MessagesDocumentDelete, 'addFile' => Permission::MessagesDocumentEdit, 'removeFile' => Permission::MessagesDocumentEdit,
        'setSigning' => Permission::MessagesDocumentSigningEdit, 'clearSigning' => Permission::MessagesDocumentSigningDelete,
    ];

    /** The status of each write taken. */
    private const array TAKEN = ['publish' => 201, 'change' => 200, 'changeAudience' => 200, 'retire' => 200, 'addFile' => 200, 'removeFile' => 204, 'setSigning' => 200, 'clearSigning' => 200];

    public function test_a_document_that_must_be_signed_is_written_by_whoever_manages_agreements_and_any_other_by_whoever_manages_documents(): void
    {
        // The test makes more refusals from one caller than the failure limit allows.
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::Admin), 1000);
        foreach ($this->callers() as $name => [$headers, $holds]) {
            foreach (self::OPERATIONS as $operation => $writtenBy) {
                foreach ([true, false] as $signed) {
                    $document = $this->documentFor($operation, $signed);
                    $own = self::OWN[$operation];
                    $needed = $writtenBy === 'agreements' || ! $signed ? $own : Permission::MessagesDocumentSigningEdit;
                    $response = $this->write($operation, $document, $headers);
                    $cell = "{$name} {$operation} on ".($signed ? 'an agreement' : 'a document');
                    if ($holds === 'lapsed') {
                        $this->assertSame([403, 'secondFactorNeeded', null], self::outcome($response), $cell);
                    } elseif (in_array($needed, $holds, true)) {
                        $expected = in_array($operation, ['addFile', 'changeAudience'], true) && $signed ? [409, 'documentSigned', null] : [self::TAKEN[$operation], null, null];
                        $this->assertSame($expected, self::outcome($response), $cell);
                    } else {
                        // A caller who holds neither is refused before the document is asked, for the permission the operation declares.
                        $named = $writtenBy === 'writer' && ! in_array($own, $holds, true) ? $own : $needed;
                        $this->assertSame([403, 'permissionMissing', $named->value], self::outcome($response), $cell);
                    }
                }
            }
        }
    }

    public function test_a_token_its_person_narrowed_to_messages_makes_every_write(): void
    {
        $person = $this->withFactor();
        $this->give($person, [Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit, Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        // Messages changed with the admin work: every write, setting and clearing signing among them, declares a
        // permission of the messages area, which the token was given.
        $narrowed = $this->callers->withPersonalToken($person, [TokenScope::MessagesChange, TokenScope::RolePowers])['headers'];

        foreach (self::OPERATIONS as $operation => $writtenBy) {
            foreach ([true, false] as $signed) {
                $expected = match (true) {
                    in_array($operation, ['addFile', 'changeAudience'], true) && $signed => [409, 'documentSigned', null],
                    default => [self::TAKEN[$operation], null, null],
                };
                $this->assertSame($expected, self::outcome($this->write($operation, $this->documentFor($operation, $signed), $narrowed)), "{$operation} on ".($signed ? 'an agreement' : 'a document'));
            }
        }
    }

    public function test_a_key_makes_a_document_only_with_the_permission_to_manage_documents(): void
    {
        $body = ['title' => 'Made by a key', 'body' => '', 'audience' => null];

        $refused = $this->callOperation('POST', '/api/v1/documents', $body, [...$this->key([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]), 'Idempotency-Key' => 'key-'.$this->ids->next()->value]);
        $this->callOperation('POST', '/api/v1/documents', $body, [...$this->key([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]), 'Idempotency-Key' => 'key-'.$this->ids->next()->value])->assertStatus(201)->assertJsonPath('signing', null);

        $this->assertSame([403, 'permissionMissing', 'messages.document.create'], self::outcome($refused));
    }

    public function test_each_caller_is_told_they_may_change_the_documents_they_write_and_no_other(): void
    {
        $agreement = $this->documents->agreement();
        $plain = $this->documents->document();
        $ours = [$agreement->public_id, $plain->public_id];

        foreach ($this->callers() as $name => [$headers, $holds]) {
            $lapsed = $holds === 'lapsed';
            $expected = [
                $agreement->public_id => ! $lapsed && in_array(Permission::MessagesDocumentSigningEdit, $holds, true),
                $plain->public_id => ! $lapsed && in_array(Permission::MessagesDocumentEdit, $holds, true),
            ];
            foreach ([$agreement, $plain] as $document) {
                $this->assertSame($expected[$document->public_id], $this->callOperation('GET', self::pathOf($document), headers: $headers)->assertStatus(200)->json('yours.mayChange'), "{$name} reads {$document->public_id}");
            }
            $rows = [];
            // Every page is read, so what other tests of the run left in the list does not matter.
            $cursor = null;
            do {
                $page = $this->callOperation('GET', '/api/v1/documents?limit=200'.($cursor === null ? '' : '&cursor='.urlencode((string) $cursor)), headers: $headers)->assertStatus(200);
                foreach ((array) $page->json('items') as $row) {
                    if (in_array($row['id'], $ours, true)) {
                        $rows[$row['id']] = $row['yours']['mayChange'];
                    }
                }
                $cursor = $page->json('nextCursor');
            } while ($cursor !== null);
            ksort($rows);
            ksort($expected);
            $this->assertSame($expected, $rows, "{$name} lists them");
        }
    }

    public function test_an_agreement_manager_who_manages_no_documents_reads_as_a_member_does_and_makes_none(): void
    {
        [, $asManager] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        [, $asMember] = $this->signedIn();
        $agreement = $this->documents->agreement();
        $forRole = $this->documents->document(new PeopleSetChoice(PeopleSetKey::RoleHolders, $this->role()->public_id));
        $retired = $this->documents->document();
        $this->app->make(DocumentBook::class)->retire($retired, ActedBy::system(), null);

        foreach ([$asManager, $asMember] as $headers) {
            // Neither reads every document: a document for a set they are not in, and a retired one, are kept from them.
            $this->callOperation('GET', self::pathOf($agreement), headers: $headers)->assertStatus(200)->assertJsonMissingPath('audienceInUse');
            $this->callOperation('GET', self::pathOf($forRole), headers: $headers)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
            $this->callOperation('GET', self::pathOf($retired), headers: $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            $this->callOperation('GET', self::pathOf($this->documents->document()), headers: $headers)->assertStatus(200)->assertJsonPath('yours.mayChange', false);
        }
        $made = $this->callOperation('POST', '/api/v1/documents', ['title' => 'Refused', 'body' => '', 'audience' => null], [...$asManager, 'Idempotency-Key' => 'document-'.$this->ids->next()->value]);
        $this->assertSame([403, 'permissionMissing', 'messages.document.create'], self::outcome($made));
    }

    /**
     * Every type of caller, by name: the headers it calls with, and the permissions it holds live, or `lapsed`
     * for a holder whose powers are not.
     *
     * @return array<string, array{0: array<string, string>, 1: list<Permission>|'lapsed'}>
     */
    private function callers(): array
    {
        $both = [Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit, Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate];
        $membership = $this->startingRoleHolder(StartingRoles::MEMBERSHIP);
        $communications = $this->startingRoleHolder('Communications');
        $holdsBoth = $this->withFactor();
        $this->give($holdsBoth, $both);
        $admin = $this->withFactor();
        $this->give($admin, [Permission::SystemGlobalAdmin]);
        $member = $this->withFactor();
        $lapsed = $this->callers->signedIn(null, null, false);
        $this->give($lapsed['person'], $both);
        $lapsedAgreements = $this->callers->signedIn(null, null, false);
        $this->give($lapsedAgreements['person'], [Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);

        $people = ['membership' => [$membership, [Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]], 'communications' => [$communications, [Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]], 'both' => [$holdsBoth, $both], 'globalAdmin' => [$admin, $both], 'member' => [$member, []]];
        $callers = ['lapsed' => [$lapsed['headers'], 'lapsed'], 'lapsedAgreements' => [$lapsedAgreements['headers'], 'lapsed']];
        foreach ($people as $name => [$person, $holds]) {
            $callers[$name] = [$this->signedIn(person: $person)[1], $holds];
            $callers[$name.'PersonalToken'] = [$this->signedInWithPersonalToken(person: $person)[1], $holds];
        }
        $callers['keyAgreements'] = [$this->key([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]), [Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]];
        $callers['keyDocuments'] = [$this->key([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]), [Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]];
        $callers['keyBoth'] = [$this->key($both), $both];

        return $callers;
    }

    /**
     * A fresh document for one call: one that must be signed or one that need not, holding a file where the call
     * removes one. A document that must be signed takes no file, so the one that holds a file is made so past the
     * audit path, inside the migration window.
     *
     * @param  string  $operation  The call.
     * @param  bool  $signed  Whether it must be signed.
     * @return array{0: Document, 1: ?string} The document, and the id of its file where it holds one.
     */
    private function documentFor(string $operation, bool $signed): array
    {
        if ($operation !== 'removeFile') {
            return [$signed ? $this->documents->agreement() : $this->documents->document(), null];
        }
        $document = $this->documents->document();
        [$file] = $this->documents->file($document);
        if ($signed) {
            $this->app->make(MigrationWindow::class)->during(static fn (): int => DB::table('documents')->where('id', $document->id)->update(['signing' => true]));
        }

        return [$document, $file->public_id];
    }

    /**
     * Make one call.
     *
     * @param  string  $operation  The call.
     * @param  array{0: Document, 1: ?string}  $document  The document, and its file's id.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    private function write(string $operation, array $document, array $headers): TestResponse
    {
        [$record, $fileId] = $document;
        $path = self::pathOf($record);

        return match ($operation) {
            'publish' => $this->publish($path, ['title' => 'Written', 'body' => "A new text.\n"], $headers),
            'change' => $this->callOperation('PATCH', $path, ['inMenu' => false], $this->withTagOf($path, $headers)),
            'changeAudience' => $this->callOperation('PATCH', $path, ['audience' => ['set' => 'goodStanding']], $this->withTagOf($path, $headers)),
            'retire' => $this->callOperation('DELETE', $path, headers: $this->withTagOf($path, $headers)),
            'addFile' => $this->putFile($path.'/fileNames/added.png', $this->picture(), $headers),
            'removeFile' => $this->callOperation('DELETE', $path.'/files/'.$fileId, headers: $headers),
            'setSigning' => $this->setSigning($record, ['holdsMemberships' => false, 'signatureLifetimeDays' => 365], $headers),
            'clearSigning' => $this->callOperation('DELETE', $path.'/signing', headers: $this->withTagOf($path, $headers)),
            default => throw new \LogicException("No call {$operation}."),
        };
    }

    /**
     * What a call answered: its status, and for a refusal its code and the permission it names.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @return array{0: int, 1: ?string, 2: ?string}
     */
    private static function outcome(TestResponse $response): array
    {
        $status = $response->getStatusCode();
        if ($status < 400) {
            return [$status, null, null];
        }

        return [$status, $response->json('error.code'), $response->json('error.permission')];
    }

    /**
     * A person with a second factor set up and a sign-in, holding a role of this test's own with the levels and
     * the permissions of a starting role.
     *
     * @param  string  $name  The starting role's name.
     */
    private function startingRoleHolder(string $name): Person
    {
        $found = null;
        foreach (StartingRoles::all() as $role) {
            $found = $role->name === $name ? $role : $found;
        }
        $this->assertNotNull($found, $name);
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition($name.' '.$this->ids->next()->value, $found->permissions));
        $person = $this->withFactor();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system()));

        return $person;
    }
}
