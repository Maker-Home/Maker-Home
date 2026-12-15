<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Models\Certifications\Certification;
use App\Services\Audit\MigrationWindow;
use App\Services\Certifications\Certifications;
use App\Services\Certifications\ProgramChannelRemovalColumn;
use App\Support\Certifications\CertificationChange;
use App\Support\Certifications\CertificationDetails;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;

/**
 * A certification says whether a person whose holding of it expires or is revoked is removed from its
 * program's channel (docs/design.md SLK-12, CERT-1): it says so when it is made and changed, starting as no,
 * and the change is audited. While the migration that adds the column is pending, a certification is made,
 * changed and read as before.
 */
final class ProgramChannelRemovalOptionTest extends CertificationsTestCase
{
    public function test_a_certification_says_whether_it_removes_people_from_its_program_s_channel_starting_as_no_and_a_change_is_audited(): void
    {
        $admin = $this->keeper();
        $plain = $this->certification($admin['headers']);
        $this->callOperation('GET', '/api/v1/certifications/'.$plain, headers: $admin['headers'])->assertStatus(200)->assertJsonPath('removesFromProgramChannel', false);

        $made = $this->callOperation('POST', '/api/v1/certifications', ['name' => 'Sample orientation '.$this->ids->next()->value, 'removesFromProgramChannel' => true], $admin['headers'])->assertStatus(201)->assertJsonPath('removesFromProgramChannel', true);
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$plain, ['removesFromProgramChannel' => true], $admin['headers'])->assertStatus(200)->assertJsonPath('removesFromProgramChannel', true);
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$made->json('id'), ['removesFromProgramChannel' => false], $admin['headers'])->assertStatus(200)->assertJsonPath('removesFromProgramChannel', false);

        $entry = DB::table('audit_entries')->where('record_type', 'certification')->where('record_public_id', $plain)->where('action', 'updated')->sole();
        $this->assertSame([$admin['person']->public_id, 'changeCertification'], [$entry->actor_person_id, $entry->operation_id]);
        $this->assertStringContainsString('"field": "removesFromProgramChannel", "before": false', (string) $entry->changes);
    }

    public function test_while_its_column_is_pending_a_certification_is_made_changed_and_read_as_before(): void
    {
        $admin = $this->keeper();

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE certifications DROP COLUMN removes_from_program_channel');
            });
            $this->swap(ProgramChannelRemovalColumn::class, new ProgramChannelRemovalColumn($this->app->make(ConnectionResolverInterface::class)));
            $this->app->forgetInstance(Certifications::class);
            $certifications = $this->app->make(Certifications::class);

            $made = $certifications->create(new CertificationDetails('Sample pending '.$this->ids->next()->value, '', null, null, 30, 30, [], null, null, true));
            $changed = $certifications->change($made, new CertificationChange(description: 'Changed.', removesFromProgramChannel: true));
            $this->assertInstanceOf(Certification::class, $changed);
            $this->callOperation('GET', '/api/v1/certifications/'.$made->public_id, headers: $admin['headers'])->assertStatus(200)->assertJsonPath('removesFromProgramChannel', false)->assertJsonPath('description', 'Changed.');
        } finally {
            DB::rollBack();
        }
    }
}
