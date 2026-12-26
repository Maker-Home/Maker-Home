<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\ContractFiles;
use Tests\TestCase;

/**
 * Each operation of the contract has one status of success (API-10): a client reads one answer for every success, and
 * only a file answers part of itself, 206, beside its whole, 200.
 */
final class SuccessStatusContractTest extends TestCase
{
    public function test_every_operation_has_one_status_of_success_but_a_file_its_part(): void
    {
        $this->assertSame([], self::findings(ContractFiles::read($this->app->make(ContractFiles::class)->contractPath())));
    }

    public function test_the_walk_fails_two_statuses_of_success_and_a_part_of_what_is_not_a_file(): void
    {
        $contract = ContractFiles::read($this->app->make(ContractFiles::class)->contractPath());
        $contract['paths']['/api/v1/roles']['post']['responses']['204'] = ['description' => 'Done. No content.'];
        $contract['paths']['/api/v1/roles']['get']['responses']['206'] = ['description' => 'Part of the page.'];

        $found = self::findings($contract);

        $this->assertContains('createRole: it answers success as 201, 204, where one status is one answer', $found);
        $this->assertContains('listRoles: it answers success as 200, 206, where one status is one answer', $found);
        $this->assertNotContains('readHardwareReleaseProgram: it answers success as 200, 206, where one status is one answer', $found, 'A file answers its part beside its whole.');
    }

    /**
     * What is wrong with the statuses of success of a contract.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @return list<string>
     */
    private static function findings(array $contract): array
    {
        $found = [];
        foreach ((array) $contract['paths'] as $item) {
            foreach ((array) $item as $operation) {
                if (! is_array($operation) || ! isset($operation['responses'])) {
                    continue;
                }
                $responses = (array) $operation['responses'];
                $successes = array_values(array_filter(array_map('strval', array_keys($responses)), static fn (string $status): bool => str_starts_with($status, '2')));
                if (count($successes) === 1 || ($successes === ['200', '206'] && self::isFile((array) $responses['200']))) {
                    continue;
                }
                $found[] = "{$operation['operationId']}: it answers success as ".implode(', ', $successes).', where one status is one answer';
            }
        }

        return $found;
    }

    /**
     * Whether an answer is a file: its bytes, of whatever type they are.
     *
     * @param  array<string, mixed>  $response  The response.
     */
    private static function isFile(array $response): bool
    {
        foreach ((array) ($response['content'] ?? []) as $media) {
            if ((((array) $media)['schema']['format'] ?? null) === 'binary') {
                return true;
            }
        }

        return false;
    }
}
