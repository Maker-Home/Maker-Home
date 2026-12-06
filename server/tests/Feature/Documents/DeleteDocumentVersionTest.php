<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Contracts\NamedLock;
use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Permission;
use App\Enums\Purchases\PurchaseType;
use App\Models\Documents\DocumentVersion;
use App\Models\Files\StoredFile;
use App\Services\Documents\DocumentVersionPdfs;
use App\Services\Memberships\MembershipDays;
use App\Services\Purchases\PurchaseDetailsStore;
use App\Support\Purchases\KeptSignature;
use App\Support\Purchases\PurchaseDetails;
use App\Support\Purchases\PurchaseTypes;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\PurchaseFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\Purchases\TestPurchaseType;

/**
 * Deleting a version of a document (docs/design.md AGR-1, deleteDocumentVersion): it asks the delete of versions,
 * built in for whoever manages agreements, who is told which versions are signed; a version nobody signed that is not current goes, its PDF with it, recorded in the audit, and a
 * delete sent again finds nothing; the current version is refused, and so is one anyone has signed, a purchase
 * still open among them, until it runs out.
 */
final class DeleteDocumentVersionTest extends SignedDocumentsTestCase
{
    public function test_it_asks_publishings_permission_and_a_version_nobody_signed_goes_with_its_pdf_once(): void
    {
        [, $reader] = $this->signedIn([Permission::MessagesDocumentView]);
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $agreement = $this->documents->agreement();
        $path = self::pathOf($agreement);
        $this->publish($path, ['title' => 'Lathe chuck release', 'pdfBase64' => base64_encode("%PDF-1.7\n".bin2hex(random_bytes(200)))], $as)->assertStatus(201);
        $pdfVersion = $this->current($agreement);
        $this->publish($path, ['title' => 'Lathe chuck release', 'body' => "Hold the chuck key.\n"], $as)->assertStatus(201);

        $this->callOperation('DELETE', $path.'/versions/2', headers: $reader)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('DELETE', $path.'/versions/2', headers: $as)->assertStatus(204);
        $this->callOperation('DELETE', $path.'/versions/2', headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->assertSame([1, 3], $this->stored(DocumentVersion::class)->where('document_id', $agreement->id)->orderBy('number')->pluck('number')->all(), 'The others keep their numbers.');
        $this->assertSame(0, $this->stored(StoredFile::class)->where('purpose', DocumentVersionPdfs::PURPOSE)->where('owner_id', $pdfVersion->id)->count(), 'Its PDF goes with it.');
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $pdfVersion->public_id)->where('action', 'deleted')->count());
    }

    public function test_the_current_version_is_refused(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentView, Permission::MessagesDocumentVersionDelete]);
        $document = $this->documents->document();

        $this->callOperation('DELETE', self::pathOf($document).'/versions/1', headers: $as)->assertStatus(409)->assertJsonPath('error.code', 'documentVersionCurrent');
        $this->assertSame(1, $this->stored(DocumentVersion::class)->where('document_id', $document->id)->count());
    }

    public function test_a_version_anyone_signed_is_refused(): void
    {
        $agreement = $this->documents->agreement();
        $person = $this->people->withSignIn();
        [, $as] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPaperSignatureCreate, Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $body = ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'signedOn' => $this->app->make(MembershipDays::class)->today(), 'nameAsSigned' => 'Rope Signer'];
        $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/paperSignatures', $body, [...$as, 'Idempotency-Key' => 'paper-'.bin2hex(random_bytes(8))])->assertStatus(201);
        $this->publish(self::pathOf($agreement), ['title' => 'Shop agreement', 'body' => "Wear glasses.\n"], $as)->assertStatus(201);

        $this->callOperation('DELETE', self::pathOf($agreement).'/versions/1', headers: $as)->assertStatus(409)->assertJsonPath('error.code', 'documentVersionSigned');
        $this->assertSame(2, $this->stored(DocumentVersion::class)->where('document_id', $agreement->id)->count());
        $this->callOperation('GET', self::pathOf($agreement).'/versions', headers: $as)->assertStatus(200)
            ->assertJsonPath('items.0.signed', true)->assertJsonPath('items.1.signed', false);
    }

    public function test_a_version_an_open_purchase_signed_is_refused_until_the_purchase_runs_out(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $agreement = $this->documents->agreement();
        $this->settings->set(SystemSettings::ORGANIZATION_CURRENCY, 'USD');
        $types = new PurchaseTypes;
        $types->add(PurchaseType::EventRegistration, fn (): TestPurchaseType => new TestPurchaseType($this->app->make(PersonRecords::class), $this->app->make(NamedLock::class)));
        $this->app->instance(PurchaseTypes::class, $types);
        $started = $this->app->make(PurchaseFixture::class)->made();
        $details = $this->app->make(PurchaseDetailsStore::class);
        $kept = $details->of($started->view->purchase) ?? new PurchaseDetails('Sample Buyer', 'buyer@example.org');
        $details->keep($started->view->purchase, $kept->withSignature(new KeptSignature($agreement->public_id, 1, 0, 'Sample Buyer', CarbonImmutable::now())), CarbonImmutable::now());
        $this->publish(self::pathOf($agreement), ['title' => 'Shop agreement', 'body' => "Wear glasses.\n"], $as)->assertStatus(201);

        $this->callOperation('DELETE', self::pathOf($agreement).'/versions/1', headers: $as)->assertStatus(409)->assertJsonPath('error.code', 'documentVersionSigned');
        $this->travel(2)->days();
        $this->callOperation('DELETE', self::pathOf($agreement).'/versions/1', headers: $as)->assertStatus(204);
    }
}
