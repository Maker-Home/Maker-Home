<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\ContractFiles;
use App\Support\Api\PageRequest;
use Tests\TestCase;

/**
 * The lists of the contract (API-5, SEC-48): each list's page fields say what they are and how large a page is
 * when its size is not sent, and no page is larger than the shared largest but by a line of the census.
 */
final class ListContractTest extends TestCase
{
    /**
     * The lists whose largest page is over the shared largest, each with its reason: a census that only shrinks.
     *
     * @var array<string, string>
     */
    public const array LARGER_PAGES = [
        'listPermissions' => 'The catalogue of permissions caps its rows, and one page holds the whole catalogue.',
    ];

    public function test_every_list_says_its_page_fields(): void
    {
        $this->assertSame([], self::findings(ContractFiles::read($this->app->make(ContractFiles::class)->contractPath())));
    }

    public function test_the_walk_fails_a_limit_with_no_default_or_words_a_cursor_with_no_words_and_a_larger_page(): void
    {
        $contract = ContractFiles::read($this->app->make(ContractFiles::class)->contractPath());
        $contract['paths']['/api/v1/roles']['get']['parameters'] = [
            ['name' => 'limit', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 300]],
            ['name' => 'cursor', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string']],
        ];

        $found = self::findings($contract);

        $this->assertContains('listRoles: its limit carries no default', $found);
        $this->assertContains('listRoles: its limit carries no description', $found);
        $this->assertContains('listRoles: its cursor carries no description', $found);
        $this->assertContains('listRoles: its largest page, 300, is over '.PageRequest::MAXIMUM_LIMIT, $found);
    }

    /**
     * What is wrong with the lists of a contract.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @return list<string>
     */
    private static function findings(array $contract): array
    {
        $found = [];
        foreach ((array) $contract['paths'] as $item) {
            $get = ((array) $item)['get'] ?? null;
            if (! is_array($get)) {
                continue;
            }
            $id = (string) $get['operationId'];
            foreach ((array) ($get['parameters'] ?? []) as $parameter) {
                $parameter = self::resolvedParameter($contract, (array) $parameter);
                $name = $parameter['name'] ?? null;
                if (($parameter['in'] ?? null) !== 'query' || ! in_array($name, ['limit', 'cursor'], true)) {
                    continue;
                }
                if (! is_string($parameter['description'] ?? null) || $parameter['description'] === '') {
                    $found[] = "{$id}: its {$name} carries no description";
                }
                if ($name !== 'limit') {
                    continue;
                }
                $schema = (array) ($parameter['schema'] ?? []);
                if (! isset($schema['default'])) {
                    $found[] = "{$id}: its limit carries no default";
                }
                $largest = (int) ($schema['maximum'] ?? 0);
                if ($largest > PageRequest::MAXIMUM_LIMIT && ! isset(self::LARGER_PAGES[$id])) {
                    $found[] = "{$id}: its largest page, {$largest}, is over ".PageRequest::MAXIMUM_LIMIT;
                }
            }
        }

        return $found;
    }

    /**
     * A parameter with its reference followed to the shared one.
     *
     * @param  array<string, mixed>  $contract  The contract.
     * @param  array<string, mixed>  $parameter  The parameter as written.
     * @return array<string, mixed>
     */
    private static function resolvedParameter(array $contract, array $parameter): array
    {
        if (isset($parameter['$ref']) && is_string($parameter['$ref'])) {
            $named = $contract['components']['parameters'][substr($parameter['$ref'], strlen('#/components/parameters/'))] ?? null;

            return is_array($named) ? $named : [];
        }

        return $parameter;
    }
}
