<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryCaseNote;
use App\Models\Recovery\RecoveryClosure;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\KeyColumns;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyActorChecks;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key writes a note on a case of a failed payment and closes one (docs/design.md PAY-22,
 * PAY-26, API-22, AUD-1): a key given the permission to work recovery cases does each once for one press,
 * and the note and the closing name the key and no person, with the key as their audit entries' actor. The
 * note's key is given only to a reader who may see integration keys. A key without the permission is
 * refused and nothing is written. A person's note and closing name the person, and so do those by a
 * personal token and by the frontend's key beside a person's token. Until the migrations that keep the key
 * have run, a key is refused and a person's act is taken.
 */
final class KeyRecoveryNoteAndCloseTest extends RecoveryTestCase
{
    /** What an admin, or a key, who works recovery cases is given. */
    private const array ADMIN = [Permission::MoneyRecoveryCaseView, Permission::MoneyRecoveryCaseView, Permission::MoneyGraceExtensionDelete, Permission::MoneyGraceExtensionEdit, Permission::MoneyRecoveryCaseClose, Permission::MoneyRecoveryCaseEdit, Permission::MoneyRecoveryCaseHold, Permission::MoneyRecoveryCaseRelease, Permission::MoneyRecoveryCaseSendReminder, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView, Permission::MessagesMessageView];

    public function test_a_key_writes_a_note_once_and_the_note_names_the_key(): void
    {
        $this->freezeTime();
        $case = $this->donationCase();
        $made = KeysAlone::make($this->app, $this->people, [...self::ADMIN, Permission::SystemIntegrationKeyView]);
        $blind = KeysAlone::make($this->app, $this->people, self::ADMIN);
        $headers = KeysAlone::headers($made);

        $first = $this->note($case, $headers)->assertStatus(201)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('writtenBy', null)->assertJsonPath('writtenByIntegrationKeyId', $made->key->public_id);
        $second = $this->note($case, $headers)->assertStatus(201);
        $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id.'/notes', headers: KeysAlone::headers($blind))->assertStatus(200)
            ->assertJsonPath('items.0.id', $first->json('id'))->assertJsonMissingPath('items.0.writtenByIntegrationKeyId');
        $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id.'/notes', headers: $headers)->assertStatus(200)
            ->assertJsonPath('items.0.writtenByIntegrationKeyId', $made->key->public_id);

        $this->assertSame($first->json(), $second->json(), 'The repeat answers the first.');
        $note = $this->stored(RecoveryCaseNote::class)->where('recovery_case_id', $case->id)->sole();
        $this->assertSame([null, $made->key->id], [$note->written_by_person_id, $note->written_by_integration_key_id]);
        KeyActorChecks::assertActorIsTheKey($this, $note->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'recovery_case_notes', $note->id, 'written', $this->people->person()->id);
    }

    public function test_a_key_closes_a_case_once_and_the_closing_names_the_key(): void
    {
        $this->freezeTime();
        $case = $this->donationCase();
        $made = KeysAlone::make($this->app, $this->people, self::ADMIN);
        $headers = KeysAlone::headers($made);

        $first = $this->close($case, $headers)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $second = $this->close($case, $headers)->assertStatus(200);

        $this->assertSame($first->json(), $second->json(), 'The repeat answers the first.');
        $closure = $this->stored(RecoveryClosure::class)->where('recovery_case_id', $case->id)->sole();
        $this->assertSame([null, $made->key->id], [$closure->closed_by_person_id, $closure->closed_by_integration_key_id]);
        KeyActorChecks::assertActorIsTheKey($this, $closure->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'recovery_closures', $closure->id, 'closed', $this->people->person()->id);
    }

    public function test_a_key_without_the_permission_is_refused_and_a_persons_note_and_closing_name_the_person(): void
    {
        $this->freezeTime();
        $case = $this->donationCase();
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MoneyRecoveryCaseView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [$admin, $as] = $this->signedIn(self::ADMIN);

        $this->note($case, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->close($case, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(0, $this->stored(RecoveryCaseNote::class)->where('recovery_case_id', $case->id)->count(), 'Nothing is written.');
        $this->assertSame(0, $this->stored(RecoveryClosure::class)->where('recovery_case_id', $case->id)->count(), 'Nothing is closed.');
        $this->note($case, [...$as, 'Idempotency-Key' => 'note-'.bin2hex(random_bytes(8))])->assertStatus(201)->assertJsonPath('writtenBy.id', $admin->public_id)->assertJsonMissingPath('writtenByIntegrationKeyId');
        $this->close($case, $as)->assertStatus(200);

        $note = $this->stored(RecoveryCaseNote::class)->where('recovery_case_id', $case->id)->sole();
        $this->assertSame([$admin->id, null], [$note->written_by_person_id, $note->written_by_integration_key_id]);
        $closure = $this->stored(RecoveryClosure::class)->where('recovery_case_id', $case->id)->sole();
        $this->assertSame([$admin->id, null], [$closure->closed_by_person_id, $closure->closed_by_integration_key_id]);
    }

    public function test_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_record_the_person(): void
    {
        $this->freezeTime();
        $first = $this->donationCase();
        $second = $this->donationCase();
        [$owner, $token] = $this->signedInWithPersonalToken(self::ADMIN, KeyActorChecks::withFactor($this->app, $this->people));
        [$beside, $as] = $this->signedIn(self::ADMIN);
        $frontend = KeyActorChecks::frontendKey($this->app);

        $this->note($first, [...$token, 'Idempotency-Key' => 'note-'.bin2hex(random_bytes(8))])->assertStatus(201);
        $this->close($first, $token)->assertStatus(200);
        $this->note($second, [...$as, ...$frontend, 'Idempotency-Key' => 'note-'.bin2hex(random_bytes(8))])->assertStatus(201);
        $this->close($second, [...$as, ...$frontend])->assertStatus(200);

        foreach ([[$first, $owner->id], [$second, $beside->id]] as [$case, $person]) {
            $note = $this->stored(RecoveryCaseNote::class)->where('recovery_case_id', $case->id)->sole();
            $closure = $this->stored(RecoveryClosure::class)->where('recovery_case_id', $case->id)->sole();
            $this->assertSame([$person, null, $person, null], [$note->written_by_person_id, $note->written_by_integration_key_id, $closure->closed_by_person_id, $closure->closed_by_integration_key_id]);
        }
    }

    public function test_while_the_columns_are_pending_a_key_is_refused_and_a_persons_note_and_closing_are_taken(): void
    {
        $this->freezeTime();
        $case = $this->donationCase();
        $made = KeysAlone::make($this->app, $this->people, self::ADMIN);
        [$admin, $as] = $this->signedIn(self::ADMIN);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE recovery_case_notes DROP COLUMN written_by_integration_key_id');
                DB::statement('ALTER TABLE recovery_closures DROP COLUMN closed_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));

            $this->note($case, KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't write notes on recovery cases with an integration key until the update finishes.");
            $this->close($case, KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
            $this->note($case, [...$as, 'Idempotency-Key' => 'note-'.bin2hex(random_bytes(8))])->assertStatus(201);
            $this->close($case, $as)->assertStatus(200);

            $this->assertSame([$admin->id], $this->stored(RecoveryCaseNote::class)->where('recovery_case_id', $case->id)->pluck('written_by_person_id')->all());
            $this->assertSame([$admin->id], $this->stored(RecoveryClosure::class)->where('recovery_case_id', $case->id)->pluck('closed_by_person_id')->all());
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Write a note on a case through the API.
     *
     * @param  RecoveryCase  $case  The case.
     * @param  array<string, string>  $headers  The headers, with an idempotency key.
     * @return TestResponse<Response>
     */
    private function note(RecoveryCase $case, array $headers): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/recoveryCases/'.$case->public_id.'/notes', ['words' => 'Left a message.', 'contact' => true], $headers);
    }

    /**
     * Close a case through the API.
     *
     * @param  RecoveryCase  $case  The case.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function close(RecoveryCase $case, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/recoveryCases/'.$case->public_id.'/close', ['reason' => 'Paid in person.'], $headers);
    }

    /**
     * An open case of a donation's invoice, for a new payer.
     */
    private function donationCase(): RecoveryCase
    {
        return $this->openCase($this->ledgerRows->invoice($this->people->person(), [1500], InvoiceLineType::Donation, forId: $this->unknownId()->value), null);
    }
}
