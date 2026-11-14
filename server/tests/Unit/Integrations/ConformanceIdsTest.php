<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Support\Integrations\PaymentCardDigits;
use PHPUnit\Framework\TestCase;
use Tests\Support\Integrations\Conformance\PaymentInterfaceConformance;
use Tests\Support\Integrations\DevelopmentPlugins\SamplePayments\SamplePayments;

/**
 * The ids the payment suite and the sample payments plugin make from random bytes or a digest never
 * read as a card's number, however the bytes fall (docs/design.md PAY-1; codingStandards Tests: no test
 * depends on chance): each is checked with bytes and a reference whose hex, as they were written before,
 * holds a number that passes for a card's.
 */
final class ConformanceIdsTest extends TestCase
{
    public function test_the_random_part_of_a_suite_reference_never_reads_as_a_card_number(): void
    {
        $bytes = (string) hex2bin('4111111111111111');

        $this->assertTrue(PaymentCardDigits::otherText()->holds('reported-'.bin2hex($bytes)), 'Written in hex, these bytes read as a card\'s number.');
        $this->assertFalse(PaymentCardDigits::otherText()->holds('reported-'.PaymentInterfaceConformance::randomPart($bytes)));
        $this->assertSame('reported-khhhhhhhhhhhhhhh', 'reported-'.PaymentInterfaceConformance::randomPart($bytes), 'Each digit is a letter, the length the same.');
    }

    public function test_a_sample_payments_token_never_reads_as_a_card_number(): void
    {
        $reference = 'sampled-reference-2854';

        $this->assertTrue(PaymentCardDigits::otherText()->holds('sample-pm-'.hash('sha256', $reference)), 'The digest of this reference, written in hex, reads as a card\'s number.');
        $this->assertFalse(PaymentCardDigits::otherText()->holds(SamplePayments::tokenFor($reference)));
        $this->assertSame(SamplePayments::tokenFor($reference), SamplePayments::tokenFor($reference), 'The same reference is given the same token.');
    }
}
