<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\Access\AccessReason;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The access check from a reader in a demonstration (docs/design.md R576, D240, ACC-13): every check is
 * refused with the reason `keyInDemonstration` and its two lines, always 200, a member in good standing
 * among them; it is recorded and logged as any check is, with no person and no type, and nothing is
 * resolved or decided; another key is decided as before; and once the demonstration ends, or is cleared,
 * the key's checks are decided as before.
 */
final class CheckDuringDemonstrationTest extends AccessTestCase
{
    /** The answer of every check during a demonstration, byte for byte. */
    private const string REFUSED = '{"allowed":false,"reason":"keyInDemonstration","line1":"Demonstration only","line2":"Nobody is let in","sessionId":"","seconds":0,"missingAgreements":[]}';

    public function test_every_check_during_a_demonstration_is_refused_and_recorded_and_nothing_is_decided(): void
    {
        $admin = $this->admin();
        $reader = $this->setUpReader($admin['headers']);
        $other = $this->reader();
        $member = $this->codeOf($this->states->inGoodStanding('Sample Member One'));
        $this->demonstrate($reader['id'], ['name' => 'frontDoor', 'endsAt' => CarbonImmutable::now('UTC')->addMinutes(20)->format('Y-m-d\TH:i:s\Z')], $admin['headers'])->assertStatus(200);
        $before = $this->lastRecord();
        $reads = $this->codeReads;
        $logged = count($this->log->entries());

        $answers = [$this->check($member, $reader['headers']), $this->check($this->newCode(), $reader['headers']), $this->check('not a code at all', $reader['headers'])];

        foreach ($answers as $answer) {
            $answer->assertStatus(200);
            $this->assertSame(self::REFUSED, $answer->getContent());
        }
        $this->assertSame($reads, $this->codeReads, 'No credential is resolved.');
        $records = $this->recordsAfter($before);
        $this->assertCount(3, $records);
        foreach ($records as $record) {
            $this->assertSame([null, null, false, AccessReason::KeyInDemonstration], [$record->person_id, $record->credential_type, $record->allowed, $record->reason]);
            $this->assertNotNull($record->integration_key_id);
        }
        $lines = array_values(array_filter(array_slice($this->log->entries(), $logged), static fn (array $entry): bool => $entry['message'] === 'Access checked'));
        $this->assertCount(3, $lines);
        $this->assertSame('keyInDemonstration', $lines[0]['context']['reason'] ?? null);
        $this->check($member, $other)->assertStatus(200)->assertJsonPath('allowed', true);
    }

    public function test_once_the_demonstration_ends_or_is_cleared_checks_are_decided_as_before(): void
    {
        $admin = $this->admin();
        $reader = $this->setUpReader($admin['headers']);
        $member = $this->states->inGoodStanding('Sample Member Two');
        $this->demonstrate($reader['id'], ['name' => 'laserFree', 'endsAt' => CarbonImmutable::now('UTC')->addMinutes(5)->format('Y-m-d\TH:i:s\Z')], $admin['headers'])->assertStatus(200);
        $this->check($this->codeOf($member), $reader['headers'])->assertStatus(200)->assertJsonPath('reason', 'keyInDemonstration');

        $this->travel(6)->minutes();

        $this->check($this->codeOf($member), $reader['headers'])->assertStatus(200)->assertJsonPath('allowed', true)->assertJsonPath('line1', 'Sample Member Two');
        $this->demonstrate($reader['id'], ['name' => 'laserFree'], $admin['headers'])->assertStatus(200);
        $this->check($this->codeOf($member), $reader['headers'])->assertStatus(200)->assertJsonPath('reason', 'keyInDemonstration');
        $this->callOperationFromRead('POST', '/api/v1/hardware/'.$reader['id'].'/endDemonstration', headers: $admin['headers'])->assertStatus(200);
        $this->check($this->codeOf($member), $reader['headers'])->assertStatus(200)->assertJsonPath('allowed', true);
    }

    /**
     * Put a reader in a demonstration, through the operation.
     *
     * @param  string  $id  The key's id.
     * @param  array<string, mixed>  $body  What is sent.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function demonstrate(string $id, array $body, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/hardware/'.$id.'/startDemonstration', $body, $as);
    }
}
