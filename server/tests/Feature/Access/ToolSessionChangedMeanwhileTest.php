<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\Access\AccessCredentialType;
use App\Models\Access\AccessRecord;
use App\Models\Access\ToolSession;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Access\CredentialResolvers;
use App\Services\Badges\BadgeResolver;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Access\ActsAfterResolving;
use Tests\Support\Hardware\ConcurrentHardwareAct;

/**
 * A reader's key revoked, or the reader moved, by another process that commits while a check from that
 * reader is deciding: after the key was authenticated and before the check took the tool's row (docs/design.md
 * ACC-9, P5). The other process is run to its end from inside the check, just after the badge's code is
 * resolved, so it lands at that point each time. A check for a key revoked so is answered as a revoked
 * key's call is and keeps nothing; a check for a reader moved so is asked about where the reader is now.
 * Neither opens a session at the tool the check began at.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class ToolSessionChangedMeanwhileTest extends ToolSessionsTestCase
{
    public function test_a_key_revoked_while_the_check_decides_opens_no_session_and_the_scan_is_not_allowed(): void
    {
        $tool = $this->tool();
        $reader = $this->readerAt($tool);
        $person = $this->states->inGoodStanding();
        $records = $this->stored(AccessRecord::class)->count();
        $this->meanwhile(ConcurrentHardwareAct::REVOKE_KEY, $reader['id']);

        $this->check($this->codeOf($person), $reader['headers'])->assertStatus(401)->assertJsonPath('error.code', 'noCredential');

        $this->assertSame(0, $this->stored(ToolSession::class)->where('tool_id', $this->toolOf($tool)->id)->count(), 'No session is opened for a key revoked.');
        $this->assertSame($records, $this->stored(AccessRecord::class)->count(), 'Nothing of the check is kept.');
        $this->assertNotNull($this->stored(IntegrationKey::class)->where('hardware_id', $this->pieceOf($reader['id'])->id)->value('revoked_at'), 'The revoke stands.');
        $this->assertFalse($this->readTool($tool)->json('inUse'));
    }

    public function test_a_reader_moved_while_the_check_decides_opens_no_session_at_the_tool_it_left_and_the_scan_is_not_allowed(): void
    {
        $tool = $this->tool();
        $reader = $this->readerAt($tool);
        $other = $this->tool();
        $this->callOperationFromRead('POST', '/api/v1/tools/'.$other.'/takeOutOfService', ['reason' => 'Lens cleaning'], $this->manager['headers'])->assertStatus(200);
        $person = $this->states->inGoodStanding();
        $this->meanwhile(ConcurrentHardwareAct::LOCATE, $reader['id'].':'.$other);

        $this->check($this->codeOf($person), $reader['headers'])->assertStatus(200)
            ->assertJsonPath('allowed', false)->assertJsonPath('reason', 'outOfService')->assertJsonPath('sessionId', '');

        $this->assertSame(0, $this->stored(ToolSession::class)->whereIn('tool_id', [$this->toolOf($tool)->id, $this->toolOf($other)->id])->count(), 'No session is opened at either tool.');
        $this->assertSame($this->toolOf($other)->id, $this->pieceOf($reader['id'])->tool_id, 'The move stands.');
        $this->assertFalse($this->readTool($tool)->json('inUse'), 'The tool the reader left is free.');
    }

    /**
     * Have the next check run an act on a piece of hardware in a process of its own, to its end, just
     * after the check's credential is resolved.
     *
     * @param  string  $act  One of {@see ConcurrentHardwareAct}'s acts.
     * @param  string  $subject  Its subject, as that act takes it.
     */
    private function meanwhile(string $act, string $subject): void
    {
        $gate = 'test.gate:toolSessionMeanwhile-'.bin2hex(random_bytes(4));
        $run = function () use ($act, $subject, $gate): void {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentHardwareAct::command($gate, $act, $subject)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $printed = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "The act failed: {$printed} {$errors}");
            $this->assertSame("ready\ndone", $printed);
        };
        $resolvers = new CredentialResolvers;
        $resolvers->add(AccessCredentialType::Badge, fn (): ActsAfterResolving => new ActsAfterResolving($this->app->make(BadgeResolver::class), $run));
        $this->app->instance(CredentialResolvers::class, $resolvers);
    }

    /**
     * A piece of hardware as stored, by its public id.
     *
     * @param  string  $id  The public id.
     */
    private function pieceOf(string $id): Hardware
    {
        return $this->stored(Hardware::class)->where('public_id', $id)->sole();
    }
}
