<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\HouseholdRepository;
use App\Models\Registrations\Registration;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Pricing\ReleasesProcessesTogether;
use Tests\Support\Registrations\ConcurrentRegistration;

/**
 * Two adults of one household registering the same third person at once (docs/design.md EVT-3): each
 * call runs in a process of its own, released together from a gate, and the session's lock lets one register
 * them and refuses the other that they are registered already.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class FamilyRegisteringRacesTest extends SessionPurchasesTestCase
{
    use ReleasesProcessesTogether;

    public function test_two_calls_naming_one_adult_make_one_registration(): void
    {
        ['household' => $household, 'payer' => $payer, 'adult' => $adult] = $this->people->household();
        $other = $this->people->person(44);
        $this->assertTrue($this->app->make(HouseholdRepository::class)->add($household, $other));
        $session = $this->openClass(seats: 5, nonmember: 0, member: 0);
        $gate = 'test.gate:familyRegistering-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentRegistration::command($other->public_id, $session->public_id, self::CURRENCY, $this->folders->root, $gate, registrarId: $payer->public_id),
            ConcurrentRegistration::command($other->public_id, $session->public_id, self::CURRENCY, $this->folders->root, $gate, registrarId: $adult->public_id),
        ]);

        sort($responses);
        $this->assertSame(['alreadyRegistered', 'registered'], $responses);
        $this->assertSame(1, $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $other->id)->count(), 'One registration.');
    }
}
