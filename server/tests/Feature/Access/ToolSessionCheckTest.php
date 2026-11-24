<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Contracts\Memberships\Memberships;
use App\Contracts\People\Suspensions;
use App\Enums\Access\AccessReason;
use App\Enums\Access\ToolSessionEndReason;
use App\Enums\Access\ToolSessionMode;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Access\AccessRecord;
use App\Models\Access\ToolSession;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\ActedBy;
use App\Support\Memberships\NewMembership;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\MembershipFixture;

/**
 * The access check at a tool with its sessions (docs/design.md ACC-9, ACC-2 step 3, ACC-3, ACC-8), end to
 * end through `POST /access/check`, the clock stopped. Opening: an allowed check from hardware at a tool
 * opens a session in the tool's mode for its time and answers its id and seconds; at an area, from a key
 * with no hardware and from a person's token none opens and the answer is as before; a refused check and a
 * check in a demonstration open none. A second scan: on and off, the holder at the reader that opened it
 * scans off, asking no decider, so a holder suspended meanwhile still scans off, answered `sessionEnded`
 * and never allowed, recorded with that reason, no failure of the key; on only, the holder
 * extends it by the tool's time as it stands, and a refused extension leaves it as it was; anyone else,
 * and the holder at another reader of the tool, is refused `inUse`; out of service comes before in use; a
 * credential that is nobody's at a tool in use is unknown. The limit: a session past it reads ended by
 * its time, not reported, the tool is free again, and its in use and its hardware's session follow the
 * clock.
 */
final class ToolSessionCheckTest extends ToolSessionsTestCase
{
    public function test_an_allowed_check_at_a_tool_opens_a_session_in_its_mode_for_its_time(): void
    {
        $tool = $this->tool(['sessionMode' => 'onOnly', 'sessionSeconds' => 900]);
        $reader = $this->readerAt($tool);
        $person = $this->states->inGoodStanding('Sample Member One');

        $answer = $this->scan($person, $reader)->assertJsonPath('allowed', true)->assertJsonPath('line1', 'Sample Member One')->assertJsonPath('seconds', 900);

        $session = $this->storedSession((string) $answer->json('sessionId'));
        $this->assertSame(22, strlen($session->public_id));
        $this->assertSame([ToolSessionMode::OnOnly, $person->id, $this->toolOf($tool)->id, $this->lastRecord()], [$session->mode, $session->person_id, $session->tool_id, $session->opened_by_access_record_id]);
        $this->assertTrue($session->started_at->equalTo(CarbonImmutable::now()));
        $this->assertTrue($session->ends_by->equalTo(CarbonImmutable::now()->addSeconds(900)));
        $this->assertNull($session->ended_at);
        $this->assertTrue($this->log->has('info', 'Tool session opened'));
    }

    public function test_no_session_opens_at_an_area_from_a_key_with_no_hardware_or_from_a_persons_token(): void
    {
        $area = (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value], $this->manager['headers'])->assertStatus(201)->json('id');
        $person = $this->states->inGoodStanding();
        $before = $this->sessionCount();

        foreach ([$this->readerAt($area, 'area')['headers'], $this->reader(), $this->manager['headers']] as $caller) {
            $this->check($this->codeOf($person), $caller)->assertStatus(200)->assertJsonPath('allowed', true)->assertJsonPath('sessionId', '')->assertJsonPath('seconds', 0);
        }

        $this->assertSame($before, $this->sessionCount());
    }

    public function test_a_refused_check_and_a_check_in_a_demonstration_open_no_session(): void
    {
        $tool = $this->tool();
        $reader = $this->readerAt($tool);
        $before = $this->sessionCount();

        $this->scan($this->states->lapsed(), $reader)->assertJsonPath('reason', 'membershipLapsed')->assertJsonPath('sessionId', '')->assertJsonPath('seconds', 0);
        $this->callOperationFromRead('POST', '/api/v1/hardware/'.$reader['id'].'/startDemonstration', ['name' => 'frontDoor', 'endsAt' => CarbonImmutable::now('UTC')->addMinutes(20)->format('Y-m-d\TH:i:s\Z')], $this->manager['headers'])->assertStatus(200);
        $this->scan($this->states->inGoodStanding(), $reader)->assertJsonPath('reason', 'keyInDemonstration')->assertJsonPath('sessionId', '');

        $this->assertSame($before, $this->sessionCount());
    }

    public function test_the_holder_scans_off_a_tool_that_runs_on_and_off_and_is_told_how_long_it_ran(): void
    {
        $reader = $this->readerAt($this->tool());
        $person = $this->states->inGoodStanding('Sample Member One');
        $id = (string) $this->scan($person, $reader)->assertJsonPath('seconds', 14400)->json('sessionId');
        $this->travel(72)->minutes();

        $answer = $this->scan($person, $reader);

        $this->assertSame([false, 'sessionEnded', 'Session ended', '1 h 12 min', $id, 0], [$answer->json('allowed'), $answer->json('reason'), $answer->json('line1'), $answer->json('line2'), $answer->json('sessionId'), $answer->json('seconds')], 'A scan off never says allowed.');
        $session = $this->storedSession($id);
        $this->assertSame(ToolSessionEndReason::ScannedOff, $session->end_reason);
        $this->assertTrue($session->ended_at?->equalTo(CarbonImmutable::now()));
        $this->assertTrue($session->end_reported_at?->equalTo(CarbonImmutable::now()));
        $this->assertSame($this->lastRecord(), $session->ended_by_access_record_id);
        $record = $this->stored(AccessRecord::class)->whereKey($this->lastRecord())->sole();
        $this->assertSame([false, AccessReason::SessionEnded, $person->id], [$record->allowed, $record->reason, $record->person_id], 'Recorded with its reason and the person, never as an allowed entry.');
        $this->assertTrue($this->log->has('info', 'Tool session ended'));
    }

    public function test_a_holder_suspended_meanwhile_still_scans_off_and_is_not_allowed(): void
    {
        $reader = $this->readerAt($this->tool());
        $person = $this->states->inGoodStanding();
        $id = (string) $this->scan($person, $reader)->json('sessionId');
        $this->app->make(Suspensions::class)->suspend($person, 'Sample suspension.', ActedBy::person($this->manager['person']));
        $this->travel(30)->seconds();

        $answer = $this->scan($person, $reader);

        $this->assertSame([false, 'sessionEnded', 'Session ended', 'Under 1 min', $id, 0], [$answer->json('allowed'), $answer->json('reason'), $answer->json('line1'), $answer->json('line2'), $answer->json('sessionId'), $answer->json('seconds')], 'Ending is taken whoever the person now is, and allows nothing.');
        $this->assertSame(ToolSessionEndReason::ScannedOff, $this->storedSession($id)->end_reason);
        $record = $this->stored(AccessRecord::class)->whereKey($this->lastRecord())->sole();
        $this->assertSame([false, AccessReason::SessionEnded], [$record->allowed, $record->reason]);
        $this->scan($person, $reader)->assertJsonPath('allowed', false)->assertJsonPath('reason', 'suspended')->assertJsonPath('sessionId', '');
    }

    public function test_a_scan_off_is_no_failure_of_the_key_and_changes_nobodys_standing(): void
    {
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::AccessCheck), 1);
        $reader = $this->readerAt($this->tool());
        $person = $this->states->inGoodStanding();

        foreach (['', 'sessionEnded', '', 'sessionEnded'] as $reason) {
            $this->scan($person, $reader)->assertStatus(200)->assertJsonPath('reason', $reason);
        }

        // Two scans off past a failure limit of one: the key is not held, and the person is let in as before.
        $this->scan($person, $reader)->assertStatus(200)->assertJsonPath('allowed', true);
    }

    public function test_the_holder_extends_a_tool_that_runs_on_only_by_its_time_as_it_stands(): void
    {
        $tool = $this->tool(['sessionMode' => 'onOnly', 'sessionSeconds' => 600]);
        $reader = $this->readerAt($tool);
        $person = $this->states->inGoodStanding();
        $id = (string) $this->scan($person, $reader)->json('sessionId');
        $this->travel(5)->minutes();
        $this->callOperationFromRead('PATCH', '/api/v1/tools/'.$tool, ['sessionSeconds' => 1200], $this->manager['headers'])->assertStatus(200);

        $this->scan($person, $reader)->assertJsonPath('allowed', true)->assertJsonPath('sessionId', $id)->assertJsonPath('seconds', 1200)->assertJsonPath('line2', 'Go ahead');

        $session = $this->storedSession($id);
        $this->assertTrue($session->ends_by->equalTo(CarbonImmutable::now()->addSeconds(1200)));
        $this->assertNull($session->ended_at);
        $this->assertSame(1, $this->stored(ToolSession::class)->where('tool_id', $this->toolOf($tool)->id)->count(), 'The same session, extended.');
    }

    public function test_a_refused_extension_leaves_the_session_to_run_to_its_own_end(): void
    {
        $tool = $this->tool(['sessionMode' => 'onOnly', 'sessionSeconds' => 86400]);
        $reader = $this->readerAt($tool);
        $person = $this->paidThroughToday();
        $id = (string) $this->scan($person, $reader)->assertJsonPath('allowed', true)->json('sessionId');
        $endsBy = $this->storedSession($id)->ends_by;
        $this->travelTo(CarbonImmutable::instance($this->app->make(MembershipDays::class)->startOf($this->app->make(MembershipFixture::class)->day(1)))->addMinute());

        $this->scan($person, $reader)->assertJsonPath('allowed', false)->assertJsonPath('reason', 'membershipLapsed')->assertJsonPath('sessionId', '')->assertJsonPath('seconds', 0);

        $session = $this->storedSession($id);
        $this->assertTrue($session->ends_by->equalTo($endsBy), 'Its limit stands.');
        $this->assertNull($session->ended_at);
    }

    public function test_an_extension_at_a_tool_marked_out_of_service_since_is_refused_and_the_session_runs_to_its_own_end(): void
    {
        $tool = $this->tool(['sessionMode' => 'onOnly', 'sessionSeconds' => 600]);
        $reader = $this->readerAt($tool);
        $person = $this->states->inGoodStanding();
        $id = (string) $this->scan($person, $reader)->json('sessionId');
        $endsBy = $this->storedSession($id)->ends_by;
        $this->callOperationFromRead('POST', '/api/v1/tools/'.$tool.'/takeOutOfService', ['reason' => 'Lens cleaning'], $this->manager['headers'])->assertStatus(200);
        $this->travel(5)->minutes();

        $this->scan($person, $reader)->assertJsonPath('allowed', false)->assertJsonPath('reason', 'outOfService')->assertJsonPath('sessionId', '')->assertJsonPath('seconds', 0);

        $session = $this->storedSession($id);
        $this->assertTrue($session->ends_by->equalTo($endsBy), 'Its limit stands.');
        $this->assertNull($session->ended_at);
        $this->travel(5)->minutes();
        $row = $this->callOperation('GET', '/api/v1/toolSessions?toolId='.$tool, headers: $this->manager['headers'])->assertStatus(200)->json('items.0');
        $this->assertIsArray($row);
        $this->assertSame([$id, false, 'timeUp'], [$row['id'], $row['open'], $row['endReason']], 'It ran to its own end.');
    }

    public function test_anyone_else_and_the_holder_at_another_reader_of_the_tool_are_refused_in_use_naming_nobody(): void
    {
        $tool = $this->tool();
        $reader = $this->readerAt($tool);
        $other = $this->readerAt($tool);
        $holder = $this->states->inGoodStanding('Sample Member One');
        $id = (string) $this->scan($holder, $reader)->json('sessionId');

        foreach ([[$this->states->inGoodStanding('Sample Member Two'), $reader], [$holder, $other]] as [$person, $at]) {
            $answer = $this->scan($person, $at);
            $this->assertSame([false, 'inUse', 'In use', 'Try again later', '', 0], [$answer->json('allowed'), $answer->json('reason'), $answer->json('line1'), $answer->json('line2'), $answer->json('sessionId'), $answer->json('seconds')]);
            $this->assertStringNotContainsString('Sample Member One', (string) $answer->getContent());
        }

        $this->assertNull($this->storedSession($id)->ended_at, 'The holder\'s session runs on.');
        $this->assertSame(1, $this->stored(ToolSession::class)->where('tool_id', $this->toolOf($tool)->id)->count());
    }

    public function test_out_of_service_comes_before_in_use_and_a_credential_of_nobody_is_unknown(): void
    {
        $tool = $this->tool();
        $reader = $this->readerAt($tool);
        $this->scan($this->states->inGoodStanding(), $reader)->assertJsonPath('allowed', true);

        $this->check($this->newCode(), $reader['headers'])->assertStatus(200)->assertJsonPath('reason', 'credentialUnknown');
        $this->callOperationFromRead('POST', '/api/v1/tools/'.$tool.'/takeOutOfService', ['reason' => 'Lens cleaning'], $this->manager['headers'])->assertStatus(200);
        $this->scan($this->states->inGoodStanding(), $reader)->assertJsonPath('reason', 'outOfService')->assertJsonPath('line2', 'Lens cleaning');
    }

    public function test_a_session_past_its_limit_reads_ended_by_its_time_and_the_tool_is_free_again(): void
    {
        $tool = $this->tool(['sessionSeconds' => 600]);
        $reader = $this->readerAt($tool);
        $person = $this->states->inGoodStanding();
        $id = (string) $this->scan($person, $reader)->json('sessionId');
        $this->travel(599)->seconds();
        $this->assertTrue($this->readTool($tool)->json('inUse'));
        $this->assertSame($id, $this->readHardware($reader['id'])->json('session.id'));
        $this->travel(1)->seconds();

        $this->assertFalse($this->readTool($tool)->json('inUse'), 'Free once its limit has come.');
        $this->assertNull($this->readHardware($reader['id'])->json('session'));
        $row = $this->callOperation('GET', '/api/v1/toolSessions?toolId='.$tool, headers: $this->manager['headers'])->assertStatus(200)->json('items.0');
        $this->assertIsArray($row);
        $this->assertSame([$id, false, 'timeUp', false, 600], [$row['id'], $row['open'], $row['endReason'], $row['endReported'], $row['seconds']]);
        $this->assertSame($row['endsAt'], $row['endedAt'], 'It ended at its limit.');
        $this->assertNull($this->storedSession($id)->ended_at, 'Nothing is written: the limit is read.');

        $again = (string) $this->scan($this->states->inGoodStanding(), $reader)->assertJsonPath('allowed', true)->json('sessionId');
        $this->assertNotSame($id, $again, 'A new scan opens a new session.');
    }

    public function test_what_a_tool_in_use_is_to_a_caller_is_in_use_for_anyone_but_its_holder(): void
    {
        $tool = $this->tool();
        $reader = $this->readerAt($tool);
        $this->signedAgreements->current($this->manager['person']);
        $this->app->make(MembershipFixture::class)->inGoodStanding(holder: $this->manager['person']);
        $this->assertSame([true, []], [$this->readTool($tool)->json('yours.allowed'), $this->readTool($tool)->json('yours.reasons')]);
        $holder = $this->states->inGoodStanding();
        $this->scan($holder, $reader)->assertJsonPath('allowed', true);

        $this->assertSame([false, ['inUse']], [$this->readTool($tool)->json('yours.allowed'), $this->readTool($tool)->json('yours.reasons')], 'In use, for a caller who does not hold it.');
        $this->scan($holder, $reader);
        $this->assertSame([true, []], [$this->readTool($tool)->json('yours.allowed'), $this->readTool($tool)->json('yours.reasons')], 'Free once scanned off.');
        $this->scan($this->manager['person'], $reader)->assertJsonPath('allowed', true);
        $this->assertTrue($this->readTool($tool)->json('yours.allowed'), 'Its holder is not told it is in use.');
    }

    /**
     * A member whose membership is paid through today, on a plan with no grace, so they lapse when the
     * organization's day ends, current in the agreement.
     */
    private function paidThroughToday(): Person
    {
        $fixture = $this->app->make(MembershipFixture::class);
        $person = $this->people->person();
        $memberships = $this->app->make(Memberships::class);
        $membership = $memberships->open(new NewMembership($person, $fixture->plan(graceDays: 0)));
        $this->assertNotInstanceOf(Refusal::class, $membership);
        $this->assertNotInstanceOf(Refusal::class, $memberships->recordPeriod($membership, $fixture->day(-10), $fixture->day(0), MembershipWriter::Payment));
        $this->signedAgreements->current($person);

        return $person;
    }
}
