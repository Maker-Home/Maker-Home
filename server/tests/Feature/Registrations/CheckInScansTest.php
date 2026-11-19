<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\RateLimits\UnknownCodeLimit;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\Registrations\CredentialNotAcceptedReason;
use App\Services\Registrations\CheckInScans;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Database\Fixtures\AccessCardFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * The scan of a check-in by itself (docs/design.md EVT-9, ACC-25): past the cap the code is never looked
 * at and the limiter's refusal is handed back whole; a credential of a type a scan does not take, an access
 * card's number among them, is a code that belongs to nobody, and is counted as one; and a code nobody holds is counted.
 */
final class CheckInScansTest extends AttendanceTestCase
{
    /** @var list<RateLimitClass> The classes each code that belongs to nobody was counted in. */
    private array $counted = [];

    /** The refusal the stand-in limit gives; null while under the cap. */
    private ?RefusalResponse $paused = null;

    /** How many reads of the access cards' table this test has made. */
    private int $cardReads = 0;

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
        DB::listen(function (QueryExecuted $query): void {
            if (str_starts_with(strtolower(ltrim($query->sql)), 'select') && str_contains($query->sql, 'access_cards')) {
                $this->cardReads++;
            }
        });
    }

    public function test_past_the_cap_the_code_is_never_looked_at_and_the_limiters_refusal_is_handed_back_whole(): void
    {
        $this->paused = new RefusalResponse(StandardRefusals::overLimit(), ['Retry-After' => '42']);

        $answer = $this->scans()->registrationOf($this->caller(), $this->aClass(), $this->app->make(AccessCardFixture::class)->newNumber());

        $this->assertSame($this->paused, $answer);
        $this->assertSame(0, $this->cardReads, 'No resolver was asked.');
        $this->assertSame([], $this->counted);
    }

    public function test_a_credential_of_a_type_a_scan_does_not_take_is_answered_and_counted_as_nobodys(): void
    {
        $cards = $this->app->make(AccessCardFixture::class);
        $number = $cards->newNumber();
        $cards->assign($this->member(null), $number);
        $event = $this->aClass();
        $caller = $this->caller();
        $reads = $this->cardReads;

        $answer = $this->scans()->registrationOf($caller, $event, $number);

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame([RefusalCode::CredentialNotAccepted, CredentialNotAcceptedReason::CredentialUnknown], [$answer->code, $answer->reason]);
        $this->assertSame($reads + 1, $this->cardReads, 'The card\'s resolver was asked, as every resolver is.');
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
