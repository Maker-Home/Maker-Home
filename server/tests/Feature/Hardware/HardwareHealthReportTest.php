<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Enums\Catalogue\Area;
use App\Services\Hardware\HardwareHealth;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\TableText;

/**
 * A piece of hardware's report of its health, end to end (docs/design.md HW-15, R520): the reader's body as
 * it sends it today, which replaces the piece's last report whole and shows in the hardware's answer, with
 * what the piece says it shows (HW-14); only a key tied to a piece reports, and only for its own piece; a report over the limits is refused; the answer is
 * never stored; and a card number in a fault's words is never kept.
 */
final class HardwareHealthReportTest extends HardwareTestCase
{
    public function test_a_report_replaces_the_last_and_shows_in_the_hardwares_answer(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        $latch = ['code' => 'latchFault', 'part' => 'latch', 'text' => 'The latch did not switch on'];
        $input = ['code' => 'inputDown', 'part' => 'serialScanner', 'text' => 'It is not answering: check its cable'];

        $this->report($reader['key'], [$latch, $input])->assertStatus(204);
        $this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->assertStatus(200)->assertJsonPath('faults', [$latch, $input]);
        $this->report($reader['key'], [$input])->assertStatus(204);

        $read = $this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->assertStatus(200)->assertJsonPath('faults', [$input]);
        $this->assertNotNull($read->json('faultsReportedAt'));
        $this->report($reader['key'], [])->assertStatus(204);
        $this->current($reader['key'])->assertStatus(200)->assertJsonPath('hardware.faults', []);
    }

    public function test_a_key_reports_only_for_its_own_piece_and_every_other_caller_is_answered_as_the_reads_of_a_release_are(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));
        $reader = $this->reader($admin['headers']);
        $another = $this->reader($admin['headers']);
        $fault = ['code' => 'outputDown', 'part' => 'light', 'text' => 'It failed, and is left out until it works again'];

        $this->report($another['key'], [$fault])->assertStatus(204);

        $this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->assertJsonPath('faults', [])->assertJsonPath('faultsReportedAt', null);
        $this->callOperation('GET', '/api/v1/hardware/'.$another['id'], headers: $admin['headers'])->assertJsonPath('faults', [$fault]);
        $notTied = $this->makeKey($admin['headers'], ['access.hardware.view', 'access.hardwareRelease.view'])['key'];
        $this->report($notTied, [$fault])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('PUT', '/api/v1/hardware/current/health', ['version' => '0.3.0', 'faults' => [$fault]], $admin['headers'])->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
    }

    public function test_a_report_over_the_limits_is_refused_and_the_last_report_stands(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        $fault = ['code' => 'inputDown', 'part' => 'serialScanner', 'text' => 'It is not answering: check its cable'];
        $this->report($reader['key'], [$fault])->assertStatus(204);

        foreach ([
            'seventeen faults' => ['version' => '0.3.0', 'faults' => array_fill(0, 17, $fault)],
            'a text over 500 characters' => ['version' => '0.3.0', 'faults' => [[...$fault, 'text' => str_repeat('a', 501)]]],
            'a text of two lines' => ['version' => '0.3.0', 'faults' => [[...$fault, 'text' => "One line\nand another"]]],
            'a part over 64 characters' => ['version' => '0.3.0', 'faults' => [[...$fault, 'part' => str_repeat('p', 65)]]],
            'a field not declared' => ['version' => '0.3.0', 'faults' => [[...$fault, 'since' => 'now']]],
        ] as $case => $body) {
            $this->callOperation('PUT', '/api/v1/hardware/current/health', $body, $this->withKey($reader['key']))->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
            $this->assertSame([$fault], $this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->json('faults'), $case.' leaves the last report as it was.');
        }
    }

    public function test_what_a_piece_shows_is_kept_with_its_report_and_answered_and_a_report_without_it_clears_it(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        $fault = ['code' => 'pageNotAnswering', 'part' => 'page', 'text' => 'Not answering since 2:40 PM: https://example.org/news'];
        $showing = ['url' => 'https://example.org/news', 'since' => '2026-01-05T14:14:00Z'];

        $this->callOperation('PUT', '/api/v1/hardware/current/health', ['version' => '0.3.0', 'faults' => [$fault], 'showing' => $showing], $this->withKey($reader['key']))->assertStatus(204);

        $read = $this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->assertStatus(200)->assertJsonPath('faults', [$fault]);
        $this->assertSame(['https://example.org/news', '2026-01-05T14:14:00Z'], [$read->json('showing.url'), $read->json('showing.since')]);
        $this->current($reader['key'])->assertStatus(200)->assertJsonPath('hardware.showing.url', 'https://example.org/news');
        $this->callOperation('PUT', '/api/v1/hardware/current/health', ['version' => '0.3.0', 'faults' => [], 'showing' => ['url' => 'ftp://example.org/', 'since' => '2026-01-05T14:14:00Z']], $this->withKey($reader['key']))->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->report($reader['key'], [])->assertStatus(204);
        $this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->assertStatus(200)->assertJsonPath('showing', null);
    }

    public function test_the_answer_is_never_stored(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);

        $response = $this->report($reader['key'], [])->assertStatus(204);

        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_a_card_number_in_a_faults_words_is_not_kept(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        $number = '4111 1111 1111 1111';

        $this->report($reader['key'], [['code' => 'inputDown', 'part' => 'serialScanner', 'text' => 'It read '.$number.' and stopped']])->assertStatus(204);

        $this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->assertJsonPath('faults.0.text', HardwareHealth::WITHHELD_TEXT)->assertJsonPath('faults.0.part', 'serialScanner');
        $this->assertFalse(TableText::anyHolds(['hardware_health', 'hardware', 'audit_entries'], $number), 'The number is kept nowhere.');
    }

    /**
     * Report a piece's health with its key, as the reference reader sends it.
     *
     * @param  string  $key  The piece's key.
     * @param  list<array{code: string, part: string, text: string}>  $faults  Its faults.
     * @return TestResponse<Response>
     */
    private function report(string $key, array $faults): TestResponse
    {
        return $this->callOperation('PUT', '/api/v1/hardware/current/health', ['version' => '0.3.0', 'faults' => $faults], $this->withKey($key));
    }
}
