<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Admin;

use App\ApiClient\ApiClient;
use App\Services\Admin\Moments;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeApiTransport;

final class MomentsTest extends TestCase
{
    public function test_moments_are_shown_and_read_in_the_organizations_zone(): void
    {
        $transport = new FakeApiTransport([[200, '{"name":"Sample","timeZone":"America/New_York","currency":"USD","securityContact":null}']]);
        $moments = new Moments(new ApiClient($transport));
        $moment = new \DateTimeImmutable('2030-06-01T22:00:00Z');

        $this->assertSame('1 Jun 2030, 18:00', $moments->show($moment));
        $this->assertSame('2030-06-01T18:00', $moments->forField($moment));
        $this->assertEquals($moment, $moments->fromField('2030-06-01T18:00'));
        $this->assertSame('Never', $moments->show(null));
        $this->assertSame('No end', $moments->show(null, 'No end'));
        $this->assertSame('', $moments->forField(null));
        $this->assertCount(1, $transport->calls, 'The zone is asked for once.');
    }

    public function test_a_field_that_is_empty_or_not_a_moment_is_told_apart(): void
    {
        $moments = new Moments(new ApiClient(new FakeApiTransport([[200, '{"name":"Sample","timeZone":"UTC","currency":"USD","securityContact":null}']])));

        $this->assertNull($moments->fromField(''));
        $this->assertFalse($moments->fromField('next week'));
        $this->assertFalse($moments->fromField('2030-02-30T10:00'));
    }

    public function test_where_the_api_does_not_answer_the_zone_moments_are_in_utc_and_say_so(): void
    {
        $refused = new Moments(new ApiClient(new FakeApiTransport([[503, '{"error":{"code":"unavailable","message":"Later.","devMessage":"Down.","fields":{}}}']])));
        $unknown = new Moments(new ApiClient(new FakeApiTransport([[200, '{"name":"Sample","timeZone":"Nowhere/Atall","currency":"USD","securityContact":null}']])));

        $this->assertSame('1 Jun 2030, 22:00 UTC', $refused->show(new \DateTimeImmutable('2030-06-01T22:00:00Z')));
        $this->assertSame('UTC', $unknown->zone()->getName());
    }
}
