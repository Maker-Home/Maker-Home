<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Contracts\Capabilities\PaymentReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentReportType;
use App\Models\PaymentReports\Dispute;
use App\Models\PaymentReports\DisputeNote;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Memberships\Money;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyActorChecks;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key notes a dispute (docs/design.md PAY-11, API-22, AUD-1): a key given the permission to
 * work disputes writes a note, once for one press, and the note names the key and no person, with the key as
 * its audit entry's actor. The key is given only to a reader who may see integration keys. A key without the
 * permission is refused and nothing is written. A person's note names the person, and so does one by a
 * personal token and one by the frontend's key beside a person's token. Until the migration that keeps the
 * key has run, a key is refused and a person's note is taken.
 */
final class KeyDisputeNoteTest extends PaymentReportsTestCase
{
    /** What a key that notes disputes and reads the dispute back is given. */
    private const array WORKS = [Permission::MoneyDisputeEdit, Permission::MoneyDisputeView, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    public function test_a_key_notes_a_dispute_once_and_the_note_names_the_key(): void
    {
        $this->freezeTime();
        $dispute = $this->dispute();
        $made = KeysAlone::make($this->app, $this->people, self::WORKS);
        $headers = KeysAlone::headers($made);

        $first = $this->note($dispute, $headers)->assertStatus(201)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('notes.0.writtenByPersonId', null)->assertJsonPath('notes.0.writtenByIntegrationKey.id', $made->key->public_id);
        $second = $this->note($dispute, $headers)->assertStatus(201);

        $this->assertSame($first->json(), $second->json(), 'The repeat answers the first.');
        $note = $this->stored(DisputeNote::class)->where('dispute_id', $dispute->id)->sole();
        $this->assertSame([null, $made->key->id], [$note->written_by_person_id, $note->written_by_integration_key_id]);
        KeyActorChecks::assertActorIsTheKey($this, $note->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'dispute_notes', $note->id, 'written', $this->people->person()->id);
        [, $seeing] = $this->signedIn([Permission::MoneyDisputeView, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::SystemIntegrationKeyView]);
        [, $unseeing] = $this->signedIn([Permission::MoneyDisputeView, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->callOperation('GET', '/api/v1/disputes/'.$dispute->public_id, headers: $seeing)->assertStatus(200)->assertJsonPath('notes.0.writtenByIntegrationKey.id', $made->key->public_id);
        $this->callOperation('GET', '/api/v1/disputes/'.$dispute->public_id, headers: $unseeing)->assertStatus(200)->assertJsonPath('notes.0.writtenByIntegrationKey.id', $made->key->public_id);
    }

    public function test_a_key_without_the_permission_is_refused_and_a_persons_note_names_the_person(): void
    {
        $this->freezeTime();
        $dispute = $this->dispute();
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MoneyDisputeView, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [$admin, $as] = $this->signedIn(self::WORKS);

        $this->note($dispute, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(0, $this->stored(DisputeNote::class)->where('dispute_id', $dispute->id)->count(), 'Nothing is written.');
        $this->note($dispute, [...$as, ...$this->key()])->assertStatus(201)->assertJsonPath('notes.0.writtenByPersonId', $admin->public_id);

        $note = $this->stored(DisputeNote::class)->where('dispute_id', $dispute->id)->sole();
        $this->assertSame([$admin->id, null], [$note->written_by_person_id, $note->written_by_integration_key_id]);
    }

    public function test_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_record_the_person(): void
    {
        $this->freezeTime();
        $first = $this->dispute();
        $second = $this->dispute();
        [$owner, $token] = $this->signedInWithPersonalToken(self::WORKS, KeyActorChecks::withFactor($this->app, $this->people));
        [$beside, $as] = $this->signedIn(self::WORKS);

        $this->note($first, [...$token, ...$this->key()])->assertStatus(201);
        $this->note($second, [...$as, ...KeyActorChecks::frontendKey($this->app), ...$this->key()])->assertStatus(201);

        $this->assertSame([$owner->id, null], $this->writers($first));
        $this->assertSame([$beside->id, null], $this->writers($second));
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_note_is_taken(): void
    {
        $this->freezeTime();
        $dispute = $this->dispute();
        $made = KeysAlone::make($this->app, $this->people, self::WORKS);
        [$admin, $as] = $this->signedIn(self::WORKS);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE dispute_notes DROP COLUMN written_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));

            $this->note($dispute, KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't note disputes with an integration key until the update finishes.");
            $this->note($dispute, [...$as, ...$this->key()])->assertStatus(201);

            $this->assertSame([$admin->id], $this->stored(DisputeNote::class)->where('dispute_id', $dispute->id)->pluck('written_by_person_id')->all());
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Note a dispute through the API.
     *
     * @param  Dispute  $dispute  The dispute.
     * @param  array<string, string>  $headers  The headers, with an idempotency key.
     * @return TestResponse<Response>
     */
    private function note(Dispute $dispute, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/disputes/'.$dispute->public_id.'/notes', ['words' => 'Sent the sign-in sheet to the payment company.'], $headers);
    }

    /**
     * Who the one note of a dispute records as having written it: the person and the key.
     *
     * @param  Dispute  $dispute  The dispute.
     * @return array{0: ?int, 1: ?int}
     */
    private function writers(Dispute $dispute): array
    {
        $note = $this->stored(DisputeNote::class)->where('dispute_id', $dispute->id)->sole();

        return [$note->written_by_person_id, $note->written_by_integration_key_id];
    }

    /**
     * A dispute of a payment a fake plugin took, as its company reported it.
     */
    private function dispute(): Dispute
    {
        $paid = $this->paid([1800]);
        $reference = 'fake-dp-'.bin2hex(random_bytes(6));
        $this->report($paid['plugin'], new PaymentReport(PaymentReportType::Dispute, $reference, new \DateTimeImmutable('-1 hour'), chargeCompanyReference: $paid['charge']->company_reference, amount: new Money(1800, self::CURRENCY), disputeStatus: PaymentDisputeState::Opened));

        return $this->stored(Dispute::class)->where('company_reference', $reference)->sole();
    }
}
