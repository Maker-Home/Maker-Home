<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\EnvironmentName;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SessionPass;
use App\Services\Registrations\SessionPasses;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Registrations\SessionPassText;
use Database\Fixtures\SessionPassSampleFixture;
use Tests\Support\Database\ClassDatabaseOfItsOwn;
use Tests\Support\FakeActorContext;

/**
 * The sample session pass (docs/design.md EVT-33, D303), as `mh db load-samples` makes it: a sample nonmember
 * registered for a sample class, with a pass of the text the samples name, and the lines that say the pass
 * and its page each time; loading it twice makes it once; and production issues no pass of a given text.
 */
final class SessionPassSampleFixtureTest extends SessionPurchasesTestCase
{
    use ClassDatabaseOfItsOwn;

    public function test_the_sample_pass_is_made_once_for_a_nonmembers_seat_and_said_each_time(): void
    {
        $first = $this->sample();
        $people = $this->stored(Person::class)->count();
        $second = $this->sample();

        $passes = array_values($this->stored(SessionPass::class)->where('fingerprint', hash('sha256', SessionPassSampleFixture::PASS))->get()->all());
        $this->assertCount(1, $passes, 'Loading the samples twice makes the pass once.');
        $this->assertSame($people, $this->stored(Person::class)->count(), 'The second load makes nobody.');
        $pass = $passes[0];
        $this->assertInstanceOf(SessionPass::class, $pass);
        $this->assertNull($pass->replaced_at);
        $registration = $this->stored(Registration::class)->whereKey($pass->registration_id)->sole();
        $this->assertInstanceOf(Registration::class, $registration);
        $this->assertSame('nonmember', $registration->price_for->value);
        $this->assertNotNull($registration->confirmed_at);
        $this->assertNull($registration->canceled_at);
        $this->assertSame(SessionPassSampleFixture::PERSON, $this->stored(Person::class)->whereKey($registration->person_id)->value('display_name'));
        foreach ([$first, $second] as $lines) {
            $said = implode("\n", $lines);
            $this->assertStringContainsString(SessionPassSampleFixture::PASS, $said);
            $this->assertStringContainsString('Its page: '.self::FRONTEND.'/registrations/pass?event=', $said);
            $this->assertStringContainsString('#'.SessionPassSampleFixture::PASS, $said);
            $this->assertStringContainsString('Anyone who can reach this server can use this pass', $said);
        }
    }

    public function test_production_issues_no_pass_of_a_given_text(): void
    {
        $registration = $this->registrations->byAdmin($this->twoPriceClass(), $this->people->person(), $this->people->person());
        $this->swap(RuntimeEnvironment::class, new RuntimeEnvironment(EnvironmentName::Production));
        $this->app->forgetInstance(SessionPasses::class);
        $text = SessionPassText::parse('mhp_'.bin2hex(random_bytes(21)).'0') ?? throw new \LogicException('A text of the shape of a pass.');

        try {
            $this->app->make(SessionPasses::class)->issueKnown($registration, $text);
            $this->fail('Production issued a pass of a given text.');
        } catch (\LogicException $refused) {
            $this->assertStringContainsString('only in development and in a test run', $refused->getMessage());
        }
        $this->assertSame(0, $this->stored(SessionPass::class)->where('fingerprint', $text->fingerprint())->count());
    }

    /**
     * Make the sample as the command does, as the system.
     *
     * @return list<string> The lines it says.
     */
    private function sample(): array
    {
        return $this->actors->actingAs(FakeActorContext::job('sampleData'), fn (): array => $this->app->make(SessionPassSampleFixture::class)->sample());
    }
}
