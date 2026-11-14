<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling;

use App\Enums\Scheduling\JobParameterType;
use App\Enums\Scheduling\Schedule;
use App\Enums\Scheduling\ScheduledJobRunStatus;
use App\Enums\Scheduling\SchedulerRunStatus;
use PHPUnit\Framework\TestCase;

/**
 * The eight schedule names and when each fires, a run's stored status as the API gives it, and the
 * types of a job's parameters (docs/design.md OPS-12).
 */
final class ScheduleNamesTest extends TestCase
{
    public function test_the_schedule_names_are_the_contract_s_eight_and_fire_as_the_standards_say(): void
    {
        $contract = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/api/openapi.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($contract);
        $this->assertSame($contract['components']['schemas']['schedule']['enum'], array_map(static fn (Schedule $name): string => $name->value, Schedule::cases()));
        $fires = [];
        foreach (Schedule::cases() as $name) {
            $fires[$name->value] = [$name->expression(), $name->inOrganizationTime()];
        }
        $this->assertSame([
            'minutely' => ['* * * * *', false],
            '10minutely' => ['*/10 * * * *', false],
            'once' => ['* * * * *', false],
            'hourly' => ['0 * * * *', false],
            'daily' => ['0 0 * * *', true],
            'midnight' => ['0 0 * * *', false],
            'morning' => ['0 8 * * *', false],
            'weekly' => ['0 0 * * 0', false],
        ], $fires);
    }

    public function test_a_skipped_run_reads_as_failed_and_failed_finds_it(): void
    {
        $this->assertSame(ScheduledJobRunStatus::Failed, SchedulerRunStatus::Skipped->answered());
        $this->assertSame([SchedulerRunStatus::Failed, SchedulerRunStatus::Skipped], ScheduledJobRunStatus::Failed->stored());
        foreach (SchedulerRunStatus::cases() as $status) {
            $this->assertContains($status, $status->answered()->stored());
        }
    }

    public function test_a_parameter_type_accepts_only_its_own_values(): void
    {
        $this->assertSame(
            [true, false, true, true, false, false, true, false],
            [
                JobParameterType::String->accepts('x'), JobParameterType::String->accepts(1),
                JobParameterType::Number->accepts(1), JobParameterType::Number->accepts(1.5), JobParameterType::Number->accepts(true), JobParameterType::Number->accepts('1'),
                JobParameterType::Boolean->accepts(false), JobParameterType::Boolean->accepts(0),
            ],
        );
    }
}
