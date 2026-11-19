<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\Memberships\MembershipFacts;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpFoundation\Response;

/**
 * The base of the tests of documents that must be signed (docs/design.md CNT-7, AGR-1, AGR-3), on the documents
 * part's base: the clock stopped, and the organization in a time zone behind UTC, so its day ends hours after
 * the UTC day of the same date and a day worked out in UTC would be found wrong.
 */
abstract class SignedDocumentsTestCase extends DocumentsTestCase
{
    /** A zone whose day ends ten hours after the UTC day of the same date. */
    protected const string ZONE_BEHIND_UTC = 'Pacific/Honolulu';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->settings->set(SystemSettings::ORGANIZATION_TIME_ZONE, self::ZONE_BEHIND_UTC);
    }

    /**
     * A person with a sign-in and an authenticator set up, so a personal token of theirs stands for the second
     * factor.
     */
    protected function withFactor(): Person
    {
        $person = $this->people->withSignIn();
        $factors = $this->app->make(SecondFactorService::class);
        $secret = $factors->newAuthenticator($person)->secret;
        $this->assertNotInstanceOf(Refusal::class, $factors->setUpAuthenticator($person, 'Phone', $secret, $this->app->make(Google2FA::class)->getCurrentOtp($secret)));

        return $person;
    }

    /**
     * A document's path.
     *
     * @param  Document  $document  The document.
     */
    protected static function pathOf(Document $document): string
    {
        return '/api/v1/documents/'.$document->public_id;
    }

    /**
     * Set a document's signing through the operation, naming the version it stands at as the one read where the
     * body names none.
     *
     * @param  Document  $document  The document.
     * @param  array<string, mixed>  $body  The terms, and the version read where it is not the current one.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    protected function setSigning(Document $document, array $body, array $headers): TestResponse
    {
        return $this->callOperation('PUT', self::pathOf($document).'/signing', ['fromVersion' => $this->current($document)->number, ...$body], $headers);
    }

    /**
     * A day some days from today, in the organization's days.
     *
     * @param  int  $days  How many days on; negative for a day past.
     */
    protected function dayAhead(int $days): string
    {
        return MembershipFacts::addDays($this->app->make(MembershipDays::class)->today(), $days);
    }

    /**
     * The last moment before a day and its first moment, in the organization's time zone.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @return array{lastBefore: CarbonImmutable, first: CarbonImmutable}
     */
    protected function edgeOf(string $day): array
    {
        $first = CarbonImmutable::createFromFormat('!Y-m-d', $day, self::ZONE_BEHIND_UTC);
        $this->assertInstanceOf(CarbonImmutable::class, $first);

        return ['lastBefore' => $first->subMicrosecond(), 'first' => $first];
    }
}
