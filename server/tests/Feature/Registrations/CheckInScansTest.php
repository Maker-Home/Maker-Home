<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\Registrations\CredentialNotAcceptedReason;
use App\Services\Registrations\CheckInScans;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Database\Fixtures\AccessCardFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * The scan of a check-in by itself (docs/design.md EVT-9): a credential of a type a scan does not take,
 * an access card's number among them, is answered as a code that belongs to nobody, once every resolver
 * was asked.
 */
final class CheckInScansTest extends AttendanceTestCase
{
    /** How many reads of the access cards' table this test has made. */
    private int $cardReads = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        DB::listen(function (QueryExecuted $query): void {
            if (str_starts_with(strtolower(ltrim($query->sql)), 'select') && str_contains($query->sql, 'access_cards')) {
                $this->cardReads++;
            }
        });
    }

    public function test_a_credential_of_a_type_a_scan_does_not_take_is_answered_as_nobodys(): void
    {
        $cards = $this->app->make(AccessCardFixture::class);
        $number = $cards->newNumber();
        $cards->assign($this->member(null), $number);
        $session = $this->aClass();
        $caller = new Caller(CredentialType::Token, $this->member(null)->publicId(), $this->unknownId(), [TokenScope::Everything]);
        $reads = $this->cardReads;

        $result = $this->app->make(CheckInScans::class)->registrationOf($caller, $session, $number);

        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame([RefusalCode::CredentialNotAccepted, CredentialNotAcceptedReason::CredentialUnknown], [$result->code, $result->reason]);
        $this->assertSame($reads + 1, $this->cardReads, 'The card\'s resolver was asked, as every resolver is.');
    }
}
