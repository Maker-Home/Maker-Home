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

        $read = $time->fromField($moment->format('Y-m-d\TH:i'), 'endsAt');
        $this->assertInstanceOf(\DateTimeImmutable::class, $read);
        $this->assertSame($moment->getTimestamp(), $read->getTimestamp());
        $this->assertSame('UTC', $read->getTimezone()->getName());
        $seconds = $time->fromField($moment->format('Y-m-d\TH:i').':15', 'endsAt');
        $this->assertInstanceOf(\DateTimeImmutable::class, $seconds);
        $this->assertSame($moment->getTimestamp() + 15, $seconds->getTimestamp());
        $this->assertSame($moment->format('Y-m-d\TH:i'), $time->forField($moment->setTimezone(new \DateTimeZone('UTC'))));
        $this->assertSame('', $time->forField(null));
        $this->assertNull($time->fromField('', 'endsAt'));
    }

    public function test_a_field_that_is_not_a_moment_is_refused_naming_the_field(): void
    {
        $time = new OrganizationTime(new ApiClient(new FakeApiTransport([[200, self::organization('America/Chicago')]])));

        foreach (['next week', (new \DateTimeImmutable('now'))->format('Y-m-d'), (new \DateTimeImmutable('now'))->format('Y').'-02-30T10:00'] as $typed) {
            $refused = $time->fromField($typed, 'endsAt');
            $this->assertInstanceOf(ShownRefusal::class, $refused, $typed);
            $this->assertSame('malformed', $refused->code);
            $this->assertSame(['endsAt'], array_keys($refused->fields));
        }
    }

    public function test_a_typed_moment_is_refused_when_the_zone_could_not_be_read_and_never_read_as_utc(): void
    {
        $refused = new OrganizationTime(new ApiClient(new FakeApiTransport([[503, self::refusal('unavailable')]])));
        $unknown = new OrganizationTime(new ApiClient(new FakeApiTransport([[200, self::organization('Nowhere/Special')]])));
        $typed = (new \DateTimeImmutable('now'))->format('Y-m-d\TH:i');

        foreach ([$refused, $unknown] as $time) {
            $answer = $time->fromField($typed, 'runAt');
            $this->assertInstanceOf(ShownRefusal::class, $answer);
            $this->assertSame('unavailable', $answer->code);
            $this->assertStringContainsString('time zone could not be read', $answer->message);
            $this->assertSame(['runAt'], array_keys($answer->fields));
        }
        $filter = $refused->typedMoments(['from' => $typed], ['from', 'to']);
        $this->assertInstanceOf(ShownRefusal::class, $filter);
        $this->assertSame('unavailable', $filter->code);
    }

    public function test_a_moment_is_shown_in_the_organizations_zone_with_the_zone_named(): void
    {
        $time = new OrganizationTime(new ApiClient(new FakeApiTransport([[200, self::organization('America/New_York')]])));
        $moment = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $there = $moment->setTimezone(new \DateTimeZone('America/New_York'));

        $shown = $time->show($moment);

        $this->assertSame($there->format('j M Y, H:i').' '.$there->format('T'), $shown);
        $this->assertMatchesRegularExpression('/ E[SD]T$/', $shown);
        $this->assertSame('Never', $time->show(null));
        $this->assertSame('No end', $time->show(null, 'No end'));
    }

    public function test_where_the_zone_is_not_answered_a_moment_is_shown_in_utc_and_says_so(): void
    {
        $time = new OrganizationTime(new ApiClient(new FakeApiTransport([[503, self::refusal('unavailable')]])));
        $moment = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        $this->assertSame($moment->format('j M Y, H:i').' UTC', $time->show($moment));
    }

    public function test_the_name_is_the_organizations_or_the_systems_own(): void
    {
        $named = new OrganizationTime(new ApiClient(new FakeApiTransport([[200, self::organization('UTC')]])));
        $refused = new OrganizationTime(new ApiClient(new FakeApiTransport([[503, self::refusal('unavailable')]])));

        $this->assertSame('Sample organization', $named->name());
        $this->assertSame('MakerHome', $refused->name());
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
