<?php

declare(strict_types=1);

namespace Tests\Feature\AccessCards;

use App\Enums\EnvironmentName;
use App\Models\AccessCards\AccessCard;
use App\Services\AccessCards\AccessCardNumbers;
use App\Services\AccessCards\AccessCardResolver;
use App\Services\PrintedCodes\PrintedCodes;
use App\Support\Database\RuntimeEnvironment;
use Database\Fixtures\AccessBenchFixture;

/**
 * The sample cards (docs/design.md ACC-6, D209): the bench's samples give each sample person a card of a
 * number the samples name, the same person their code is of; making the samples again assigns none twice;
 * and production assigns none.
 */
final class AccessCardSamplesTest extends AccessCardsTestCase
{
    public function test_each_bench_person_holds_the_card_of_their_number_once_however_often_the_samples_are_made(): void
    {
        $bench = $this->app->make(AccessBenchFixture::class);
        $lines = $bench->bench();
        $bench->bench();
        $resolver = $this->app->make(AccessCardResolver::class);
        $codes = $this->app->make(PrintedCodes::class);
        $now = now()->toDateTimeImmutable();

        foreach (AccessBenchFixture::CARDS as $code => $number) {
            $this->assertSame($codes->holderAt($code, $now)?->value, $resolver->resolve($number, $now)?->personId->value, "{$number} is the card of the person of {$code}.");
            $this->assertNotNull($resolver->resolve($number, $now));
            $this->assertContains(AccessBenchFixture::CARD_NAME.' for '.AccessBenchFixture::PEOPLE[$code][0].": {$number}", $lines);
        }
        $numbers = $this->app->make(AccessCardNumbers::class);
        foreach (AccessBenchFixture::CARDS as $number) {
            $this->assertSame(1, $this->stored(AccessCard::class)->where('number_digest', $numbers->digestOf($number))->count(), "{$number} is assigned once.");
        }
    }

    public function test_production_assigns_no_sample_card(): void
    {
        $this->app->instance(RuntimeEnvironment::class, new RuntimeEnvironment(EnvironmentName::Production));
        $before = $this->stored(AccessCard::class)->count();

        try {
            $this->app->make(AccessBenchFixture::class)->bench();
            $this->fail('Production made the bench\'s samples.');
        } catch (\LogicException $refused) {
            $this->assertStringContainsString('only in development and in a test run', $refused->getMessage());
        }
        $this->assertSame($before, $this->stored(AccessCard::class)->count());
    }
}
