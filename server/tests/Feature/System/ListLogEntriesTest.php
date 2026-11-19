<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\System\LogLevel;
use App\Services\System\StoredLog;
use App\Support\System\LogLine;
use Carbon\CarbonImmutable;
use Psr\Log\LoggerInterface;
use Tests\Support\Lists\OrganizationDays;

/**
 * The operation listLogEntries (docs/design.md LOG-1, LOG-2, LOG-4): the stored log searched by request,
 * person, level and time, newest first, behind a recent reauthentication.
 */
final class ListLogEntriesTest extends SystemTestCase
{
    public function test_a_requests_lines_are_found_by_its_request_id_and_by_the_person_who_called(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemLogView]);
        $called = $this->callOperation('GET', '/api/v1/health', headers: $as);
        $requestId = (string) $called->headers->get('MH-Request-Id');

        $byRequest = $this->callOperation('GET', '/api/v1/logEntries?requestId='.$requestId, headers: $as);
        $byPerson = $this->callOperation('GET', '/api/v1/logEntries?personId='.$adminId->value.'&level=info', headers: $as);

        $byRequest->assertStatus(200);
        /** @var list<array<string, mixed>> $lines */
        $lines = $byRequest->json('items');
        $this->assertNotEmpty($lines);
        foreach ($lines as $line) {
            $this->assertSame($requestId, $line['requestId']);
        }
        $this->assertContains('Request answered', array_column($lines, 'message'));
        $this->assertContains($requestId, array_column((array) $byPerson->json('items'), 'requestId'));
        $this->assertSame('no-store', $byRequest->headers->get('Cache-Control'));
    }

    public function test_a_level_finds_the_lines_at_it_and_above_newest_first(): void
    {
        [, $as] = $this->person([Permission::SystemLogView]);
        $tag = $this->ids->next()->value;
        $log = $this->app->make(LoggerInterface::class);
        $log->info('Sample line, information', ['tag' => $tag]);
        $log->warning('Sample line, warning', ['tag' => $tag]);
        $log->error('Sample line, error', ['tag' => $tag]);

        $response = $this->callOperation('GET', '/api/v1/logEntries?level=warning&limit=200', headers: $as);

        $mine = array_values(array_filter((array) $response->json('items'), static fn (array $line): bool => ($line['context']['tag'] ?? null) === $tag));
        $this->assertSame(['Sample line, error', 'Sample line, warning'], array_column($mine, 'message'));
        $this->assertSame(['error', 'warning'], array_column($mine, 'level'));
    }

    public function test_lines_are_found_by_time_with_z_or_an_offset(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemLogView]);
        $tag = $this->ids->next()->value;
        $personId = $this->ids->next()->value;
        $now = CarbonImmutable::now()->startOfSecond();
        $log = $this->app->make(StoredLog::class);
        foreach ([-10 => 'before', 0 => 'inside', 10 => 'after'] as $minutes => $message) {
            $log->write(new LogLine($now->addMinutes($minutes)->utc()->toDateTimeImmutable(), LogLevel::Info, $message.' '.$tag, null, $personId, []));
        }
        $base = '/api/v1/logEntries?personId='.$personId;
        $zone = new \DateTimeZone('-05:00');

        $inZ = $this->callOperation('GET', $base.'&from='.$now->subMinutes(5)->utc()->format('Y-m-d\TH:i:s\Z').'&to='.$now->addMinutes(5)->utc()->format('Y-m-d\TH:i:s\Z'), headers: $as);
        $inOffset = $this->callOperation('GET', $base.'&from='.urlencode($now->subMinutes(5)->setTimezone($zone)->format('Y-m-d\TH:i:sP')).'&to='.urlencode($now->addMinutes(5)->setTimezone($zone)->format('Y-m-d\TH:i:sP')), headers: $as);
        $fromOnly = $this->callOperation('GET', $base.'&from='.urlencode($now->subMinutes(5)->setTimezone($zone)->format('Y-m-d\TH:i:sP')), headers: $as);
        $toOnly = $this->callOperation('GET', $base.'&to='.$now->subMinutes(5)->utc()->format('Y-m-d\TH:i:s\Z'), headers: $as);

        $this->assertSame(['inside '.$tag], array_column((array) $inZ->assertStatus(200)->json('items'), 'message'));
        $this->assertSame(['inside '.$tag], array_column((array) $inOffset->assertStatus(200)->json('items'), 'message'));
        $this->assertSame(['after '.$tag, 'inside '.$tag], array_column((array) $fromOnly->assertStatus(200)->json('items'), 'message'));
        $this->assertSame(['before '.$tag], array_column((array) $toOnly->assertStatus(200)->json('items'), 'message'));
        $this->assertNotSame($adminId->value, $personId);
    }

    public function test_a_preset_lists_the_lines_its_two_moments_list(): void
    {
        [, $as] = $this->person([Permission::SystemLogView]);
        $tag = $this->ids->next()->value;
        $personId = $this->ids->next()->value;
        $now = CarbonImmutable::now()->startOfSecond();
        $log = $this->app->make(StoredLog::class);
        foreach ([-2 => 'before', 0 => 'today'] as $days => $message) {
            $log->write(new LogLine($now->addDays($days)->utc()->toDateTimeImmutable(), LogLevel::Info, $message.' '.$tag, null, $personId, []));
        }
        $base = '/api/v1/logEntries?personId='.$personId;
        $bounds = $this->app->make(OrganizationDays::class)->moments('from', 'to', 0, 0);
        $messages = fn (string $query): array => array_column((array) $this->callOperation('GET', $base.'&'.$query, headers: $as)->assertStatus(200)->json('items'), 'message');

        $this->assertSame(['today '.$tag], $messages('datePreset=today'));
        $this->assertSame($messages($bounds), $messages('datePreset=today'));
        $this->assertSame(['today '.$tag, 'before '.$tag], $messages('datePreset=last7Days'));
    }

    public function test_a_cursor_this_list_did_not_give_and_an_undeclared_field_are_refused(): void
    {
        [, $as] = $this->person([Permission::SystemLogView]);

        $this->callOperation('GET', '/api/v1/logEntries?cursor=notOne', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        [, $settingsReader] = $this->person([Permission::SystemSettingView]);
        $otherCursor = $this->callOperation('GET', '/api/v1/settings?limit=1', headers: $settingsReader)->assertStatus(200)->json('nextCursor');
        $this->assertIsString($otherCursor);
        $this->callOperation('GET', '/api/v1/logEntries?cursor='.$otherCursor, headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('GET', '/api/v1/logEntries?search=charge', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['search']]]);
        $this->callOperation('GET', '/api/v1/logEntries?level=notice', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['level']]]);
    }

    public function test_another_persons_id_finds_only_their_lines(): void
    {
        [, $as] = $this->person([Permission::SystemLogView]);

        $this->callOperation('GET', '/api/v1/logEntries?personId='.$this->ids->next()->value, headers: $as)
            ->assertStatus(200)->assertExactJson(['items' => [], 'nextCursor' => null]);
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        [, $as] = $this->person([Permission::SystemLogView]);
        [, $plain] = $this->person([Permission::SystemAuditView]);
        [, $personal] = $this->person([Permission::SystemLogView], TokenScope::PersonalToken);

        $this->callOperation('GET', '/api/v1/logEntries')->assertStatus(401);
        $this->callOperation('GET', '/api/v1/logEntries', headers: $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/logEntries', headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->reauthentications->given = false;
        $this->callOperation('GET', '/api/v1/logEntries', headers: $as)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $last = end($this->reauthentications->asked);
        $this->assertNotFalse($last);
        $this->assertSame(Reauthentication::Recent, $last[0]);
    }
}
