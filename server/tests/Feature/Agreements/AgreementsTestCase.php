<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Contracts\Agreements\Agreements;
use App\Contracts\HookAnnouncer;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Http\Requests\Agreements\ChangeAgreementRequest;
use App\Http\Requests\Agreements\CreateAgreementRequest;
use App\Http\Requests\Agreements\PublishAgreementVersionRequest;
use App\Http\Requests\Agreements\SignAgreementRequest;
use App\Models\Agreements\Agreement;
use App\Models\Agreements\AgreementSignature;
use App\Models\Agreements\AgreementVersion;
use App\Models\People\Person;
use App\Services\Agreements\AgreementBook;
use App\Services\Agreements\AgreementSignatures;
use App\Support\Agreements\AgreementsSettings;
use App\Support\Agreements\NewAgreement;
use App\Support\Agreements\SignatureToRecord;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;

/**
 * The base of the agreements part's integration and operation tests, on the memberships part's base: a
 * person acting, every setting at its default as values a test can change, real callers and the real
 * permission function. Hooks go through the real outbox, so a test reads what was announced from the rows
 * a commit kept and a rollback took away.
 */
abstract class AgreementsTestCase extends MembershipsTestCase
{
    /** The form requests an operation of the tag binds, forgotten after each call. */
    private const array FORM_REQUESTS = [CreateAgreementRequest::class, ChangeAgreementRequest::class, PublishAgreementVersionRequest::class, SignAgreementRequest::class];

    protected AgreementBook $book;

    protected AgreementSignatures $signatures;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->forgetInstance(HookAnnouncer::class);
        foreach ([AgreementBook::class, AgreementSignatures::class, Agreements::class] as $holdsAnnouncer) {
            $this->app->forgetInstance($holdsAnnouncer);
        }
        $this->book = $this->app->make(AgreementBook::class);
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
     * An agreement made through the book, with a key of its own.
     *
     * @param  bool  $holdsMemberships  Whether it holds memberships from today.
     * @param  ?int  $lifetimeDays  How long a signature counts; null for ever.
     */
    protected function agreement(bool $holdsMemberships = true, ?int $lifetimeDays = null): Agreement
    {
        $made = $this->book->create(new NewAgreement('sample'.bin2hex(random_bytes(5)), 'A sample agreement', 'The first text.', $holdsMemberships, $lifetimeDays));
        $this->assertInstanceOf(Agreement::class, $made);

        return $made;
    }

    /**
     * The current version of an agreement.
     *
     * @param  Agreement  $agreement  The agreement.
     */
    protected function currentOf(Agreement $agreement): AgreementVersion
    {
        return $this->book->currentVersions([$agreement])[$agreement->id];
    }

    /**
     * Sign an agreement's current version through the service, in a transaction of its own.
     *
     * @param  Agreement  $agreement  The agreement.
     * @param  Person  $person  Whom it is for.
     * @param  ?Person  $guardian  The guardian who signs; null where the person does.
     */
    protected function sign(Agreement $agreement, Person $person, ?Person $guardian = null): AgreementSignature
    {
        $signed = DB::transaction(fn (): AgreementSignature|Refusal => $this->signatures->record(new SignatureToRecord($this->currentOf($agreement), $person, 'Signed Name', AgreementSigningPlace::Portal, $guardian)));
        $this->assertInstanceOf(AgreementSignature::class, $signed);

        return $signed;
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
