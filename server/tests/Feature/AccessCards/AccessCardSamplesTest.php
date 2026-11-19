<?php

declare(strict_types=1);

namespace Tests\Feature\AccessCards;

use App\Enums\Access\AccessCredentialType;
use App\Enums\EnvironmentName;
use App\Models\AccessCards\AccessCard;
use App\Models\Hardware\Hardware;
use App\Services\AccessCards\AccessCardNumbers;
use App\Services\AccessCards\AccessCardResolver;
use App\Services\PrintedCodes\PrintedCodes;
use App\Support\Database\RuntimeEnvironment;
use Database\Fixtures\AccessBenchFixture;

/**
 * The sample cards (docs/design.md ACC-6, D209): the bench's samples give each sample person a card of a
 * number the samples name, the same person their code is of; making the samples again assigns none twice;
 * the bench reader reads every type, so a sample card opens it, with its leading zeros or without them,
 * and a key made for no hardware reads no
 * card; and production assigns none.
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

    public function test_the_bench_reader_reads_every_type_so_a_sample_card_opens_it_and_no_other_reader(): void
    {
        $this->app->make(AccessBenchFixture::class)->bench();
        $reader = $this->stored(Hardware::class)->where('name', AccessBenchFixture::KEY_NAME)->orderByDesc('id')->first();
        $card = AccessBenchFixture::CARDS[AccessBenchFixture::GOOD_STANDING];

        $this->assertSame(AccessCredentialType::cases(), $reader?->credentialTypes());
        $this->check($card, ['MH-Integration-Key' => AccessBenchFixture::KEY])->assertStatus(200)->assertJsonPath('allowed', true);
        $this->check($card, $this->reader())->assertStatus(200)->assertJsonPath('reason', 'credentialUnknown');
    }

    public function test_a_sample_card_scanned_without_its_leading_zeros_opens_the_bench_reader_as_the_card_itself_does(): void
    {
        $this->app->make(AccessBenchFixture::class)->bench();
        $bench = ['MH-Integration-Key' => AccessBenchFixture::KEY];
        $card = AccessBenchFixture::CARDS[AccessBenchFixture::GOOD_STANDING];
        $this->assertStringStartsWith('0', $card, 'The sample card keeps its number as it was typed.');

        $this->check($card, $bench)->assertStatus(200)->assertJsonPath('allowed', true);
        $this->check(ltrim($card, '0'), $bench)->assertStatus(200)->assertJsonPath('allowed', true);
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
