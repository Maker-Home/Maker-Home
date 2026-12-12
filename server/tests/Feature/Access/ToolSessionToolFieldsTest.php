<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\Access\ToolSessionMode;
use Carbon\CarbonImmutable;

/**
 * How a tool's sessions run, set by `createTool` and `changeTool` (docs/design.md ACC-9, ACC-29): a new
 * tool left without them runs on and off for four hours; each is set by either write and read back on the
 * tool, in its read and in every row of its list; a time outside 60 to 86400 seconds and a mode not in the
 * list are malformed, at each edge; and a change while a session is open changes neither its mode nor its
 * limit.
 */
final class ToolSessionToolFieldsTest extends ToolSessionsTestCase
{
    public function test_a_new_tool_runs_on_and_off_for_four_hours_and_each_write_sets_both(): void
    {
        $plain = $this->tool();
        $set = $this->tool(['sessionMode' => 'onOnly', 'sessionSeconds' => 60]);

        $this->assertSame(['onAndOff', 14400, false], [$this->readTool($plain)->json('sessionMode'), $this->readTool($plain)->json('sessionSeconds'), $this->readTool($plain)->json('inUse')]);
        $this->assertSame(['onOnly', 60], [$this->readTool($set)->json('sessionMode'), $this->readTool($set)->json('sessionSeconds')]);
        $changed = $this->callOperationFromRead('PATCH', '/api/v1/tools/'.$plain, ['sessionMode' => 'onOnly', 'sessionSeconds' => 86400], $this->manager['headers'])->assertStatus(200);
        $this->assertSame(['onOnly', 86400], [$changed->json('sessionMode'), $changed->json('sessionSeconds')]);
        $this->callOperationFromRead('PATCH', '/api/v1/tools/'.$plain, ['sessionMode' => 'onAndOff'], $this->manager['headers'])->assertStatus(200)->assertJsonPath('sessionSeconds', 86400);
        $rows = $this->callOperation('GET', '/api/v1/tools', headers: $this->manager['headers'])->assertStatus(200)->json('items');
        $this->assertIsArray($rows);
        $row = array_values(array_filter($rows, static fn (array $row): bool => $row['id'] === $set))[0] ?? null;
        $this->assertIsArray($row);
        $this->assertSame(['onOnly', 60, false], [$row['sessionMode'], $row['sessionSeconds'], $row['inUse']]);
    }

    public function test_a_time_outside_its_range_and_a_mode_not_in_the_list_are_malformed_at_each_edge(): void
    {
        $tool = $this->tool();
        foreach ([['sessionSeconds' => 59], ['sessionSeconds' => 86401], ['sessionSeconds' => '600'], ['sessionMode' => 'always'], ['sessionMode' => null]] as $body) {
            $this->callOperation('POST', '/api/v1/tools', ['name' => 'Tool '.$this->ids->next()->value, ...$body], $this->manager['headers'])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
            $this->callOperationFromRead('PATCH', '/api/v1/tools/'.$tool, $body, $this->manager['headers'])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        }

        $this->assertSame([ToolSessionMode::OnAndOff, 14400], [$this->toolOf($tool)->sessionMode(), $this->toolOf($tool)->sessionSeconds()]);
    }

    public function test_a_change_while_a_session_is_open_changes_neither_its_mode_nor_its_limit(): void
    {
        $tool = $this->tool(['sessionSeconds' => 3600]);
        $reader = $this->readerAt($tool);
        $id = (string) $this->scan($this->states->inGoodStanding(), $reader)->json('sessionId');
        $limit = CarbonImmutable::now()->addSeconds(3600);

        $this->callOperationFromRead('PATCH', '/api/v1/tools/'.$tool, ['sessionMode' => 'onOnly', 'sessionSeconds' => 600], $this->manager['headers'])->assertStatus(200)->assertJsonPath('inUse', true);

        $session = $this->storedSession($id);
        $this->assertSame(ToolSessionMode::OnAndOff, $session->mode);
        $this->assertTrue($session->ends_by->equalTo($limit));
    }
}
