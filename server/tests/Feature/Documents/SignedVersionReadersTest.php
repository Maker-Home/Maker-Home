<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\Permission;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Agreements\AgreementSignature;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Documents\DocumentRepository;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Documents\DocumentChange;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * Who reads a version of a document, its PDF and its files (docs/design.md CNT-4, CNT-7, AGR-1, SEC-10): whoever
 * may read the document now, as its audience, its retirement and the caller's permissions decide; and a person
 * signed in who signed that version, for themselves or as a child's guardian, for as long as the signature is on
 * record, whoever the document is for now. Each agreement here stands at three versions: the first as made, the
 * second with one file, which is the one signed, and the third given as a PDF. Each caller reads each of the
 * three reads of a version: given, the version answers, its PDF answers where it is one and is not found where it
 * is not, and the file answers where the version held it and is not found where it did not; refused, all three are
 * refused alike. The list of versions asks the first rule alone, so a signer outside the audience is refused it.
 */
final class SignedVersionReadersTest extends SignedDocumentsTestCase
{
    /** What the three reads of the signed version answer to a caller given it: the version, no PDF, its file. */
    private const array SIGNED_GIVEN = [[200, null], [404, 'notFound'], [200, null]];

    /** What the three reads of the PDF version answer to a caller given it: the version, its PDF, no file. */
    private const array PDF_GIVEN = [[200, null], [200, null], [404, 'notFound']];

    public function test_an_agreement_for_a_set_is_read_by_its_signer_the_set_and_a_reader_of_every_document_and_refused_to_everyone_else(): void
    {
        [$signer, $asSigner] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        [, $asMember] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        [, $asOutsider] = $this->signedIn();
        [, $viewAll] = $this->signedIn([Permission::MessagesDocumentView]);
        [$agreement, $file] = $this->agreementSignedBy(new PeopleSetChoice(PeopleSetKey::GoodStanding), $signer);
        $refused = $this->refusedAlike('audienceExcludes');

        $callers = [
            'the signer' => [$asSigner, self::SIGNED_GIVEN, self::PDF_GIVEN],
            'the signer\'s personal token' => [$this->signedInWithPersonalToken(person: $signer)[1], self::SIGNED_GIVEN, self::PDF_GIVEN],
            'another member in the set' => [$asMember, self::SIGNED_GIVEN, self::PDF_GIVEN],
            'a person outside the set' => [$asOutsider, $refused, $refused],
            'a caller with no credential' => [[], $refused, $refused],
            'a reader of every document' => [$viewAll, self::SIGNED_GIVEN, self::PDF_GIVEN],
            'a key that reads every document' => [$this->key([Permission::MessagesDocumentView]), self::SIGNED_GIVEN, self::PDF_GIVEN],
            'a key that reads none' => [$this->keyMadeAlone([Permission::MembersPersonView]), $refused, $refused],
            'the signer\'s link token' => [$this->linkToken($signer), $this->refusedAlike('scopeExcludes'), $this->refusedAlike('scopeExcludes')],
        ];
        foreach ($callers as $who => [$headers, $signed, $pdf]) {
            $this->assertSame($signed, $this->reads($agreement, 2, $file, $headers), "{$who}, the version signed");
            $this->assertSame($pdf, $this->reads($agreement, 3, $file, $headers), "{$who}, the version after it");
        }
    }

    public function test_an_agreement_for_everyone_is_read_by_anyone_and_its_signer_keeps_the_version_signed_once_its_audience_narrows(): void
    {
        [$signer, $asSigner] = $this->signedIn();
        [, $asOther] = $this->signedIn();
        [$agreement, $file] = $this->agreementSignedBy(null, $signer);
        $path = self::pathOf($agreement);

        foreach (['the signer' => $asSigner, 'another person' => $asOther, 'a caller with no credential' => []] as $who => $headers) {
            $this->assertSame(self::SIGNED_GIVEN, $this->reads($agreement, 2, $file, $headers), "{$who} reads an agreement for everyone");
            $this->assertSame(self::PDF_GIVEN, $this->reads($agreement, 3, $file, $headers), $who);
        }
        $this->narrow($agreement, new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $refused = $this->refusedAlike('audienceExcludes');

        $this->assertSame(self::SIGNED_GIVEN, $this->reads($agreement, 2, $file, $asSigner), 'The signer keeps the version they signed.');
        $this->assertSame(self::SIGNED_GIVEN, $this->reads($agreement, 2, $file, $this->signedInWithPersonalToken(person: $signer)[1]), 'Their personal token too.');
        $this->assertSame($refused, $this->reads($agreement, 3, $file, $asSigner), 'A version they did not sign is refused them.');
        $this->assertSame($refused, $this->reads($agreement, 2, $file, $asOther), 'Nobody else outside the set reads it.');
        $this->assertSame($refused, $this->reads($agreement, 2, $file, []));
        $this->callOperation('GET', $path.'/versions', headers: $asSigner)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $this->callOperation('GET', $path.'?include=versions', headers: $asSigner)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
    }

    public function test_a_signer_of_an_older_version_who_has_left_the_set_reads_the_older_and_not_the_newer(): void
    {
        $role = $this->role();
        [$signer, $asSigner] = $this->signedIn();
        $grant = $this->app->make(RoleGrantService::class)->grantRole($signer, $role, null, ActedBy::system());
        $this->assertInstanceOf(RoleGrant::class, $grant);
        [$agreement, $file] = $this->agreementSignedBy(new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id), $signer);
        $this->assertSame(self::PDF_GIVEN, $this->reads($agreement, 3, $file, $asSigner), 'While in the set, every version.');

        $this->assertTrue($this->app->make(RoleGrantService::class)->end($grant, ActedBy::system()));

        $this->assertSame(self::SIGNED_GIVEN, $this->reads($agreement, 2, $file, $asSigner));
        $this->assertSame($this->refusedAlike('audienceExcludes'), $this->reads($agreement, 3, $file, $asSigner));
        $this->assertSame($this->refusedAlike('audienceExcludes'), $this->reads($agreement, 1, $file, $asSigner), 'Nor the version before the one signed.');
    }

    public function test_a_guardian_who_signed_for_a_child_and_the_child_read_that_version_and_nobody_else_outside_the_set(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        [, $asGuardian] = $this->signedIn(person: $guardian);
        [, $asMinor] = $this->signedIn(person: $minor);
        [, $asOther] = $this->signedIn();
        [$agreement, $file] = $this->agreementSignedBy(null, $minor, $guardian);
        $this->narrow($agreement, new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $refused = $this->refusedAlike('audienceExcludes');

        $this->assertSame(self::SIGNED_GIVEN, $this->reads($agreement, 2, $file, $asGuardian), 'The guardian who signed for the child.');
        $this->assertSame(self::SIGNED_GIVEN, $this->reads($agreement, 2, $file, $asMinor), 'The child it was signed for.');
        $this->assertSame($refused, $this->reads($agreement, 3, $file, $asGuardian));
        $this->assertSame($refused, $this->reads($agreement, 2, $file, $asOther));
    }

    public function test_a_signer_reads_the_version_they_signed_of_a_retired_agreement_and_nobody_else_does_but_a_reader_of_every_document(): void
    {
        [$signer, $asSigner] = $this->signedIn();
        [, $asOther] = $this->signedIn();
        [, $viewAll] = $this->signedIn([Permission::MessagesDocumentView]);
        [$agreement, $file] = $this->agreementSignedBy(null, $signer);
        $this->assertInstanceOf(Document::class, $this->app->make(DocumentRepository::class)->retire($agreement, ActedBy::system(), null));
        $refused = $this->refusedAlike('permissionMissing');

        $this->assertSame(self::SIGNED_GIVEN, $this->reads($agreement, 2, $file, $asSigner), 'What they signed stays theirs to read.');
        $this->assertSame($refused, $this->reads($agreement, 3, $file, $asSigner));
        $this->assertSame($refused, $this->reads($agreement, 2, $file, $asOther));
        $this->assertSame($refused, $this->reads($agreement, 2, $file, []));
        $this->assertSame(self::SIGNED_GIVEN, $this->reads($agreement, 2, $file, $viewAll));
    }

    public function test_an_answer_of_a_version_read_by_its_signer_is_not_stored_along_the_way(): void
    {
        [$signer, $asSigner] = $this->signedIn();
        [$agreement, $file] = $this->agreementSignedBy(new PeopleSetChoice(PeopleSetKey::GoodStanding), $signer, inSet: false);

        $path = self::pathOf($agreement).'/versions/2';
        $this->callOperation('GET', $path, headers: $asSigner)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $this->callOperation('GET', $path.'/files/'.$file, headers: $asSigner)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
    }

    /**
     * An agreement at three versions: made, then for the audience given, a file put on it as its second version,
     * which the person signs, and a PDF published as its third.
     *
     * @param  ?PeopleSetChoice  $audience  Who it is for; null for everyone.
     * @param  Person  $person  Whom the signature is for.
     * @param  ?Person  $guardian  The guardian who signs for them; null where they sign.
     * @param  bool  $inSet  Whether the person is in the audience when they sign; where not, the agreement is for
     *                       everyone when signed and narrowed to the audience after.
     * @return array{0: Document, 1: string} The agreement, and the id of its file.
     */
    private function agreementSignedBy(?PeopleSetChoice $audience, Person $person, ?Person $guardian = null, bool $inSet = true): array
    {
        $agreement = $this->documents->agreement();
        if ($inSet && $audience !== null) {
            $this->narrow($agreement, $audience);
        }
        [$file] = $this->documents->file($agreement, 'map.png');
        $book = $this->app->make(DocumentRepository::class);
        $signed = DB::transaction(fn (): AgreementSignature|Refusal => $this->app->make(AgreementSignatures::class)->recordSignature(new RecordSignatureRequest($book->current($agreement), $person, 'Signed Name', AgreementSigningPlace::Portal, $guardian)));
        $this->assertInstanceOf(AgreementSignature::class, $signed);
        if (! $inSet && $audience !== null) {
            $this->narrow($agreement, $audience);
        }
        $pdf = new \SplTempFileObject;
        $pdf->fwrite("%PDF-1.7\n".bin2hex(random_bytes(200)));
        $pdf->rewind();
        $published = $book->publishPdf($agreement, 'A sample agreement', $pdf, ActedBy::system(), null, null);
        $this->assertInstanceOf(DocumentVersion::class, $published);
        $this->assertSame(3, $published->number);

        return [$agreement->refresh(), $file->public_id];
    }

    /**
     * Make an agreement for a set of people, as the system's own act.
     *
     * @param  Document  $agreement  The agreement.
     * @param  PeopleSetChoice  $audience  The set.
     */
    private function narrow(Document $agreement, PeopleSetChoice $audience): void
    {
        $this->assertInstanceOf(Document::class, $this->app->make(DocumentRepository::class)->change($agreement, new DocumentChange(true, $audience), null));
    }

    /**
     * What the three reads of one version answer a caller: the version, its PDF and its file, each as its status
     * and its refusal's code.
     *
     * @param  Document  $agreement  The agreement.
     * @param  int  $number  The version's number.
     * @param  string  $file  The id of the file it may hold.
     * @param  array<string, string>  $headers  Who calls.
     * @return list<array{0: int, 1: ?string}>
     */
    private function reads(Document $agreement, int $number, string $file, array $headers): array
    {
        $path = self::pathOf($agreement).'/versions/'.$number;
        $outcomes = [];
        foreach ([$path, $path.'/pdf', $path.'/files/'.$file] as $read) {
            $response = $this->callOperation('GET', $read, headers: $headers);
            $code = $response->getStatusCode() >= 400 ? $response->json('error.code') : null;
            $outcomes[] = [$response->getStatusCode(), is_string($code) ? $code : null];
        }

        return $outcomes;
    }

    /**
     * The three reads of a version refused alike, with one code.
     *
     * @param  string  $code  The refusal's code.
     * @return list<array{0: int, 1: ?string}>
     */
    private function refusedAlike(string $code): array
    {
        return [[403, $code], [403, $code], [403, $code]];
    }
}
