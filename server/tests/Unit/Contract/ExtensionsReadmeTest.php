<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Enums\Catalogue\CredentialChange;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Contract\NoIfMatch;
use App\Enums\Contract\RateLimitTargetType;
use App\Services\Contract\ContractFiles;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Every extension the contract carries, each key that begins `x-`, has a row in `api/README.md`, and a row
 * that lists an extension's values lists exactly its enum's (API-9).
 */
#[Group('rules')]
final class ExtensionsReadmeTest extends TestCase
{
    /**
     * The extensions whose row lists their values: the enum the values are, and the row's other words in
     * backticks, which name its fields, a header or a catalogue.
     *
     * @var array<string, array{0: class-string<\BackedEnum>, 1: list<string>}>
     */
    private const array VALUES = [
        'x-reauthentication' => [Reauthentication::class, ['reauthentication']],
        'x-credentialChange' => [CredentialChange::class, ['credentialChanges']],
        'x-rateLimitTarget' => [RateLimitTargetType::class, ['by', 'name', 'setting']],
        'x-ifMatch' => [NoIfMatch::class, ['of', 'readOperationId', 'shapes', 'none', 'If-Match']],
    ];

    public function test_every_extension_of_the_contract_has_a_row_and_each_list_of_values_is_its_enums(): void
    {
        $files = $this->app->make(ContractFiles::class);
        $readme = (string) file_get_contents(dirname($files->contractPath()).'/README.md');

        $this->assertSame([], self::problems($readme, ContractFiles::read($files->contractPath()), self::VALUES));
    }

    public function test_the_check_names_an_extension_with_no_row_and_a_row_whose_values_are_not_its_enums(): void
    {
        $readme = "| Extension | Value |\n|---|---|\n| `x-permission` | A key, or `public` |\n| `x-reauthentication` | `none`, `each` or `always` |\n";
        $contract = ['paths' => ['/tools' => ['get' => ['x-permission' => 'public', 'x-reauthentication' => 'none', 'x-scopes' => []]]]];

        $this->assertSame([
            'x-reauthentication: the row names always, which is no value of '.Reauthentication::class,
            'x-reauthentication: the row does not name recent, recentForOthers',
            'x-scopes: the contract carries it and api/README.md has no row for it',
        ], self::problems($readme, $contract, ['x-reauthentication' => [Reauthentication::class, []]]));
    }

    /**
     * What the README leaves unsaid or says wrongly of the contract's extensions.
     *
     * @param  string  $readme  The text of `api/README.md`.
     * @param  array<array-key, mixed>  $contract  The decoded contract.
     * @param  array<string, array{0: class-string<\BackedEnum>, 1: list<string>}>  $values  The extensions whose rows list values.
     * @return list<string>
     */
    private static function problems(string $readme, array $contract, array $values): array
    {
        $rows = [];
        foreach (explode("\n", $readme) as $line) {
            $cells = array_map(trim(...), explode('|', trim($line, " |\t")));
            if (! str_starts_with($line, '| `x-')) {
                continue;
            }
            preg_match_all('/`(x-[A-Za-z]+)`/', $cells[0], $keys);
            foreach ($keys[1] as $key) {
                $rows[$key] = implode(' | ', array_slice($cells, 1));
            }
        }
        $problems = [];
        foreach ($values as $key => [$enum, $others]) {
            preg_match_all('/`([^`]+)`/', $rows[$key] ?? '', $words);
            $named = array_values(array_diff(array_unique($words[1]), $others));
            $cases = array_map(static fn (\BackedEnum $case): string => (string) $case->value, $enum::cases());
            foreach (array_diff($named, $cases) as $word) {
                $problems[] = "{$key}: the row names {$word}, which is no value of {$enum}";
            }
            $unnamed = array_values(array_diff($cases, $named));
            if ($unnamed !== []) {
                $problems[] = "{$key}: the row does not name ".implode(', ', $unnamed);
            }
        }
        $carried = [];
        self::extensions($contract, $carried);
        ksort($carried, SORT_STRING);
        foreach (array_keys($carried) as $key) {
            if (! isset($rows[$key])) {
                $problems[] = "{$key}: the contract carries it and api/README.md has no row for it";
            }
        }

        return $problems;
    }

    /**
     * Every key that begins `x-` anywhere in a part of the contract.
     *
     * @param  array<array-key, mixed>  $part  The part.
     * @param  array<string, true>  $carried  The keys found so far.
     */
    private static function extensions(array $part, array &$carried): void
    {
        foreach ($part as $key => $value) {
            if (is_string($key) && str_starts_with($key, 'x-')) {
                $carried[$key] = true;
            }
            if (is_array($value)) {
                self::extensions($value, $carried);
            }
        }
    }
}
