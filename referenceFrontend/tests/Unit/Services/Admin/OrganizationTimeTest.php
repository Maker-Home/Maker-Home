<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Admin;

use App\ApiClient\ApiClient;
use App\Services\Admin\OrganizationTime;
use App\Support\Api\ShownRefusal;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeApiTransport;

final class OrganizationTimeTest extends TestCase
{
    public function test_the_zone_is_the_organizations_read_once(): void
    {
        $transport = new FakeApiTransport([[200, self::organization('America/Chicago')]]);
        $time = new OrganizationTime(new ApiClient($transport));

        $this->assertSame('America/Chicago', $time->zone()->getName());
        $this->assertSame('Sample organization', $time->organization()?->name);
        $this->assertCount(1, $transport->calls);
    }

    public function test_a_refusal_or_a_zone_this_frontend_does_not_know_is_utc(): void
    {
        $refused = new OrganizationTime(new ApiClient(new FakeApiTransport([[503, self::refusal('unavailable')]])));
        $unknown = new OrganizationTime(new ApiClient(new FakeApiTransport([[200, self::organization('Nowhere/Special')]])));

        $this->assertSame('UTC', $refused->zone()->getName());
        $this->assertNull($refused->organization());
        $this->assertSame('UTC', $unknown->zone()->getName());
    }

    public function test_a_typed_moment_is_read_in_the_organizations_zone_to_the_minute_or_the_second(): void
    {
        $time = new OrganizationTime(new ApiClient(new FakeApiTransport([[200, self::organization('America/Chicago')]])));
        $moment = (new \DateTimeImmutable('now', new \DateTimeZone('America/Chicago')))->setTime(9, 30);

        $this->assertSame($moment->getTimestamp(), $time->typed($moment->format('Y-m-d\TH:i'))?->getTimestamp());
        $this->assertSame($moment->getTimestamp() + 15, $time->typed($moment->format('Y-m-d\TH:i').':15')?->getTimestamp());
        $this->assertSame($moment->format('Y-m-d\TH:i'), $time->forField($moment->setTimezone(new \DateTimeZone('UTC'))));
        $this->assertNull($time->typed('not a time'));
        $this->assertNull($time->typed($moment->format('Y-m-d')));
    }

    public function test_a_filter_form_gives_its_moments_or_marks_each_that_is_not_one(): void
    {
        $time = new OrganizationTime(new ApiClient(new FakeApiTransport([[200, self::organization('UTC')]])));
        $typed = (new \DateTimeImmutable('now'))->format('Y-m-d\TH:i');

        $moments = $time->typedMoments(['from' => $typed, 'requestId' => 'x'], ['from', 'to']);
        $refused = $time->typedMoments(['from' => 'soon', 'to' => 'later', 'requestId' => 'x'], ['from', 'to']);

        $this->assertIsArray($moments);
        $this->assertSame(['from'], array_keys($moments));
        $this->assertInstanceOf(ShownRefusal::class, $refused);
        $this->assertSame(['from', 'to'], array_keys($refused->fields));
    }

    /**
     * The organization as readOrganization answers it.
     *
     * @param  string  $timeZone  Its time zone.
     */
    private static function organization(string $timeZone): string
    {
        return (string) json_encode(['name' => 'Sample organization', 'timeZone' => $timeZone, 'currency' => 'USD', 'securityContact' => null]);
    }

    /**
     * A refusal as the API answers it.
     *
     * @param  string  $code  Its code.
     */
    private static function refusal(string $code): string
    {
        return (string) json_encode(['error' => ['code' => $code, 'message' => 'Refused.', 'devMessage' => 'Refused.', 'fields' => new \stdClass]]);
    }
}
