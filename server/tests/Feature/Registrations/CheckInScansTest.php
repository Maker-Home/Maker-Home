<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Access\CredentialResolver;
use App\Contracts\RateLimits\UnknownCodeLimit;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\Registrations\CredentialNotAcceptedReason;
use App\Services\Access\CredentialResolvers;
use App\Services\Registrations\CheckInScans;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Tests\Support\Access\FakeCredentialResolver;

/**
 * The scan of a check-in by itself (docs/design.md EVT-9, ACC-25): past the cap the code is never looked
 * at and the limiter's refusal is handed back whole; a credential of a type a scan does not take is a code
 * that belongs to nobody, and is counted as one; and a code nobody holds is counted.
 */
final class CheckInScansTest extends AttendanceTestCase
{
    /** @var list<RateLimitClass> The classes each code that belongs to nobody was counted in. */
    private array $counted = [];

    /** The refusal the stand-in limit gives; null while under the cap. */
    private ?RefusalResponse $paused = null;

    private FakeCredentialResolver $card;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $test = $this;
        $this->app->instance(UnknownCodeLimit::class, new class($test) implements UnknownCodeLimit
        {
            /**
             * @param  CheckInScansTest  $test  The test, which keeps what was counted.
             */
            public function __construct(private readonly CheckInScansTest $test) {}

            /**
             * The test's refusal, or none.
             *
             * @param  RateLimitClass  $class  The class.
             * @param  Caller  $caller  Who scans.
             * @param  string  $message  The words.
             */
            #[\Override]
            public function limitUnknownCode(RateLimitClass $class, Caller $caller, string $message): ?RefusalResponse
            {
                return $this->test->pausedAnswer();
            }

            /**
             * Tell the test.
             *
             * @param  RateLimitClass  $class  The class.
             * @param  Caller  $caller  Who scanned it.
             */
            #[\Override]
            public function countUnknownCode(RateLimitClass $class, Caller $caller): void
            {
                $this->test->countedIn($class);
            }
        });
        $this->card = new FakeCredentialResolver(AccessCredentialType::AccessCard);
        $card = $this->card;
        $this->app->make(CredentialResolvers::class)->add(AccessCredentialType::AccessCard, static fn (): CredentialResolver => $card);
    }

    public function test_past_the_cap_the_code_is_never_looked_at_and_the_limiters_refusal_is_handed_back_whole(): void
    {
        $this->paused = new RefusalResponse(StandardRefusals::overLimit(), ['Retry-After' => '42']);

        $answer = $this->scans()->registrationOf($this->caller(), $this->aClass(), 'a card number');

        $this->assertSame($this->paused, $answer);
        $this->assertSame(0, $this->card->timesAsked(), 'No resolver was asked.');
        $this->assertSame([], $this->counted);
    }

    public function test_a_credential_of_a_type_a_scan_does_not_take_is_answered_and_counted_as_nobodys(): void
    {
        $this->card->holds('a card number', $this->member(null)->publicId());

        $answer = $this->scans()->registrationOf($this->caller(), $this->aClass(), 'a card number');

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame([RefusalCode::CredentialNotAccepted, CredentialNotAcceptedReason::CredentialUnknown], [$answer->code, $answer->reason]);
        $this->assertSame(1, $this->card->timesAsked());
        $this->assertSame([RateLimitClass::CheckIn], $this->counted);
    }

    public function test_a_code_nobody_holds_is_counted(): void
    {
        $answer = $this->scans()->registrationOf($this->caller(), $this->aClass(), 'nobody holds this');

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame(CredentialNotAcceptedReason::CredentialUnknown, $answer->reason);
        $this->assertSame([RateLimitClass::CheckIn], $this->counted);
    }

    /**
     * The refusal the stand-in limit gives.
     */
    public function pausedAnswer(): ?RefusalResponse
    {
        return $this->paused;
    }

    /**
     * Keep a class a code that belongs to nobody was counted in.
     *
     * @param  RateLimitClass  $class  The class.
     */
    public function countedIn(RateLimitClass $class): void
    {
        $this->counted[] = $class;
    }

    /**
     * The scans, made with the stand-in limit.
     */
    private function scans(): CheckInScans
    {
        return $this->app->make(CheckInScans::class);
    }

    /**
     * A person signed in who scans.
     */
    private function caller(): Caller
    {
        return new Caller(CredentialType::Token, $this->member(null)->publicId(), $this->unknownId(), [TokenScope::Everything]);
    }
}
