<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use Illuminate\Support\Facades\DB;
use Tests\Support\TableText;

/**
 * Nothing of a scan is kept (docs/design.md LOG-3, ACC-13, SEC-10): after checks of a member's code, of
 * a code nobody holds and of a credential too long to take, the text sent is in no log line and in no
 * row of any table, the record, the audit trail, the jobs and the kept answers among them, and no answer
 * repeats it.
 */
final class AccessSecretsTest extends AccessTestCase
{
    public function test_what_was_scanned_is_in_no_log_line_no_row_of_any_table_and_no_answer(): void
    {
        $reader = $this->reader();
        $held = $this->codeOf($this->states->inGoodStanding());
        $unknown = $this->newCode();
        $tooLong = $this->newCode().str_repeat('z', 512);

        $answers = [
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
            foreach ($answers as $answer) {
                $this->assertStringNotContainsString($secret, (string) $answer, 'No answer repeats it.');
            }
            foreach ($tables as $table) {
                $this->assertFalse(TableText::anyHolds([$table], $secret), "Nothing in {$table} holds it.");
            }
            $this->assertFalse(TableText::anyHolds(['audit_entries', 'access_records'], hash('sha256', $text)), 'Nor a fingerprint of it.');
        }
    }
}
