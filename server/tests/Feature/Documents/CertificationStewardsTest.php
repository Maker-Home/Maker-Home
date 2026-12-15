<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Models\Certifications\Certification;
use App\Models\Documents\Document;
use App\Models\Programs\Program;
use App\Services\Audit\MigrationWindow;
use App\Support\Permissions\GrantLimit;
use App\Support\RateLimits\RateLimitSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who writes a document a certification carries (docs/design.md CNT-7, PRM-5, PRM-11): a document that goes with
 * certifications, need not be signed and is not in the menu is written by whoever manages every one of those
 * certifications, as well as by the admins who manage documents; only they put it in the menu or retire it, and
 * only an admin who manages agreements makes it one. Each write is called by each type of caller on four
 * documents: one the steward's certification carries, one in the menu, one that must be signed, and one that goes
 * with no certification, and on one that goes with certifications of two areas. The callers are a steward of the
 * certification's area, a steward limited to the program that grants it, a holder of a certification that carries
 * the permission within that program, a steward of another area, a steward whose powers have lapsed, an admin who
 * manages documents, a member, a key with each permission and a personal token of the area's steward. The
 * permission to manage a certification may be limited to an area alone, so a holding limited to a program, a
 * role's or a certification's, gives it nowhere and writes nothing. Each cell holds the status, the code and the
 * permission named.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class CertificationStewardsTest extends AttachedDocumentsTestCase
{
    /** The writes of a document, each by its status when taken. */
    private const array WRITES = ['publish' => 201, 'addFile' => 200, 'removeFile' => 204, 'changeAudience' => 200, 'changeInMenu' => 200, 'retire' => 200, 'setSigning' => 200];

    /** The writes only an admin who manages documents makes of a document a steward writes as well. */
    private const array ADMINS_ALONE = ['changeInMenu', 'retire'];

    /** The permission each write declares. */
    private const array OWN = [
        'publish' => Permission::MessagesDocumentVersionCreate, 'addFile' => Permission::MessagesDocumentEdit, 'removeFile' => Permission::MessagesDocumentEdit,
        'changeAudience' => Permission::MessagesDocumentEdit, 'changeInMenu' => Permission::MessagesDocumentEdit, 'retire' => Permission::MessagesDocumentDelete,
        'setSigning' => Permission::MessagesDocumentSigningEdit,
    ];

    /** The documents each write is tried on. */
    private const array DOCUMENTS = ['ours', 'twoAreas', 'inMenu', 'signed', 'loose'];

    public function test_a_document_a_certification_carries_is_written_by_whoever_manages_every_certification_it_goes_with(): void
    {
        // The test makes more refusals from one caller, and more reads from one address, than the limits allow.
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::Admin), 1000);
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::PublicReading), 10000);
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::PublicReading), 1000);
        [$ours, $theirs] = $this->scene();
        foreach ($this->callers($ours, $theirs) as $name => $caller) {
            foreach (array_keys(self::WRITES) as $write) {
                foreach (self::DOCUMENTS as $type) {
                    $document = $this->documentOf($type, $ours, $theirs, $write);
                    $this->assertSame(self::expected($write, $type, $caller), self::outcome($this->write($write, $document, $caller['headers'])), "{$name} {$write} on {$type}");
                }
            }
        }
    }

    public function test_a_document_is_made_from_a_certification_by_whoever_manages_it(): void
    {
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::Admin), 1000);
        [$ours, $theirs] = $this->scene();
        foreach ($this->callers($ours, $theirs) as $name => $caller) {
            $made = $this->callOperation('POST', '/api/v1/certifications/'.$ours->public_id.'/documents', ['title' => 'Made by '.$name, 'body' => ''], [...$caller['headers'], 'Idempotency-Key' => 'document-'.$this->ids->next()->value]);
            $expected = match (true) {
                $caller['lapsed'] => [403, 'secondFactorNeeded', null],
                $caller['managesOurs'] => [201, null, null],
                // A steward of another area is refused as for a certification of none, so is not told it is there (PRM-5).
                default => [403, 'permissionMissing', Permission::CertificationsCertificationDocumentCreate->value],
            };
            $this->assertSame($expected, self::outcome($made), $name);
            if ($expected[0] === 201) {
                $made->assertJsonPath('yours.mayChange', true)->assertJsonPath('inMenu', false)->assertJsonPath('signing', null)
                    ->assertJsonPath('audience.set', 'certificationHolders')->assertJsonPath('certifications.0.id', $ours->public_id);
            }
        }
    }

    public function test_a_steward_names_on_their_certification_the_documents_it_carries_and_those_they_write_and_no_other(): void
    {
        $area = $this->newArea();
        $ours = $this->certificationIn($area);
        $other = $this->certificationIn($area);
        [, $steward] = $this->stewardOf(HoldingLimitType::Area, $area->public_id);
        $carried = $this->procedure(self::holdersOf($ours));
        $theirOwn = $this->procedure(self::holdersOf($other));
        $page = $this->procedure(null, true);
        $this->carriedBy($ours, [$carried]);
        $this->carriedBy($other, [$theirOwn]);
        $path = '/api/v1/certifications/'.$ours->public_id;

        $refused = $this->callOperation('PATCH', $path, ['documentIds' => [$carried->public_id, $page->public_id]], $this->withTagOf($path, $steward));
        $taken = $this->callOperation('PATCH', $path, ['documentIds' => [$theirOwn->public_id, $carried->public_id]], $this->withTagOf($path, $steward));

        $this->assertSame([403, 'permissionMissing', Permission::MessagesDocumentEdit->value], self::outcome($refused), 'A page the steward does not write.');
        $this->assertSame([200, null, null], self::outcome($taken), 'A document of their own other certification.');
        $taken->assertJsonPath('documents.*.id', [$theirOwn->public_id, $carried->public_id]);
    }

    /**
     * The certifications a document is tied to: one managed from an area and granted by a program, and one managed
     * from a second area.
     *
     * @return array{0: Certification, 1: Certification}
     */
    private function scene(): array
    {
        $program = $this->program();
        $ours = $this->certificationIn($this->newArea(), $program);
        $theirs = $this->certificationIn($this->newArea());

        return [$ours, $theirs];
    }

    /**
     * Every type of caller, by name: the headers it calls with, the documents it writes as a writer, whether its
     * powers have lapsed, whether it manages documents, whether it manages the certification of the steward's
     * area, and whether it manages some certification, so passes the step of an operation of documents.
     *
     * @param  Certification  $ours  The certification of the steward's area, granted by a program.
     * @param  Certification  $theirs  The certification of another area.
     * @return array<string, array{headers: array<string, string>, writes: list<string>, lapsed: bool, managesDocuments: bool, managesOurs: bool, managesSome: bool}>
     */
    private function callers(Certification $ours, Certification $theirs): array
    {
        $area = (string) DB::table('areas')->where('id', $ours->area_id)->value('public_id');
        $program = $this->stored(Program::class)->whereKey($ours->program_id)->sole();
        [$steward, $asSteward] = $this->stewardOf(HoldingLimitType::Area, $area);
        [, $asProgramSteward] = $this->refusedStewardOfProgram($program->public_id);
        [, $asCarried] = $this->carriedWithin($program);
        [, $asElsewhere] = $this->stewardOf(HoldingLimitType::Area, $this->newArea()->public_id);
        $lapsed = $this->callers->signedIn(null, null, false);
        $this->grantWithin($lapsed['person'], [Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationView], new GrantLimit(HoldingLimitType::Area, $area));
        [, $asManager] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        [, $asMember] = $this->signedIn();
        $every = ['ours', 'twoAreas', 'inMenu', 'loose'];
        $caller = self::caller(...);

        return [
            'steward' => $caller($asSteward, ['ours'], false, true, true),
            'stewardPersonalToken' => $caller($this->signedInWithPersonalToken(person: $steward)[1], ['ours'], false, true, true),
            // Managing a certification is limited to an area alone (PRM-5): the holding limited to a program is refused, and its person manages nothing.
            'programSteward' => $caller($asProgramSteward, [], false, false, false),
            'carriedWithinProgram' => $caller($asCarried, [], false, false, false),
            'stewardElsewhere' => $caller($asElsewhere, [], false, false, true),
            'lapsedSteward' => $caller($lapsed['headers'], [], false, false, true, true),
            'documentsManager' => $caller($asManager, $every, true, false, false),
            'member' => $caller($asMember, [], false, false, false),
            'keyDocuments' => $caller($this->key([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]), $every, true, false, false),
            'keyCertifications' => $caller($this->key([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationView]), ['ours', 'twoAreas'], false, true, true),
        ];
    }

    /**
     * One type of caller, as {@see callers()} names it.
     *
     * @param  array<string, string>  $headers  The headers it calls with.
     * @param  list<string>  $writes  The documents it writes as a writer.
     * @param  bool  $managesDocuments  Whether it manages documents.
     * @param  bool  $managesOurs  Whether it manages the certification of the steward's area.
     * @param  bool  $managesSome  Whether it manages some certification.
     * @param  bool  $lapsed  Whether its powers have lapsed.
     * @return array{headers: array<string, string>, writes: list<string>, lapsed: bool, managesDocuments: bool, managesOurs: bool, managesSome: bool}
     */
    private static function caller(array $headers, array $writes, bool $managesDocuments, bool $managesOurs, bool $managesSome, bool $lapsed = false): array
    {
        return ['headers' => $headers, 'writes' => $writes, 'lapsed' => $lapsed, 'managesDocuments' => $managesDocuments, 'managesOurs' => $managesOurs, 'managesSome' => $managesSome];
    }

    /**
     * What a write answers a caller: the status, and for a refusal its code and the permission it names.
     *
     * @param  string  $write  The write.
     * @param  string  $type  The document it is made on.
     * @param  array{headers: array<string, string>, writes: list<string>, lapsed: bool, managesDocuments: bool, managesOurs: bool, managesSome: bool}  $caller  The caller.
     * @return array{0: int, 1: ?string, 2: ?string}
     */
    private static function expected(string $write, string $type, array $caller): array
    {
        $documents = [403, 'permissionMissing', self::OWN[$write]->value];
        $agreements = [403, 'permissionMissing', Permission::MessagesDocumentSigningEdit->value];
        if ($write === 'setSigning') {
            // Signing is set by whoever manages agreements, which none of them does, and asked before the document.
            return $agreements;
        }
        if ($write === 'retire' && ! $caller['managesDocuments']) {
            // Retiring asks the documents' delete, which only an admin who manages documents holds: anyone else is
            // refused at the operation's step, before a second factor or the document is asked.
            return $documents;
        }
        if ($caller['lapsed']) {
            return [403, 'secondFactorNeeded', null];
        }
        if ($type === 'signed') {
            // A caller let past the operation's step is refused for the document, which only an agreement manager writes:
            // one who manages every document is told the permission it lacks, and one whose holding is limited is refused
            // at the records, naming the key it does not hold for every document, as for a document of none.
            return $caller['managesDocuments'] ? $agreements : $documents;
        }
        if (! in_array($type, $caller['writes'], true) || (in_array($write, self::ADMINS_ALONE, true) && ! $caller['managesDocuments'])) {
            return $documents;
        }
        if ($write === 'retire' && $type !== 'loose') {
            return [409, 'documentInUse', null];
        }

        return [self::WRITES[$write], null, null];
    }

    /**
     * A fresh document of a type for one write, tied as its type says: the steward's certification's, one that also
     * goes with another area's, one in the menu, one that must be signed, or one that goes with none. Where the
     * write removes a file it holds one, and one that must be signed is made so past the audit path, inside the
     * migration window, since such a document takes no file.
     *
     * @param  string  $type  The type.
     * @param  Certification  $ours  The steward's certification.
     * @param  Certification  $theirs  Another area's certification.
     * @param  string  $write  The write it is for.
     * @return array{0: Document, 1: ?string} The document, and the id of its file where it holds one.
     */
    private function documentOf(string $type, Certification $ours, Certification $theirs, string $write): array
    {
        $document = $this->procedure(self::holdersOf($ours), $type === 'inMenu');
        $file = $write === 'removeFile' ? $this->documents->file($document)[0]->public_id : null;
        if ($type === 'signed') {
            $this->app->make(MigrationWindow::class)->during(static fn (): int => DB::table('documents')->where('id', $document->id)->update(['signing' => true, 'audience_set' => null, 'audience_record' => null]));
            $document->refresh();
        }
        $this->carriedBy($ours, [...$this->carriedNow($ours), ...($type === 'loose' ? [] : [$document])]);
        if ($type === 'twoAreas') {
            $this->carriedBy($theirs, [...$this->carriedNow($theirs), $document]);
        }

        return [$document, $file];
    }

    /**
     * What a certification carries now, as records.
     *
     * @param  Certification  $certification  The certification.
     * @return list<Document>
     */
    private function carriedNow(Certification $certification): array
    {
        $keys = DB::table('certification_documents')->where('certification_id', $certification->id)->orderBy('position')->pluck('document_id')->all();

        return array_values(array_map(fn (mixed $key): Document => $this->stored(Document::class)->whereKey($key)->sole(), $keys));
    }

    /**
     * Make one write.
     *
     * @param  string  $write  The write.
     * @param  array{0: Document, 1: ?string}  $document  The document, and its file's id.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    private function write(string $write, array $document, array $headers): TestResponse
    {
        [$record, $fileId] = $document;
        $path = self::pathOf($record);

        return match ($write) {
            'publish' => $this->publish($path, ['title' => 'Written', 'body' => "A new text.\n"], $headers),
            'addFile' => $this->putFile($path.'/fileNames/added.png', $this->picture(), $headers),
            'removeFile' => $this->callOperation('DELETE', $path.'/files/'.$fileId, headers: $headers),
            'changeAudience' => $this->callOperation('PATCH', $path, ['audience' => ['set' => 'goodStanding']], $this->withTagOf($path, $headers)),
            'changeInMenu' => $this->callOperation('PATCH', $path, ['inMenu' => true], $this->withTagOf($path, $headers)),
            'retire' => $this->callOperation('DELETE', $path, headers: $this->withTagOf($path, $headers)),
            'setSigning' => $this->setSigning($record, ['requiredFor' => [], 'signatureLifetimeDays' => 365], $headers),
            default => throw new \LogicException("No write {$write}."),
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
}
