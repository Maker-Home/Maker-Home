<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\Access\ToolSessionEndReason;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Audit\MigrationWindow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The acts that end a reader's open tool session as stopped (docs/design.md ACC-9, HW-5, API-22), the clock
 * stopped, since a reader that can no longer speak for its tool cannot end it itself: its key revoked by the
 * keys' own operation; the reader moved to another tool, or taken from its place; the reader set up again
 * while its key, past its end and never revoked, still holds the session; and the tool retired with a
 * session left open at it. Each ends the session at that moment and frees the tool.
 */
final class ToolSessionStopTest extends ToolSessionsTestCase
{
    public function test_a_key_revoked_by_the_keys_own_operation_ends_its_open_session_as_stopped(): void
    {
        $tool = $this->tool();
        $reader = $this->readerAt($tool);
        $id = (string) $this->scan($this->states->inGoodStanding(), $reader)->json('sessionId');
        $this->travel(4)->minutes();

        $key = '/api/v1/integrationKeys/'.$this->keyOf($reader['id'])->public_id;
        $this->callOperationFromRead('DELETE', $key, headers: $this->withTagOf($key, $this->manager['headers']))->assertStatus(200);

        $this->assertStoppedNow($id);
        $this->assertFalse($this->readTool($tool)->json('inUse'), 'The tool is free at once.');
    }

    public function test_a_reader_moved_to_another_tool_or_taken_from_its_place_ends_its_open_session_as_stopped(): void
    {
        foreach (['moved' => 'PUT', 'taken from its place' => 'DELETE'] as $act => $method) {
            $tool = $this->tool();
            $reader = $this->readerAt($tool);
            $id = (string) $this->scan($this->states->inGoodStanding(), $reader)->json('sessionId');
            $this->travel(3)->minutes();

            $body = $method === 'PUT' ? ['type' => 'tool', 'id' => $this->tool()] : null;
            $this->callOperationFromRead($method, '/api/v1/hardware/'.$reader['id'].'/location', $body, $this->manager['headers'])->assertStatus(200);

            $this->assertStoppedNow($id, "Ended as the reader is {$act}.");
            $this->assertFalse($this->readTool($tool)->json('inUse'), "The first tool is free once the reader is {$act}.");
            $this->assertNull($this->readHardware($reader['id'])->json('session'), 'The reader holds no session.');
        }
    }

    public function test_a_reader_set_up_again_while_its_expired_key_holds_an_open_session_ends_it_as_stopped(): void
    {
        $tool = $this->tool();
        $reader = $this->readerAt($tool);
        $id = (string) $this->scan($this->states->inGoodStanding(), $reader)->json('sessionId');
        $key = $this->keyOf($reader['id']);
        $this->outsideTheAuditPath(static fn (): int => DB::table('integration_keys')->where('id', $key->id)->update(['expires_at' => CarbonImmutable::now()->addMinute()->utc()]));
        $this->travel(2)->minutes();
        $this->assertNull($this->storedSession($id)->ended_at, 'A key past its end leaves its session open.');
        $this->assertNull($this->stored(IntegrationKey::class)->whereKey($key->id)->value('revoked_at'), 'The key was never revoked.');

        $code = (string) $this->callOperation('POST', '/api/v1/hardware/'.$reader['id'].'/setUps', headers: $this->manager['headers'])->assertStatus(201)->json('code');
        $this->callOperation('POST', '/api/v1/hardwareKeys', ['code' => $code])->assertStatus(201);

        $this->assertStoppedNow($id);
        $this->assertFalse($this->readTool($tool)->json('inUse'));
    }

    public function test_a_tool_retired_with_a_session_left_open_at_it_ends_that_session_as_stopped(): void
    {
        $tool = $this->tool();
        $reader = $this->readerAt($tool);
        $id = (string) $this->scan($this->states->inGoodStanding(), $reader)->json('sessionId');
        // A session left open with no reader at its tool, which no act leaves now, as a later change might.
        $this->outsideTheAuditPath(static fn (): int => DB::table('hardware')->where('public_id', $reader['id'])->update(['tool_id' => null]));
        $this->travel(5)->minutes();
        $this->assertNull($this->storedSession($id)->ended_at);

        $this->callOperationFromRead('DELETE', '/api/v1/tools/'.$tool, headers: $this->manager['headers'])->assertStatus(200);

        $this->assertStoppedNow($id);
    }

    /**
     * Assert a session ended as stopped at the moment now, heard now.
     *
     * @param  string  $id  The session's public id.
     * @param  string  $message  What the assertion says.
     */
    private function assertStoppedNow(string $id, string $message = ''): void
    {
        $session = $this->storedSession($id);
        $this->assertSame(ToolSessionEndReason::Stopped, $session->end_reason, $message);
        $this->assertTrue($session->ended_at?->equalTo(CarbonImmutable::now()), $message);
        $this->assertTrue($session->end_reported_at?->equalTo(CarbonImmutable::now()), $message);
        $this->assertNull($session->ended_by_access_record_id);
    }

    /**
     * The key a piece of hardware holds now.
     *
     * @param  string  $hardwareId  The piece's public id.
     */
    private function keyOf(string $hardwareId): IntegrationKey
    {
        $piece = $this->stored(Hardware::class)->where('public_id', $hardwareId)->sole();

        return $this->stored(IntegrationKey::class)->where('hardware_id', $piece->id)->whereNull('revoked_at')->sole();
    }

    /**
     * Change a row as no operation can, to stand for a state the operations do not reach.
     *
     * @param  \Closure(): int  $write  The write.
     */
    private function outsideTheAuditPath(\Closure $write): void
    {
        $this->app->make(MigrationWindow::class)->during($write);
    }
}
