<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\RateLimitClass;
use App\Models\Agreements\AgreementSignature;
use App\Models\Registrations\SignatureRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\MemoryLogger;
use Tests\Support\RateLimits\GuessesCountedOnce;

/**
 * Signing the agreement through a signature request (docs/design.md AGR-2, AGR-6, AGR-8, SEC-32): the full
 * set, as for a credential that signs a legal agreement. A code signs once, as the person's own signature
 * at the check-in, naming the request and the name as typed, and the hook checks the person in. A repeat
 * of one press signs once, an ended request has its one answer, a newer version and another agreement are
 * refused, a wrong secret is written as a refused credential and counted once, as a failure of the
 * operation's class, and its id alone reads as nothing. The secret
 * is in no log line, hook, job or kept row after the press. A person under 18 is
 * {@see SignatureRequestMinorTest}'s.
 */
final class SignatureRequestSigningTest extends SignatureRequestsTestCase
{
    use GuessesCountedOnce;

    /** The tables a secret could reach, beside the log. */
    private const array LEAK_TABLES = ['audit_entries', 'audit_sensitive_values', 'log_entries', 'hook_outbox', 'security_events', 'jobs', 'failed_jobs', 'idempotency_keys', 'signature_requests', 'agreement_signatures'];

    public function test_a_code_signs_once_as_the_persons_own_at_the_check_in_and_the_hook_checks_them_in(): void
    {
        $at = $this->arrivedWaiting();
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201);

        $signed = $this->sign($made, ['nameAsSigned' => 'Any Name Typed'])->assertStatus(200)->assertJsonPath('status', 'signed')->assertJsonPath('id', $made->json('id'));
        $this->assertStringContainsString('no-store', (string) $signed->headers->get('Cache-Control'));
        $request = $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole();
        $signature = $this->stored(AgreementSignature::class)->where('signature_request_id', $request->id)->sole();
        $this->assertSame([$at['person']->id, null, AgreementSigningPlace::CheckIn, 'Any Name Typed', false], [$signature->person_id, $signature->guardian_person_id, $signature->place, $signature->name_as_signed, $signature->signed_by_guardian_not_on_record], 'An adult signs for themselves.');
        $this->assertSame($this->app->make(TestAgreements::class)->currentVersions([$this->placeAgreement])[$this->placeAgreement->id]->id, $signature->document_version_id);
        $this->assertNull($this->checkInNow($at['checkInId'])->checked_in_at, 'The check-in follows the hook.');

        $this->deliverSignatureHooks($at['person']);
        $this->assertNotNull($this->checkInNow($at['checkInId'])->checked_in_at);
        $this->assertSame(1, $this->hooksOf('registration.checkedIn', $at['registration']->public_id));

        $this->assertSame('signatureRequestRefused', $this->sign($made)->assertStatus(422)->json('error.code'), 'Once.');
        $this->assertSame(1, $this->stored(AgreementSignature::class)->where('signature_request_id', $request->id)->count());
        $this->read((string) $made->json('id'), null, $at['as'])->assertStatus(200)->assertJsonPath('status', 'signed');
        $this->assertNotNull($this->read((string) $made->json('id'), null, $at['as'])->json('signedAt'));
    }

    public function test_a_repeat_of_one_press_signs_once(): void
    {
        $at = $this->arrivedWaiting();
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201);
        $key = 'sign-once-'.$this->unknownId()->value;

        $this->sign($made, key: $key)->assertStatus(200)->assertJsonPath('status', 'signed');
        $this->sign($made, key: $key)->assertStatus(200)->assertJsonPath('status', 'signed');

        $this->assertSame(1, $this->stored(AgreementSignature::class)->where('signature_request_id', $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole()->id)->count());
    }

    public function test_a_newer_version_and_another_agreement_are_refused_and_nothing_is_signed(): void
    {
        $at = $this->arrivedWaiting();
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201);
        $read = $this->read((string) $made->json('id'), (string) $made->json('secret'))->assertStatus(200);
        $number = (int) $read->json('agreement.versionNumber');
        DB::transaction(fn (): object => $this->app->make(TestAgreements::class)->publish($this->placeAgreement, 'The newer text.', null));

        $this->sign($made, ['versionNumber' => $number])->assertStatus(409)->assertJsonPath('error.code', 'versionNotCurrent');
        $this->sign($made, ['versionNumber' => $number + 5])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->sign($made, ['documentId' => $this->unknownId()->value])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonPath('error.fields.documentId', 'Not the agreement this request asks.');
        $this->read((string) $made->json('id'), (string) $made->json('secret'))->assertJsonPath('agreement.versionNumber', $number + 1)->assertJsonPath('status', 'open');
        $this->assertSame(0, $this->stored(AgreementSignature::class)->where('person_id', $at['person']->id)->where('place', AgreementSigningPlace::CheckIn->value)->count());
    }

    public function test_a_wrong_secret_is_written_once_and_counted_once_and_an_id_alone_reads_as_nothing(): void
    {
        $at = $this->arrivedWaiting();
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201);
        $id = (string) $made->json('id');

        $this->read($id, null)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->read($this->unknownId()->value, (string) $made->json('secret'))->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->sign($made, ['secret' => 'NoSuchSecret0123456789'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame(0, $this->stored(AgreementSignature::class)->where('person_id', $at['person']->id)->where('place', AgreementSigningPlace::CheckIn->value)->count());

        $address = $this->countGuessesOf(RateLimitClass::PublicReading);
        $this->assertEachGuessCountedOnce(
            $address,
            fn (): TestResponse => $this->read($id, 'NoSuchSecret0123456789'),
            [404, 'notFound'],
            fn (): TestResponse => $this->read($id, (string) $made->json('secret')),
            200,
            'NoSuchSecret0123456789',
        );
    }

    public function test_a_wrong_secret_to_sign_is_written_once_and_counted_once_as_a_failure(): void
    {
        $at = $this->arrivedWaiting();
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201);
        $address = $this->countGuessesOf(RateLimitClass::PublicWriting);

        $this->assertEachGuessCountedOnce(
            $address,
            fn (): TestResponse => $this->sign($made, ['secret' => 'NoSuchSecret0123456789']),
            [404, 'notFound'],
            fn (): TestResponse => $this->sign($made),
            200,
            'NoSuchSecret0123456789',
            fn (): int => $this->stored(AgreementSignature::class)->where('person_id', $at['person']->id)->where('place', AgreementSigningPlace::CheckIn->value)->count(),
        );
    }

    public function test_the_secret_is_in_no_log_line_hook_job_or_kept_row_after_the_press(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $at = $this->arrivedWaiting();
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201);
        $secret = (string) $made->json('secret');
        $before = [];
        foreach (self::LEAK_TABLES as $table) {
            $before[$table] = (int) DB::table($table)->max('id');
        }

        $this->read((string) $made->json('id'), $secret)->assertStatus(200);
        $this->sign($made)->assertStatus(200);
        $this->deliverSignatureHooks($at['person']);

        $everything = [(string) json_encode($log->entries())];
        foreach (self::LEAK_TABLES as $table) {
            $everything[] = (string) json_encode(DB::table($table)->where('id', '>', $before[$table])->get());
        }
        $everything[] = (string) json_encode(DB::table('signature_requests')->where('public_id', (string) $made->json('id'))->get());
        foreach ($everything as $text) {
            $this->assertStringNotContainsString($secret, $text);
        }
        $this->assertNotSame([], $log->entries(), 'The press and the signing are logged, by their ids.');
    }
}
