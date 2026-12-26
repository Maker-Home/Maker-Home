<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Admin;

use App\ApiClient\ApiClient;
use App\Services\Admin\OrganizationTime;
use App\Support\Api\ShownRefusal;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeApiTransport;

/**
 * Moments are read and shown in the organization's time zone, read once, with UTC and a word of it where the zone is
 * not answered, a typed time in the skipped hour refused, and an end in the repeated hour kept as sent.
 */
final class OrganizationTimeTest extends TestCase
{
    /** Half an hour after New York's clocks went back an hour, at 02:00 there, which is 06:00Z. */
    private const string NEW_YORK_BACK = '2026-11-01T06:30:00Z';

    /** When New York's clocks went forward an hour, at 02:00 there, which is 07:00Z. */
    private const string NEW_YORK_FORWARD = '2027-03-14T07:00:00Z';

    /** An evening in Los Angeles that is already the next day in UTC. */
    private const string LOS_ANGELES_EVENING = '2026-07-15 20:15:00';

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
            $this->assertSame('invalidArgument', $refused->code);
            $this->assertSame(['endsAt'], array_keys($refused->fields));
        }
    }

    public function test_a_typed_moment_is_refused_when_the_zone_could_not_be_read_and_never_read_as_utc(): void
    {
        $refused = new OrganizationTime(new ApiClient(new FakeApiTransport([[503, self::refusal('unavailable')]])));
        $unknown = new OrganizationTime(new ApiClient(new FakeApiTransport([[200, self::organization('Nowhere/Special')]])));
        $typed = (new \DateTimeImmutable('now'))->format('Y-m-d\TH:i');

        foreach ([$refused, $unknown] as $time) {
            $result = $time->fromField($typed, 'runAt');
            $this->assertInstanceOf(ShownRefusal::class, $result);
            $this->assertSame('unavailable', $result->code);
            $this->assertStringContainsString('time zone could not be read', $result->message);
            $this->assertSame(['runAt'], array_keys($result->fields));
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

    public function test_an_end_in_the_repeated_hour_sent_back_unchanged_keeps_its_moment_and_a_typed_one_is_the_first(): void
    {
        $time = new OrganizationTime(new ApiClient(new FakeApiTransport([[200, self::organization('America/New_York')]])));
        // The second 01:30 of a day the clocks go back: half an hour after they do, at 06:00Z.
        $second = new \DateTimeImmutable(self::NEW_YORK_BACK);
        $this->assertSame($time->forField($second), $time->forField($second->modify('-1 hour')), '05:30Z and 06:30Z are both 01:30 there.');
        $shown = $time->forField($second);
        $this->assertSame('01:30', substr($shown, -5));

        $kept = $time->fromFieldKeeping($shown, 'endsAt', $second->format(DATE_ATOM));
        $typed = $time->fromField($shown, 'endsAt');
        $other = $time->fromFieldKeeping($shown, 'endsAt', $second->modify('+1 day')->format(DATE_ATOM));

        $this->assertInstanceOf(\DateTimeImmutable::class, $kept);
        $this->assertSame($second->getTimestamp(), $kept->getTimestamp(), 'Saved unchanged, it does not move an hour.');
        $this->assertSame('UTC', $kept->getTimezone()->getName());
        $this->assertInstanceOf(\DateTimeImmutable::class, $typed);
        $this->assertSame($second->getTimestamp() - 3600, $typed->getTimestamp(), 'Typed, it is the first of the two.');
        $this->assertInstanceOf(\DateTimeImmutable::class, $other);
        $this->assertSame($typed->getTimestamp(), $other->getTimestamp(), 'A field changed from what was shown is read as typed.');
        $this->assertNull($time->fromFieldKeeping('', 'endsAt', $second->format(DATE_ATOM)), 'An emptied field is no end.');
    }

    public function test_a_time_in_the_hour_the_clocks_skip_is_refused_and_never_moved_on(): void
    {
        $time = new OrganizationTime(new ApiClient(new FakeApiTransport([[200, self::organization('America/New_York')]])));
        $forward = new \DateTimeImmutable(self::NEW_YORK_FORWARD);
        $skipped = $forward->setTimezone(new \DateTimeZone('America/New_York'))->format('Y-m-d').'T02:30';

        $refused = $time->fromField($skipped, 'endsAt');
        $before = $time->fromField(substr($skipped, 0, 11).'01:59', 'endsAt');
        $after = $time->fromField(substr($skipped, 0, 11).'03:00', 'endsAt');

        $this->assertInstanceOf(ShownRefusal::class, $refused);
        $this->assertSame('invalidArgument', $refused->code);
        $this->assertSame(['endsAt'], array_keys($refused->fields));
        $this->assertStringContainsString('clocks go forward', $refused->message);
        $this->assertInstanceOf(\DateTimeImmutable::class, $before);
        $this->assertInstanceOf(\DateTimeImmutable::class, $after);
        $this->assertSame($forward->getTimestamp(), $after->getTimestamp());
        $this->assertSame(60, $after->getTimestamp() - $before->getTimestamp());
    }

    public function test_a_moment_whose_day_is_another_in_utc_is_shown_and_read_on_the_organizations_day(): void
    {
        $time = new OrganizationTime(new ApiClient(new FakeApiTransport([[200, self::organization('America/Los_Angeles')]])));
        $evening = new \DateTimeImmutable(self::LOS_ANGELES_EVENING, new \DateTimeZone('America/Los_Angeles'));
        $utc = $evening->setTimezone(new \DateTimeZone('UTC'));
        $this->assertNotSame($evening->format('Y-m-d'), $utc->format('Y-m-d'), 'In UTC it is already the next day.');

        $this->assertSame($evening->format('Y-m-d').'T20:15', $time->forField($utc));
        $read = $time->fromField($evening->format('Y-m-d').'T20:15', 'endsAt');
        $this->assertInstanceOf(\DateTimeImmutable::class, $read);
        $this->assertSame($utc->getTimestamp(), $read->getTimestamp());
    }

    /**
     * The organization as readOrganization answers it.
     *
     * @param  string  $timeZone  Its time zone.
     */
    private static function organization(string $timeZone): string
    {
        return (string) json_encode(['etag' => '"r15045642ed05536caf0403fb12604714"', 'name' => 'Sample organization', 'timeZone' => $timeZone, 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'aboutMembership' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedUrl' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'challengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'sessionTerms' => ['registrationClosesSecondsBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelSecondsBefore' => 86400, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => true], 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization']);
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
