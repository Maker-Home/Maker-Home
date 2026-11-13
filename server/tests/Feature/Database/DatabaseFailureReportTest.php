<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * A failed statement is reported without the row values PostgreSQL's own message carries (docs/design.md
 * LOG-3).
 */
final class DatabaseFailureReportTest extends TestCase
{
    public function test_a_failed_statement_is_logged_without_the_rows_values(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $marker = 'private-'.bin2hex(random_bytes(6));
        $row = ['migration' => $marker, 'kind' => 'cleanup', 'position' => 0, 'description' => 'Reported', 'state' => 'waiting', 'attempts' => 0];
        $store = $this->app->make(WorkingStore::class);
        $store->write(WorkingTable::MigrationSteps, fn (Builder $table): bool => $table->insert($row));

        try {
            $store->write(WorkingTable::MigrationSteps, fn (Builder $table): bool => $table->insert($row));
            $this->fail('The duplicate was stored.');
        } catch (\Throwable $failure) {
            $this->assertInstanceOf(QueryException::class, $failure);
            $this->assertStringContainsString($marker, $failure->getMessage(), 'The database gave no detail; this test proves nothing.');
            $this->app->make(ExceptionHandler::class)->report($failure);
        }

        $this->assertSame(['A database statement failed'], $log->messages('error'));
        $logged = json_encode($log->entries(), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('SQLSTATE[23505]', $logged);
        $this->assertStringNotContainsString($marker, $logged);
    }

    public function test_a_failed_statement_inside_another_exception_is_logged_without_the_rows_values(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $marker = 'wrapped-'.bin2hex(random_bytes(6));
        $row = ['migration' => $marker, 'kind' => 'cleanup', 'position' => 0, 'description' => 'Reported', 'state' => 'waiting', 'attempts' => 0];
        $store = $this->app->make(WorkingStore::class);
        $store->write(WorkingTable::MigrationSteps, fn (Builder $table): bool => $table->insert($row));

        try {
            $store->write(WorkingTable::MigrationSteps, fn (Builder $table): bool => $table->insert($row));
            $this->fail('The duplicate was stored.');
        } catch (\Throwable $failure) {
            $this->assertInstanceOf(QueryException::class, $failure);
            $wrapped = new \RuntimeException('Storing the step failed.', 0, new \LogicException('While storing.', 0, $failure));
            $this->assertStringContainsString($marker, (string) $failure->getPrevious()?->getMessage(), 'The database gave no detail; this test proves nothing.');
            $this->app->make(ExceptionHandler::class)->report($wrapped);
        }

        $this->assertSame(['A database statement failed'], $log->messages('error'));
        $logged = json_encode($log->entries(), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('SQLSTATE[23505]', $logged);
        $this->assertStringContainsString(\RuntimeException::class, $logged);
        $this->assertStringNotContainsString($marker, $logged);
    }

    public function test_an_exception_with_no_database_failure_is_left_to_laravels_report(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);

        $this->app->make(ExceptionHandler::class)->report(new \RuntimeException('Not a database failure.'));

        $this->assertSame([], array_values(array_filter($log->messages('error'), static fn (string $message): bool => $message === 'A database statement failed')));
    }
}
