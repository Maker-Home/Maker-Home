<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Contracts\Agreements\AgreementRepository;
use App\Contracts\HookAnnouncer;
use App\Enums\Agreements\AgreementRequiredFor;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Http\Requests\Agreements\RecordPaperSignatureRequest;
use App\Http\Requests\Agreements\SetSignatureScanRequest;
use App\Http\Requests\Agreements\SignAgreementRequest;
use App\Http\Requests\Documents\CreateDocumentRequest;
use App\Http\Requests\Documents\PublishDocumentVersionRequest;
use App\Http\Requests\Documents\SetDocumentSigningRequest;
use App\Models\Agreements\AgreementSignature;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\People\Person;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Documents\DocumentRepository;
use App\Support\Agreements\AgreementsSettings;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\Agreements\TestAgreements;

/**
 * The base of the agreements part's integration and operation tests, on the memberships part's base: a
 * person acting, every setting at its default as values a test can change, real callers and the real
 * permission function. Hooks go through the real outbox, so a test reads what was announced from the rows
 * a commit kept and a rollback took away.
 */
abstract class AgreementsTestCase extends MembershipsTestCase
{
    /** The form requests an operation of the tag binds, forgotten after each call. */
    private const array FORM_REQUESTS = [CreateDocumentRequest::class, SetDocumentSigningRequest::class, PublishDocumentVersionRequest::class, SignAgreementRequest::class, RecordPaperSignatureRequest::class, SetSignatureScanRequest::class];

    /** A time zone behind UTC that keeps no summer time. */
    private const string ZONE_BEHIND_UTC = 'Pacific/Honolulu';

    protected TestAgreements $repository;

    protected AgreementSignatures $signatures;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->forgetInstance(HookAnnouncer::class);
        foreach ([DocumentRepository::class, AgreementSignatures::class, AgreementRepository::class] as $holdsAnnouncer) {
            $this->app->forgetInstance($holdsAnnouncer);
        }
        $this->repository = $this->app->make(TestAgreements::class);
        $this->signatures = $this->app->make(AgreementSignatures::class);
    }

    /**
     * Call an operation, as the base class does, forgetting the agreements' form requests after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach (self::FORM_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * An agreement made through the documents, a document that must be signed.
     *
     * @param  list<AgreementRequiredFor>  $requiredFor  What it is required for; membership holds memberships from tomorrow.
     * @param  ?int  $lifetimeDays  How long a signature counts; null for ever.
     */
    protected function agreement(array $requiredFor = [AgreementRequiredFor::Membership], ?int $lifetimeDays = null): Document
    {
        return $this->repository->create('A sample agreement', 'The first text.', $requiredFor, $lifetimeDays);
    }

    /**
     * The current version of an agreement.
     *
     * @param  Document  $agreement  The agreement.
     */
    protected function currentOf(Document $agreement): DocumentVersion
    {
        return $this->repository->currentVersions([$agreement])[$agreement->id];
    }

    /**
     * Sign an agreement's current version through the service, in a transaction of its own.
     *
     * @param  Document  $agreement  The agreement.
     * @param  Person  $person  Whom it is for.
     * @param  ?Person  $guardian  The guardian who signs; null where the person does.
     */
    protected function sign(Document $agreement, Person $person, ?Person $guardian = null): AgreementSignature
    {
        $signed = DB::transaction(fn (): AgreementSignature|Refusal => $this->signatures->recordSignature(new RecordSignatureRequest($this->currentOf($agreement), $person, 'Signed Name', AgreementSigningPlace::Portal, $guardian)));
        $this->assertInstanceOf(AgreementSignature::class, $signed);

        return $signed;
    }

    /**
     * Publish a new text of an agreement through the documents' operation, under the title it stands at,
     * with a key of its own for the repeat it is never sent as, and the agreement's tag as the caller reads it now.
     *
     * @param  Document  $agreement  The agreement.
     * @param  string  $text  The new text.
     * @param  array<string, string>  $headers  Who calls.
     * @param  array<string, mixed>  $more  More fields of the body, `signAgainBy` among them.
     * @return TestResponse<Response>
     */
    protected function publishText(Document $agreement, string $text, array $headers, array $more = []): TestResponse
    {
        $title = $this->currentOf($agreement)->title;

        return $this->callOperation('POST', "/api/v1/documents/{$agreement->public_id}/versions", ['title' => $title, 'body' => $text, ...$more], [...$this->withTagOf("/api/v1/documents/{$agreement->public_id}", $headers), 'Idempotency-Key' => 'version-'.bin2hex(random_bytes(8))]);
    }

    /**
     * Make agreements hold memberships here from a day.
     *
     * @param  string  $day  The day, `Y-m-d`.
     */
    protected function holdFrom(string $day): void
    {
        $this->settings->set(AgreementsSettings::HOLD_MEMBERSHIPS_FROM, $day);
    }

    /**
     * Put the organization in a time zone behind UTC, with no change of the clock, so a day there ends
     * hours after the UTC day of the same date.
     */
    protected function organizationBehindUtc(): void
    {
        $this->settings->set(SystemSettings::ORGANIZATION_TIME_ZONE, self::ZONE_BEHIND_UTC);
    }

    /**
     * The last moment before a person's eighteenth birthday and the birthday's first moment, in the
     * organization's time zone.
     *
     * @param  Person  $person  The person, whose date of birth is on record.
     * @return array{lastBefore: CarbonImmutable, first: CarbonImmutable}
     */
    protected function eighteenthBirthday(Person $person): array
    {
        $born = $person->dateOfBirth();
        $this->assertNotNull($born);
        $zone = $this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE);
        $first = CarbonImmutable::createFromFormat('!Y-m-d', $born->addYearsNoOverflow(18)->format('Y-m-d'), $zone);
        $this->assertInstanceOf(CarbonImmutable::class, $first);

        return ['lastBefore' => $first->subMicrosecond(), 'first' => $first];
    }

    /**
     * How many hooks of one name the outbox holds with one fact.
     *
     * @param  string  $hook  The hook's name.
     * @param  string  $name  The fact's name.
     * @param  string  $value  Its value.
     */
    protected function hooksWith(string $hook, string $name, string $value): int
    {
        return DB::table('hook_outbox')->where('name', $hook)->whereRaw('ids->>? = ?', [$name, $value])->count();
    }
}
