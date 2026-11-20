<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Ledger\InvoiceLineType;
use App\Models\Events\Event;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Pricing\TaxTable;
use App\Support\Refusal;
use Database\Fixtures\PricingFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Pricing\ReleasesProcessesTogether;
use Tests\Support\Registrations\ConcurrentRegistration;
use Tests\Support\TestClock;

/**
 * Two members who want a discount code's last use, registering at once for two events (docs/design.md PAY-17, EVT-3):
 * each registers in a process of its own, released together from a gate, so they truly meet. The code's
 * use is claimed in the transaction that orders the charge, under the code's lock, so one is registered
 * and the other refused `codeRefused`, with nothing registered or charged for them.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class RegisterWithCodeRacesTest extends RegistrationsTestCase
{
    use ReleasesProcessesTogether;

    public function test_two_members_wanting_a_codes_last_use_at_once_one_registers_and_the_other_is_refused_and_not_charged(): void
    {
        $table = $this->app->make(TaxTable::class);
        foreach ([InvoiceLineType::ClassSeat, InvoiceLineType::MaterialsFee] as $type) {
            $this->assertNotInstanceOf(Refusal::class, $table->putTypeInClass($type, null, null));
        }
        // Two events, so the event's row lock does not put the calls in turn: the code's own lock must.
        $events = [$this->membersClass(seats: 5, price: 2500), $this->membersClass(seats: 5, price: 2500)];
        $code = $this->app->make(PricingFixture::class)->shareCode(usesAllowed: 1);
        $members = [$this->member(), $this->member()];
        $gate = 'test.gate:registerWithCode-'.bin2hex(random_bytes(4));

        $answers = $this->runTogether($gate, array_map(fn (Person $member, Event $event): string => TestClock::carriedInto(ConcurrentRegistration::command($member->public_id, $event->public_id, self::CURRENCY, $this->waiver->public_id, $this->folders->root, $gate, discountCode: $code->code)), $members, $events));

        $sorted = $answers;
        sort($sorted);
        $this->assertSame(['codeRefused', 'registered'], $sorted);
        $this->assertSame(1, DB::table('discount_redemptions')->where('discount_code_id', $code->id)->whereNull('released_at')->count(), 'One use is claimed.');
        $refused = $members[array_search('codeRefused', $answers, true)];
        $this->assertSame(0, $this->stored(Registration::class)->where('person_id', $refused->id)->count(), 'Nothing is registered for the one refused.');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $refused->id)->count(), 'Nothing is charged to the one refused.');
        $this->assertSame(1, $this->stored(Charge::class)->whereIn('person_id', array_map(static fn (Person $member): int => $member->id, $members))->count());
    }
}
