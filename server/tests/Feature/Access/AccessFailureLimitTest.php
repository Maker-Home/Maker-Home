<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Events\EventPlaceType;
use App\Enums\RateLimits\SecurityEventType;
use App\Enums\WorkingTable;
use App\Http\Requests\Hardware\SetHardwareLocationRequest;
use App\Http\Requests\Tools\CreateToolRequest;
use App\Models\Areas\Area as Place;
use App\Models\Badges\BadgeEnrollment;
use App\Models\Events\Event;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Services\Audit\WorkingStore;
use App\Services\Badges\BadgeEnrollments;
use App\Services\Courses\Courses;
use App\Services\Events\EventBook;
use App\Services\Registrations\ClassPasses;
use App\Support\EventGround\EventAccess;
use App\Support\Events\EventPlaceInput;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Registrations\ClassPassText;
use Carbon\CarbonImmutable;
use Database\Fixtures\AccessCardFixture;
use Database\Fixtures\CourseFixture;
use Database\Fixtures\EventCategoryFixture;
use Database\Fixtures\EventFixture;
use Database\Fixtures\RegistrationFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Badges\PhoneKey;
use Tests\Support\TableText;

/**
 * The access check's failure limit (docs/design.md SEC-7, SEC-28, SEC-63, ACC-8, ACC-13), the clock
 * stopped: a check whose credential belongs to nobody is a failure of the calling key, in every way it
 * can belong to nobody, a text of the shape a printed code had among them, and a check refused for a person's standing, their phone's code, a key's
 * demonstration, a place out of service, a certification missing or a class pass outside its window never is. Forty failures in a minute from one reader hold that reader alone: every check
 * from it, a member's good code included, is answered `overLimit` with the seconds to the minute's end and
 * recorded nowhere, while another reader is answered as ever; a known code between unknown ones clears
 * nothing; the reader is free when the minute ends and held one minute again on reaching the number
 * again; thirty-nine leave a member let in; sixty checks a minute is the reader's number of calls; and
 * reaching the number writes one security event naming the class and the key, and nothing of a code.
 */
final class AccessFailureLimitTest extends AccessTestCase
{
    /** @var array<string, string> The headers of the key the last check by {@see checked()} was made with. */
    private array $lastKey = [];

    /**
     * The ways a check can end, each with its reason and whether it is a failure.
     *
     * @return array<string, array{string, string, bool}>
     */
    public static function outcomes(): array
    {
        return [
            'text that is no code' => ['noCode', 'credentialUnknown', true],
            'a code never made' => ['neverMade', 'credentialUnknown', true],
            'a text that was a printed code' => ['formerPrintedCode', 'credentialUnknown', true],
            'a type the reader does not read' => ['otherType', 'credentialUnknown', true],
            'suspended' => ['suspended', 'suspended', false],
            'no membership' => ['nonmember', 'noMembership', false],
            'joining not finished' => ['pending', 'membershipPending', false],
            'dues not paid' => ['lapsed', 'membershipLapsed', false],
            'a badge code run out' => ['badgeExpired', 'badgeExpired', false],
            'a badge code used already' => ['badgeReplayed', 'badgeReplayed', false],
            'a key in a demonstration' => ['demonstration', 'keyInDemonstration', false],
            'a tool out of service' => ['outOfService', 'outOfService', false],
            'a certification missing' => ['certificationMissing', 'certificationMissing', false],
            'a class pass before its window' => ['passNotValidNow', 'passNotValidNow', false],
        ];
    }

    #[DataProvider('outcomes')]
    public function test_a_credential_that_belongs_to_nobody_is_a_failure_and_any_other_refusal_is_not(string $outcome, string $reason, bool $fails): void
    {
        $this->freezeTime();
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::AccessCheck), 1);
        $admin = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage, Area::Certifications->value => Level::Manage]);
        $reader = $this->setUpReader($admin['headers']);
        $member = $this->codeOf($this->states->inGoodStanding());

        $answered = match ($outcome) {
            'noCode' => $this->checked('not a code at all', $reader['headers']),
            'neverMade' => $this->checked($this->newCode(), $reader['headers']),
            'formerPrintedCode' => $this->checked($this->formerPrintedCode(), $reader['headers']),
            'otherType' => $this->checked($this->cardNumberOf($this->states->inGoodStanding()), $this->reader()),
            'suspended' => $this->checked($this->codeOf($this->states->suspended()), $reader['headers']),
            'nonmember' => $this->checked($this->codeOf($this->states->nonmember()), $reader['headers']),
            'pending' => $this->checked($this->codeOf($this->states->pending()), $reader['headers']),
            'lapsed' => $this->checked($this->codeOf($this->states->lapsed()), $reader['headers']),
            'badgeExpired' => $this->checked($this->badgeOf($this->states->inGoodStanding(), 16), $reader['headers']),
            'badgeReplayed' => $this->replayed($reader['headers']),
            'demonstration' => $this->inDemonstration($reader, $admin['headers'], $member),
            'outOfService' => $this->atToolOutOfService($reader['id'], $admin['headers'], $member, $reader['headers']),
            'certificationMissing' => $this->uncertifiedAtTool($reader['id'], $admin['headers'], $member, $reader['headers']),
            'passNotValidNow' => $this->passBeforeItsWindow($reader['id'], $admin['headers'], $reader['headers']),
            default => $this->fail("No way to make the outcome {$outcome}."),
        };

        $this->assertSame($reason, $answered, 'The check is refused for this reason.');
        $as = $outcome === 'otherType' ? $this->lastKey : $reader['headers'];
        if ($outcome === 'demonstration') {
            $this->callOperationFromRead('POST', '/api/v1/hardware/'.$reader['id'].'/endDemonstration', headers: $admin['headers'])->assertStatus(200);
        }
        $after = $this->check($member, $as);
        $this->assertSame($fails ? 429 : 200, $after->getStatusCode(), $fails ? 'A credential that belongs to nobody is a failure of the key.' : 'A refusal for a real credential is never a failure.');
    }

    public function test_forty_unknown_codes_hold_that_reader_alone_until_the_minute_ends_and_again_on_reaching_it_again(): void
    {
        $this->freezeTime();
        $this->assertSame(40, $this->settings->integer(RateLimitSettings::failuresPerMinute(RateLimitClass::AccessCheck)), 'The door\'s failure number.');
        $admin = $this->admin();
        $front = $this->setUpReader($admin['headers']);
        $back = $this->setUpReader($admin['headers']);
        $person = $this->states->inGoodStanding('Sample Member One');
        $member = $this->codeOf($person);
        $sent = [];

        foreach (range(1, 40) as $scan) {
            $sent[] = $code = $this->newCode();
            $this->assertSame('credentialUnknown', $this->check($code, $front['headers'])->assertStatus(200)->json('reason'));
            if ($scan === 10) {
                $this->check($member, $front['headers'])->assertStatus(200)->assertJsonPath('allowed', true);
            }
        }
        $before = $this->lastRecord();
        $wait = (string) (60 - CarbonImmutable::now()->getTimestamp() % 60);
        foreach ([$member, $this->newCode()] as $code) {
            $held = $this->check($code, $front['headers'])->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
            $this->assertSame($wait, $held->headers->get('Retry-After'), 'The wait is the seconds to the end of the minute.');
        }
        $this->assertSame([], $this->recordsAfter($before), 'A held check is recorded nowhere.');
        $sent[] = $again = $this->codeOf($person);
        $this->check($again, $back['headers'])->assertStatus(200)->assertJsonPath('allowed', true);

        $events = $this->reachedOf($front['id']);
        $this->assertSame(1, $events, 'Reaching the number is written once, naming the class and the key.');
        foreach ([...$sent, $member] as $code) {
            $this->assertFalse(TableText::anyHolds([WorkingTable::SecurityEvents->value], $code), 'No security event holds a code.');
        }
        $this->assertFalse(TableText::anyHolds([WorkingTable::SecurityEvents->value], 'Sample Member One'));

        // Two minutes on, so the reader's calls of the first minute no longer count toward its calls a minute.
        $this->travelTo(CarbonImmutable::now()->addMinutes(2)->startOfMinute());
        $this->check($this->codeOf($person), $front['headers'])->assertStatus(200)->assertJsonPath('allowed', true);
        foreach (range(1, 40) as $scan) {
            $this->check($this->newCode(), $front['headers'])->assertStatus(200);
        }
        $this->check($member, $front['headers'])->assertStatus(429)->assertHeader('Retry-After', '60');
        $this->assertSame(2, $this->reachedOf($front['id']), 'Reaching it again in a new minute is written again.');
    }

    public function test_thirty_nine_unknown_codes_leave_a_member_let_in(): void
    {
        $this->freezeTime();
        $reader = $this->reader();
        foreach (range(1, 39) as $scan) {
            $this->check($this->newCode(), $reader)->assertStatus(200);
        }

        $this->check($this->codeOf($this->states->inGoodStanding()), $reader)->assertStatus(200)->assertJsonPath('allowed', true);
    }

    public function test_sixty_checks_a_minute_from_one_key_and_the_sixty_first_is_over_the_limit(): void
    {
        $this->freezeTime();
        $this->assertSame(60, $this->settings->integer(RateLimitSettings::perSource(RateLimitClass::AccessCheck)), 'The door\'s number of calls.');
        $reader = $this->reader();
        $member = $this->codeOf($this->states->inGoodStanding());
        foreach (range(1, 60) as $check) {
            $this->assertSame(200, $this->check($member, $reader)->getStatusCode(), "Check {$check} is answered.");
        }

        $this->check($member, $reader)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->check($member, $this->reader())->assertStatus(200);
    }

    /**
     * Check a credential once and give the reason.
     *
     * @param  string  $credential  What was scanned.
     * @param  array<string, string>  $as  The caller's headers.
     */
    private function checked(string $credential, array $as): string
    {
        $this->lastKey = $as;

        return (string) $this->check($credential, $as)->assertStatus(200)->json('reason');
    }

    /**
     * Check a badge's code twice, the second answered as used already, and give its reason.
     *
     * @param  array<string, string>  $as  The caller's headers.
     */
    private function replayed(array $as): string
    {
        $code = $this->badgeOf($this->states->inGoodStanding(), 1);
        $this->check($code, $as)->assertStatus(200)->assertJsonPath('allowed', true);

        return $this->checked($code, $as);
    }

    /**
     * Put a reader in a demonstration, check a member's code from it and give the reason.
     *
     * @param  array{id: string, key: string, headers: array<string, string>}  $reader  The reader.
     * @param  array<string, string>  $admin  The admin's headers.
     * @param  string  $member  A member's code.
     */
    private function inDemonstration(array $reader, array $admin, string $member): string
    {
        $endsAt = CarbonImmutable::now('UTC')->addMinutes(20)->format('Y-m-d\TH:i:s\Z');
        $this->callOperationFromRead('POST', '/api/v1/hardware/'.$reader['id'].'/startDemonstration', ['name' => 'frontDoor', 'endsAt' => $endsAt], $admin)->assertStatus(200);

        return $this->checked($member, $reader['headers']);
    }

    /**
     * Locate a reader at a tool marked out of service, check a member's code from it and give the reason.
     *
     * @param  string  $readerId  The reader's id.
     * @param  array<string, string>  $admin  The admin's headers.
     * @param  string  $member  A member's code.
     * @param  array<string, string>  $as  The reader's headers.
     */
    private function atToolOutOfService(string $readerId, array $admin, string $member, array $as): string
    {
        $tool = $this->toolAt($readerId, $admin);
        $this->callOperationFromRead('POST', '/api/v1/tools/'.$tool.'/takeOutOfService', ['reason' => 'Lens cleaning'], $admin)->assertStatus(200);

        return $this->checked($member, $as);
    }

    /**
     * Locate a reader at a tool that asks a certification the member does not hold, check the member's
     * code from it and give the reason.
     *
     * @param  string  $readerId  The reader's id.
     * @param  array<string, string>  $admin  The admin's headers.
     * @param  string  $member  A member's code.
     * @param  array<string, string>  $as  The reader's headers.
     */
    private function uncertifiedAtTool(string $readerId, array $admin, string $member, array $as): string
    {
        $tool = $this->toolAt($readerId, $admin);
        $certification = (string) $this->callOperation('POST', '/api/v1/certifications', ['name' => 'Certification '.$this->ids->next()->value], $admin)->assertStatus(201)->json('id');
        $this->callOperationFromRead('PUT', '/api/v1/tools/'.$tool.'/requirements', ['certificationIds' => [$certification]], $admin)->assertStatus(200);

        return $this->checked($member, $as);
    }

    /**
     * A tool made through the operation, with the reader located at it.
     *
     * @param  string  $readerId  The reader's id.
     * @param  array<string, string>  $admin  The admin's headers.
     * @return string The tool's id.
     */
    private function toolAt(string $readerId, array $admin): string
    {
        $tool = (string) $this->callOperation('POST', '/api/v1/tools', ['name' => 'Tool '.$this->ids->next()->value], $admin)->assertStatus(201)->json('id');
        $this->callOperationFromRead('PUT', '/api/v1/hardware/'.$readerId.'/location', ['type' => 'tool', 'id' => $tool], $admin)->assertStatus(200);
        $this->app->forgetInstance(CreateToolRequest::class);
        $this->app->forgetInstance(SetHardwareLocationRequest::class);

        return $tool;
    }

    /**
     * Locate a reader at an area that a class opens three hours from now, check the pass of a nonmember
     * registered for it from that reader before the class's window opens and give the reason.
     *
     * @param  string  $readerId  The reader's id.
     * @param  array<string, string>  $admin  The admin's headers.
     * @param  array<string, string>  $as  The reader's headers.
     */
    private function passBeforeItsWindow(string $readerId, array $admin, array $as): string
    {
        $areaId = (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value], $admin)->assertStatus(201)->json('id');
        $this->callOperationFromRead('PUT', '/api/v1/hardware/'.$readerId.'/location', ['type' => 'area', 'id' => $areaId], $admin)->assertStatus(200);
        $area = $this->stored(Place::class)->where('public_id', $areaId)->firstOrFail();
        $course = $this->app->make(CourseFixture::class)->withTwoPrices(0, 0, 0, 8);
        $courseId = ($this->app->make(Courses::class)->find($course->public_id) ?? throw new \LogicException('The course is on record.'))->id;
        $start = CarbonImmutable::now()->utc()->addHours(3)->startOfMinute();
        $event = $this->app->make(EventFixture::class)->event('Sample class', [$this->app->make(EventCategoryFixture::class)->category()], new EventPlaceInput(EventPlaceType::Elsewhere, words: 'Sample bench'), $start->toDateTimeImmutable(), ['courseId' => $courseId, 'agreementsAsked' => false]);
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->setAccess($event, new EventAccess([$area->id], [], 900, 900, false)));
        $nonmember = $this->people->person();
        $this->signedAgreements->current($nonmember);
        $registration = $this->app->make(RegistrationFixture::class)->byAdmin($event, $nonmember, $this->people->person());
        $text = ClassPassText::parse('mhp_'.substr($this->ids->next()->value.$this->ids->next()->value, 0, 43)) ?? throw new \LogicException('The text has the shape of a pass.');
        $this->app->make(ClassPasses::class)->issueKnown($registration, $text);

        return $this->checked($text->text(), $as);
    }

    /**
     * The number of an access card assigned to a person.
     *
     * @param  Person  $person  Whose it is.
     */
    private function cardNumberOf(Person $person): string
    {
        $cards = $this->app->make(AccessCardFixture::class);
        $number = $cards->newNumber();
        $cards->assign($person, $number);

        return $number;
    }

    /**
     * A badge's code of a phone enrolled for a person, made some seconds before now.
     *
     * @param  Person  $person  Whose it is.
     * @param  int  $secondsAgo  How long ago it was made.
     */
    private function badgeOf(Person $person, int $secondsAgo): string
    {
        $key = PhoneKey::make();
        $enrollment = $this->app->make(BadgeEnrollments::class)->enroll($person, $key->publicKey(), 'Sample phone');
        $this->assertInstanceOf(BadgeEnrollment::class, $enrollment);

        return $key->code($person->public_id, $enrollment->public_id, CarbonImmutable::now()->getTimestamp() - $secondsAgo);
    }

    /**
     * How many times reaching the access check's failure number is written for a reader's key.
     *
     * @param  string  $hardwareId  The reader's id.
     */
    private function reachedOf(string $hardwareId): int
    {
        $hardware = $this->stored(Hardware::class)->where('public_id', $hardwareId)->sole();
        $key = $this->stored(IntegrationKey::class)->where('hardware_id', $hardware->id)->whereNull('revoked_at')->sole();

        return (int) $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)
            ->where('type', SecurityEventType::FailureLimitReached->value)->where('rate_limit_class', RateLimitClass::AccessCheck->value)
            ->where('counted_by', 'key')->where('subject', $key->public_id)->sum('count');
    }
}
