<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\TableText;

/**
 * Nothing of a scan is kept (docs/design.md LOG-3, ACC-13, SEC-10): after checks of a member's code, of
 * a code nobody holds and of a credential too long to take, the text sent is in no log line and in no
 * row of any table, the record, the audit trail, the jobs and the kept answers among them, and no answer
 * repeats it. At a tool, after a session opened, scanned off, opened again and ended by its reader, and the
 * sessions listed, the text sent is in no row of the sessions, no log line and no answer of the check, the
 * list or the end (ACC-9).
 */
final class AccessSecretsTest extends AccessTestCase
{
    public function test_what_was_scanned_is_in_no_log_line_no_row_of_any_table_and_no_answer(): void
    {
        $reader = $this->reader();
        $held = $this->codeOf($this->states->inGoodStanding());
        $unknown = $this->newCode();
        $tooLong = $this->newCode().str_repeat('z', 512);

        $responses = [
            $this->check($held, $reader)->assertStatus(200)->assertJsonPath('allowed', true)->getContent(),
            $this->check($unknown, $reader)->assertStatus(200)->assertJsonPath('reason', 'credentialUnknown')->getContent(),
            $this->check($tooLong, $reader)->assertStatus(400)->getContent(),
        ];

        $this->assertTrue($this->log->has('info', 'Access checked'));
        $logged = json_encode($this->log->entries(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        /** @var list<string> $tables */
        $tables = DB::table('information_schema.tables')->where('table_schema', DB::raw('current_schema()'))->where('table_type', 'BASE TABLE')->orderBy('table_name')->pluck('table_name')->all();
        $this->assertContains('access_records', $tables);
        $this->assertContains('audit_entries', $tables);
        $this->assertContains('jobs', $tables);
        $this->assertContains('idempotency_keys', $tables);
        foreach ([$held, $unknown, $tooLong] as $text) {
            $secret = substr($text, 4);
            $this->assertStringNotContainsString($secret, $logged, 'No log line holds it.');
            foreach ($responses as $response) {
                $this->assertStringNotContainsString($secret, (string) $response, 'No answer repeats it.');
            }
            foreach ($tables as $table) {
                $this->assertFalse(TableText::anyHolds([$table], $secret), "Nothing in {$table} holds it.");
            }
            $this->assertFalse(TableText::anyHolds(['audit_entries', 'access_records'], hash('sha256', $text)), 'Nor a fingerprint of it.');
        }
    }

    public function test_what_was_scanned_at_a_tool_is_in_no_session_no_log_line_and_no_answer_of_the_check_the_list_or_the_end(): void
    {
        $this->freezeTime();
        $admin = $this->admin([...self::everyPermissionOf([Area::System, Area::Access]), Permission::MembersPersonView]);
        $tool = (string) $this->callOperation('POST', '/api/v1/tools', ['name' => 'Tool '.$this->ids->next()->value], $admin['headers'])->assertStatus(201)->json('id');
        $reader = $this->setUpReader($admin['headers']);
        $this->callOperationFromRead('PUT', '/api/v1/hardware/'.$reader['id'].'/location', ['type' => 'tool', 'id' => $tool], $admin['headers'])->assertStatus(200);
        $person = $this->states->inGoodStanding();
        $codes = [];
        $responses = [];
        foreach ([true, true, true, false] as $held) {
            $codes[] = $code = $held ? $this->codeOf($person) : $this->newCode();
            $responses[] = $this->check($code, $reader['headers'])->assertStatus(200);
            $this->travel(1)->minutes();
        }
        $this->assertSame([true, false, true, false], array_map(static fn (TestResponse $response): mixed => $response->json('allowed'), $responses), 'Opened, scanned off, opened again, and a code nobody holds.');
        $sessionId = (string) $responses[2]->json('sessionId');
        $responses[] = $this->callOperationFromRead('POST', '/api/v1/toolSessions/'.$sessionId.'/end', ['reason' => 'done'], $reader['headers'])->assertStatus(204);
        $responses[] = $this->callOperation('GET', '/api/v1/toolSessions?toolId='.$tool, headers: $admin['headers'])->assertStatus(200)->assertJsonCount(2, 'items');

        $this->assertTrue($this->log->has('info', 'Tool session opened'));
        $logged = json_encode($this->log->entries(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        foreach ($codes as $code) {
            $secret = substr($code, 4);
            $this->assertStringNotContainsString($secret, $logged, 'No log line holds it.');
            foreach ($responses as $response) {
                $this->assertStringNotContainsString($secret, (string) $response->getContent(), 'No answer repeats it.');
            }
            $this->assertFalse(TableText::anyHolds(['tool_sessions', 'access_records', 'audit_entries'], $secret), 'No session holds it.');
            $this->assertFalse(TableText::anyHolds(['tool_sessions'], hash('sha256', $code)), 'Nor a fingerprint of it.');
        }
    }
}
