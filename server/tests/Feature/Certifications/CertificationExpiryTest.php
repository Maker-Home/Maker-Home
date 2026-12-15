<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Catalogue\HookName;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Sessions\SessionPlaceType;
use App\Jobs\Certifications\AnnounceCertificationMoments;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Services\Certifications\CertificationMoments;
use App\Services\Certifications\CertificationNotices;
use App\Services\Certifications\HolderOfCertificationMoment;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\Sessions\SessionPlaceInput;
use App\Support\SettingDeclarations;
use Carbon\CarbonImmutable;
use Database\Fixtures\CategoryFixture;
use Database\Fixtures\Samples\CertificationSamples;
use Database\Fixtures\SessionFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\StaticSettings;

/**
 * The warning before a certification expires (docs/design.md CERT-8, D150, MIG-23, P6): the daily job
 * announces `certification.expiring` when renewal opens and again 14 days before the end, and
 * `certification.expired` the day after the end, each once for a period however often it runs; a run after
 * missed days announces the moment then current; a renewal starts a period with moments of its own; a
 * revoked holding, one that never expires and one brought in with its moments passed tell nobody; and the
 * holder is told the certification's days and its refresher program with the next session, or that none is
 * scheduled. A holding's answer names its refresher and that class.
 */
final class CertificationExpiryTest extends CertificationsTestCase
{
    /** The figures of the certification most tests use: a period of 60 days, renewal open for its last 30, renewable for 20 days after. */
    private const array FIGURES = ['validityDays' => 60, 'renewalOpensDays' => 30, 'renewableDaysAfterExpiry' => 20];

    public function test_each_moment_is_announced_once_on_its_day(): void
    {
        $start = CarbonImmutable::now();
        $admin = $this->keeper();
        $person = $this->people->person();
        $holding = $this->grant($admin['headers'], $person, $this->certification($admin['headers'], self::FIGURES))->assertStatus(200);
        $holdingId = (string) $holding->json('id');
        $told = fn (): array => [count($this->announcedFor(HookName::CertificationExpiring, $holdingId)), count($this->announcedFor(HookName::CertificationExpired, $holdingId))];

        $this->runOn($start, 29);
        $this->assertSame([0, 0], $told(), 'Renewal opens on the 31st day.');
        $this->runOn($start, 30);
        $this->assertSame([1, 0], $told());
        $this->runOn($start, 30);
        $this->assertSame([1, 0], $told(), 'A run tried again announces nothing.');
        $this->runOn($start, 45);
        $this->assertSame([1, 0], $told());
        $this->runOn($start, 46);
        $this->assertSame([2, 0], $told(), 'Fourteen days before the end, the last day counted.');
        $this->runOn($start, 59);
        $this->assertSame([2, 0], $told());
        $this->runOn($start, 60);
        $this->assertSame([2, 1], $told());
        $this->runOn($start, 61);
        $this->runOn($start, 80);
        $this->assertSame([2, 1], $told(), 'A lapsed holding is told nothing.');

        $about = ['personId' => $person->public_id, 'certificationId' => (string) $holding->json('certification.id'), 'certificationHoldingId' => $holdingId, 'certificationGrantId' => (string) $holding->json('lastGrant.id'), 'validUntil' => (string) $holding->json('validUntil')];
        $this->assertSame([$about, $about], $this->announcedFor(HookName::CertificationExpiring, $holdingId));
        $this->assertSame([[...$about, 'renewableUntil' => (string) $holding->json('renewableUntil')]], $this->announcedFor(HookName::CertificationExpired, $holdingId));
    }

    public function test_a_run_after_missed_days_announces_only_the_moment_then_current(): void
    {
        $start = CarbonImmutable::now();
        $admin = $this->keeper();
        $holdingId = (string) $this->grant($admin['headers'], $this->people->person(), $this->certification($admin['headers'], self::FIGURES))->assertStatus(200)->json('id');

        $this->runOn($start, 50);
        $this->runOn($start, 55);
        $this->runOn($start, 70);

        $this->assertCount(1, $this->announcedFor(HookName::CertificationExpiring, $holdingId), 'Renewal opening, passed over, is not announced late.');
        $this->assertCount(1, $this->announcedFor(HookName::CertificationExpired, $holdingId));
        $this->assertSame([CertificationMoments::ENDS_SOON, CertificationMoments::EXPIRED], DB::table('certification_announcements')->where('certification_grant_id', $this->grantKey($holdingId))->orderBy('id')->pluck('moment')->all());
    }

    public function test_renewal_opening_within_the_last_14_days_is_one_moment(): void
    {
        $start = CarbonImmutable::now();
        $admin = $this->keeper();
        $holdingId = (string) $this->grant($admin['headers'], $this->people->person(), $this->certification($admin['headers'], ['validityDays' => 60, 'renewalOpensDays' => 10, 'renewableDaysAfterExpiry' => 20]))->assertStatus(200)->json('id');

        $this->runOn($start, 49);
        $this->assertSame([], $this->announcedFor(HookName::CertificationExpiring, $holdingId));
        $this->runOn($start, 50);
        $this->runOn($start, 55);

        $this->assertCount(1, $this->announcedFor(HookName::CertificationExpiring, $holdingId));
    }

    public function test_a_renewal_starts_a_period_with_moments_of_its_own(): void
    {
        $start = CarbonImmutable::now();
        $admin = $this->keeper();
        $person = $this->people->person();
        $id = $this->certification($admin['headers'], [...self::FIGURES, 'renewalMethods' => ['grant']]);
        $first = $this->grant($admin['headers'], $person, $id)->assertStatus(200);
        $holdingId = (string) $first->json('id');
        $this->runOn($start, 30);
        $this->travelTo($start->addDays(31));
        $renewal = $this->grant($this->keeper()['headers'], $person, $id)->assertStatus(200);
        $this->assertNotSame($first->json('lastGrant.id'), $renewal->json('lastGrant.id'));

        $this->runOn($start, 46);
        $this->assertCount(1, $this->announcedFor(HookName::CertificationExpiring, $holdingId), 'The renewed holding is current, so the old period\'s end tells nothing.');
        $this->runOn($start, 89);
        $this->runOn($start, 90);

        $announced = $this->announcedFor(HookName::CertificationExpiring, $holdingId);
        $this->assertSame([$first->json('lastGrant.id'), $renewal->json('lastGrant.id')], array_column($announced, 'certificationGrantId'));
        $this->assertSame($renewal->json('validUntil'), $announced[1]['validUntil']);
    }

    public function test_a_revoked_holding_and_one_that_never_expires_are_told_nothing(): void
    {
        $start = CarbonImmutable::now();
        $admin = $this->keeper();
        $revoked = (string) $this->grant($admin['headers'], $this->people->person(), $this->certification($admin['headers'], self::FIGURES))->assertStatus(200)->json('id');
        $this->callOperationFromRead('POST', '/api/v1/certificationHoldings/'.$revoked.'/revoke', ['reason' => 'Unsafe use.'], $admin['headers'])->assertStatus(200);
        $forever = (string) $this->grant($admin['headers'], $this->people->person(), $this->certification($admin['headers']))->assertStatus(200)->json('id');

        foreach ([30, 46, 60] as $day) {
            $this->runOn($start, $day);
        }

        foreach ([$revoked, $forever] as $holdingId) {
            $this->assertSame([], $this->announcedFor(HookName::CertificationExpiring, $holdingId));
            $this->assertSame([], $this->announcedFor(HookName::CertificationExpired, $holdingId));
        }
    }

    public function test_a_holding_brought_in_with_its_moments_passed_tells_nobody_of_them(): void
    {
        $start = CarbonImmutable::now();
        $admin = $this->keeper();
        $certification = $this->stored(Certification::class)->where('public_id', $this->certification($admin['headers'], self::FIGURES))->sole();
        // Brought in today: one whose period ended 11 days ago, and one whose last 14 days began 4 days ago.
        $expired = $this->broughtIn($this->people->person(), $certification, $this->day(-70));
        $endsSoon = $this->broughtIn($this->people->person(), $certification, $this->day(-50));

        $this->runOn($start, 0);
        $this->runOn($start, 9);
        $this->assertSame([], $this->announcedFor(HookName::CertificationExpired, $endsSoon));
        $this->runOn($start, 10);

        $this->assertSame([], $this->announcedFor(HookName::CertificationExpiring, $expired));
        $this->assertSame([], $this->announcedFor(HookName::CertificationExpired, $expired));
        $this->assertSame([], $this->announcedFor(HookName::CertificationExpiring, $endsSoon));
        $this->assertCount(1, $this->announcedFor(HookName::CertificationExpired, $endsSoon), 'The end that comes after the holding was brought in is announced.');
    }

    public function test_the_holder_is_told_the_days_and_the_refresher_with_its_next_class(): void
    {
        $start = CarbonImmutable::now();
        $admin = $this->keeper();
        $person = $this->people->person();
        $withClass = $this->program();
        $withoutClass = $this->program();
        $class = $this->app->make(SessionFixture::class)->event('Class', [$this->app->make(CategoryFixture::class)->category()], new SessionPlaceInput(SessionPlaceType::Online, onlineLink: 'https://meet.example.org/refresher'), $start->addDays(40)->setTime(14, 0)->toDateTimeImmutable(), ['programId' => $withClass]);
        $name = CertificationSamples::CERTIFICATIONS['laserCutter'][0].' '.$this->ids->next()->value;
        $holding = $this->grant($admin['headers'], $person, $this->certification($admin['headers'], [...self::FIGURES, 'name' => $name, 'refresherProgramId' => $withClass]))->assertStatus(200);
        $noClass = $this->grant($admin['headers'], $person, $this->certification($admin['headers'], [...self::FIGURES, 'refresherProgramId' => $withoutClass]))->assertStatus(200);
        $noProgram = $this->grant($admin['headers'], $person, $this->certification($admin['headers'], self::FIGURES))->assertStatus(200);
        $catalogue = $this->app->make(NotificationCatalogue::class);
        $frontend = 'https://members.example.org';
        $receivers = $this->receivers($frontend);

        $this->assertSame([CertificationNotices::EXPIRING], array_map(static fn (NotificationEntry $entry): string => $entry->key, $catalogue->ofHook(HookName::CertificationExpiring)));
        $this->assertSame([CertificationNotices::EXPIRED], array_map(static fn (NotificationEntry $entry): string => $entry->key, $catalogue->ofHook(HookName::CertificationExpired)));
        $expiring = $catalogue->find(CertificationNotices::EXPIRING);
        $expired = $catalogue->find(CertificationNotices::EXPIRED);
        $this->assertNotNull($expiring);
        $this->assertNotNull($expired);
        $this->assertFalse($expiring->canBeTurnedOff);
        $this->assertFalse($expired->canBeTurnedOff);

        $this->runOn($start, 30);
        $hook = $this->announcedFor(HookName::CertificationExpiring, (string) $holding->json('id'))[0];
        $targets = $receivers->getTargets($expiring, $this->hook(HookName::CertificationExpiring, $hook));
        $this->assertCount(1, $targets);
        $this->assertSame($name, $targets[0]->parameters['certification']);
        $this->assertSame(CarbonImmutable::createFromFormat('!Y-m-d', (string) $holding->json('validUntil'))?->format('l, F j, Y'), $targets[0]->parameters['expiresOn']);
        $this->assertStringStartsWith('To renew it, take the refresher program ', $targets[0]->parameters['refresher']);
        $this->assertStringEndsWith(': '.$frontend.'/sessions/'.$class->public_id, $targets[0]->parameters['refresher']);
        $noClassHook = $this->announcedFor(HookName::CertificationExpiring, (string) $noClass->json('id'))[0];
        $this->assertStringEndsWith('No class of that program is scheduled yet.', $receivers->getTargets($expiring, $this->hook(HookName::CertificationExpiring, $noClassHook))[0]->parameters['refresher']);
        $noProgramHook = $this->announcedFor(HookName::CertificationExpiring, (string) $noProgram->json('id'))[0];
        $this->assertSame('Ask an admin how to renew it.', $receivers->getTargets($expiring, $this->hook(HookName::CertificationExpiring, $noProgramHook))[0]->parameters['refresher']);
        $this->assertSame([], $receivers->getTargets($expired, $this->hook(HookName::CertificationExpired, $hook)), 'A holding that has not expired is not told it has.');

        $this->runOn($start, 60);
        $expiredHook = $this->announcedFor(HookName::CertificationExpired, (string) $holding->json('id'))[0];
        $told = $receivers->getTargets($expired, $this->hook(HookName::CertificationExpired, $expiredHook));
        $this->assertCount(1, $told);
        $this->assertSame(CarbonImmutable::createFromFormat('!Y-m-d', (string) $holding->json('renewableUntil'))?->format('l, F j, Y'), $told[0]->parameters['renewBy']);
        $this->assertStringEndsWith('No class of that program is scheduled yet.', $told[0]->parameters['refresher'], 'The class has started, so none is coming.');
    }

    public function test_a_holder_is_told_nothing_once_the_holding_is_revoked_or_renewed(): void
    {
        $start = CarbonImmutable::now();
        $admin = $this->keeper();
        $id = $this->certification($admin['headers'], [...self::FIGURES, 'renewalMethods' => ['grant']]);
        $renewed = $this->grant($admin['headers'], $this->people->person(), $id)->assertStatus(200);
        $revoked = $this->grant($admin['headers'], $this->people->person(), $id)->assertStatus(200);
        $this->runOn($start, 30);
        $admin = $this->keeper();
        $this->grant($admin['headers'], (string) $renewed->json('person.id'), $id)->assertStatus(200);
        $this->callOperationFromRead('POST', '/api/v1/certificationHoldings/'.$revoked->json('id').'/revoke', ['reason' => 'Unsafe use.'], $admin['headers'])->assertStatus(200);
        $receivers = $this->app->make(HolderOfCertificationMoment::class);
        $expiring = $this->app->make(NotificationCatalogue::class)->find(CertificationNotices::EXPIRING);
        $this->assertNotNull($expiring);

        foreach ([$renewed, $revoked] as $holding) {
            $hook = $this->announcedFor(HookName::CertificationExpiring, (string) $holding->json('id'))[0];
            $this->assertSame([], $receivers->getTargets($expiring, $this->hook(HookName::CertificationExpiring, $hook)));
        }
    }

    public function test_a_holdings_answer_names_its_refresher_and_the_next_class(): void
    {
        $start = CarbonImmutable::now();
        $admin = $this->keeper();
        $program = $this->program();
        $class = $this->app->make(SessionFixture::class)->event('Class', [$this->app->make(CategoryFixture::class)->category()], new SessionPlaceInput(SessionPlaceType::Online, onlineLink: 'https://meet.example.org/refresher'), $start->addDays(5)->toDateTimeImmutable(), ['programId' => $program]);
        $person = $this->people->person();

        $holding = $this->grant($admin['headers'], $person, $this->certification($admin['headers'], ['refresherProgramId' => $program]))->assertStatus(200);
        $plain = $this->grant($admin['headers'], $person, $this->certification($admin['headers']))->assertStatus(200);

        $this->assertSame($program, $holding->json('refresher.program.id'));
        $this->assertSame($class->public_id, $holding->json('refresher.nextSession.id'));
        $this->assertNotNull($holding->json('refresher.nextSession.startsAt'));
        $this->assertNull($plain->json('refresher'));
        $this->assertSame($class->public_id, $this->callOperation('GET', '/api/v1/certificationHoldings/'.$holding->json('id'), null, $admin['headers'])->assertStatus(200)->json('refresher.nextSession.id'));
        // The list is in the order the database sorts names in, which is not the order PHP compares them in, so the holding is found by its id.
        $listed = array_values(array_filter((array) $this->callOperation('GET', $this->holdingsOf($person), null, $admin['headers'])->assertStatus(200)->json('items'), static fn (mixed $item): bool => is_array($item) && ($item['id'] ?? null) === $holding->json('id')));
        $this->assertCount(1, $listed);
        $this->assertSame($class->public_id, $listed[0]['refresher']['nextSession']['id'] ?? null);
    }

    public function test_the_job_is_scheduled_daily_and_may_be_scheduled_by_a_person(): void
    {
        $this->assertContains(AnnounceCertificationMoments::class, $this->app->make(SchedulableJobs::class)->all());
        $start = CarbonImmutable::now();
        $admin = $this->keeper();
        $holdingId = (string) $this->grant($admin['headers'], $this->people->person(), $this->certification($admin['headers'], self::FIGURES))->assertStatus(200)->json('id');
        $this->travelTo($start->addDays(30));

        $this->app->call([new AnnounceCertificationMoments, 'handle']);

        $this->assertCount(1, $this->announcedFor(HookName::CertificationExpiring, $holdingId));
    }

    /**
     * Run the announcement on a day some days after a start.
     *
     * @param  CarbonImmutable  $start  The start.
     * @param  int  $days  How many days on.
     */
    private function runOn(CarbonImmutable $start, int $days): void
    {
        $this->travelTo($start->addDays($days));
        $this->app->make(CertificationMoments::class)->announce();
    }

    /**
     * The receivers of the notices, reading the settings' defaults, with the first-party frontend on file at
     * an origin.
     *
     * @param  string  $frontend  The frontend's origin.
     */
    private function receivers(string $frontend): HolderOfCertificationMoment
    {
        $this->app->make(MarkedFrontends::class)->onFile($frontend);
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }

        return $this->app->make(HolderOfCertificationMoment::class, ['settings' => new StaticSettings($values)]);
    }

    /**
     * What each hook of a name announced about one holding said, in order.
     *
     * @param  HookName  $name  The hook.
     * @param  string  $holdingId  The holding's id.
     * @return list<array<string, mixed>>
     */
    private function announcedFor(HookName $name, string $holdingId): array
    {
        return array_values(array_filter($this->announced($name), static fn (array $about): bool => ($about['certificationHoldingId'] ?? null) === $holdingId));
    }

    /**
     * The row key of a holding's last grant.
     *
     * @param  string  $holdingId  The holding's id.
     */
    private function grantKey(string $holdingId): int
    {
        $holding = $this->stored(CertificationHolding::class)->where('public_id', $holdingId)->sole();

        return (int) $this->stored(CertificationGrant::class)->where('certification_holding_id', $holding->id)->max('id');
    }

    /**
     * A holding brought in as an import brings it: recorded now, its period starting on an earlier day.
     *
     * @param  Person  $person  The holder.
     * @param  Certification  $certification  The certification.
     * @param  string  $startsOn  The first day of its period, `Y-m-d`.
     * @return string The holding's id.
     */
    private function broughtIn(Person $person, Certification $certification, string $startsOn): string
    {
        return DB::transaction(static function () use ($person, $certification, $startsOn): string {
            $holding = new CertificationHolding(['person_id' => $person->id, 'certification_id' => $certification->id, 'revoked_at' => null, 'revoked_by_person_id' => null, 'revocation_reason' => null]);
            $holding->save();
            (new CertificationGrant(['certification_holding_id' => $holding->id, 'method' => GrantMethod::Import, 'granted_by_person_id' => null, 'session_id' => null, 'note' => null, 'granted_at' => CarbonImmutable::now(), 'period_starts_on' => $startsOn]))->save();

            return $holding->public_id;
        });
    }

    /**
     * A hook as the outbox hands it to a listener, with what it was announced about.
     *
     * @param  HookName  $name  The hook.
     * @param  array<string, mixed>  $about  What it was announced about.
     */
    private function hook(HookName $name, array $about): HookAnnouncement
    {
        /** @var array<string, string> $ids */
        $ids = array_filter($about, static fn (mixed $value): bool => is_string($value));

        return new HookAnnouncement($this->ids->next(), $name, HookAnnouncement::VERSION, new \DateTimeImmutable, $ids, [], [], null, null, null);
    }
}
