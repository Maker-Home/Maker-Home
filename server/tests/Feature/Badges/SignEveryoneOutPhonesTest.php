<?php

declare(strict_types=1);

namespace Tests\Feature\Badges;

use App\Contracts\OperatorFacts;
use Carbon\CarbonImmutable;
use Tests\Support\FixedOperatorFacts;

/**
 * Signing everyone out revokes a phone enrolled while the server's clock was ahead of where it is now
 * (docs/design.md SEC-29, ACC-28): the command finishes, and the phone's code is refused at the reader
 * afterwards.
 */
final class SignEveryoneOutPhonesTest extends BadgesTestCase
{
    public function test_a_phone_enrolled_ahead_of_the_clock_is_refused_at_the_reader_once_everyone_is_signed_out(): void
    {
        $this->app->instance(OperatorFacts::class, new FixedOperatorFacts('server-host', 'operator'));
        $reader = $this->reader();
        $person = $this->states->inGoodStanding();
        $now = CarbonImmutable::now('UTC');
        $this->travelTo($now->addHour());
        $phone = $this->phoneOf($person);
        $this->travelTo($now);
        $this->check($this->codeOfPhone($phone, $person), $reader)->assertJson(['allowed' => true]);

        [$exitCode, $output] = $this->runCommand('mh:admin:sign-everyone-out', ['--for' => $this->states->inGoodStanding()->public_id]);

        $this->assertSame(0, $exitCode, $output);
        $this->check($this->codeOfPhone($phone, $person), $reader)->assertJson(['allowed' => false, 'reason' => 'enrollmentRevoked']);
    }
}
