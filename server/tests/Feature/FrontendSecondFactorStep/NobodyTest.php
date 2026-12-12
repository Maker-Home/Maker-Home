<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecondFactorStep;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\SuspensionRepository;
use App\Support\ActedBy;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * A person suspended, merged away or whose second factor was reset between the first factor and the
 * step is answered as nobody (docs/design.md SEC-2, SEC-61, S-19 of the plan): the step can no longer be
 * begun or answered, it is ended with `signInRanOut` in the same words as one that waited too long, and
 * nobody is signed in, the person the merge kept included.
 */
final class NobodyTest extends FrontendSecondFactorStepTestCase
{
    public function test_a_person_suspended_merged_away_or_reset_after_the_password_is_nobody_at_the_step(): void
    {
        foreach (['suspended', 'merged', 'reset'] as $meanwhile) {
            $made = $this->withAuthenticator();
            $handle = $this->passwordGiven($made['person']);
            $this->begin($handle)->assertStatus(200);
            $other = $this->people->withSignIn();
            match ($meanwhile) {
                'suspended' => $this->assertNotInstanceOf(Refusal::class, $this->app->make(SuspensionRepository::class)->suspend($made['person'], 'Sample suspension.', ActedBy::person($this->people->person(50)))),
                'merged' => DB::transaction(fn (): mixed => $this->app->make(PersonMerger::class)->merge($other, $made['person'], $other)),
                'reset' => $this->assertTrue($this->factors->reset($made['person'], ActedBy::person($other))),
            };

            $answered = $this->answer($handle, 'authenticatorCode', $this->nextCode($made['secret']));
            $begun = $this->begin($handle);

            $answered->assertStatus(409)->assertJsonPath('error.code', 'signInRanOut');
            $this->assertSame('That sign-in has expired. Sign in again.', $answered->json('error.message'), $meanwhile);
            $begun->assertStatus(409)->assertJsonPath('error.code', 'signInRanOut');
            $this->assertSame([], $this->sessionsOf($made['person']), $meanwhile);
            $this->assertSame([], $this->sessionsOf($other), $meanwhile);
        }
    }
}
