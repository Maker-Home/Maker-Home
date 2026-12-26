<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\ContractFiles;
use Tests\TestCase;

/**
 * Each code of the catalogue of refusals is one a client meets (API-3): some response names it among the codes it
 * can carry, or it is given in a field of a record, which the census names.
 */
final class RefusalCodesContractTest extends TestCase
{
    /** Where the contract names a schema of its own. */
    private const string SCHEMAS = '#/components/schemas/';

    /**
     * The codes no response carries, each with the field of a record it is given in, as `schema.property`. A census
     * that only shrinks.
     */
    public const array GIVEN_IN_A_FIELD = [
        'needsPerson' => 'accountingPosting.lastFaultCode',
        'goneThere' => 'accountingPosting.lastFaultCode',
    ];

    public function test_each_refusal_code_is_carried_by_a_response_or_given_in_a_field(): void
    {
        $this->assertSame([], self::findings(ContractFiles::read($this->app->make(ContractFiles::class)->contractPath())));
    }

    public function test_the_walk_fails_a_code_nothing_carries_and_a_census_line_whose_field_holds_no_code(): void
    {
        $contract = ContractFiles::read($this->app->make(ContractFiles::class)->contractPath());
        $contract['x-catalogues']['refusalCodes']['sketchRefused'] = ['status' => 400, 'meaning' => 'A sketch.'];
        $contract['components']['schemas']['accountingPosting']['properties']['lastFaultCode'] = ['type' => ['string', 'null']];

        $this->assertSame([
            'needsPerson: GIVEN_IN_A_FIELD names accountingPosting.lastFaultCode, which is no field holding a refusal code',
            'goneThere: GIVEN_IN_A_FIELD names accountingPosting.lastFaultCode, which is no field holding a refusal code',
            'sketchRefused: no response carries it, and GIVEN_IN_A_FIELD does not name it',
        ], self::findings($contract));
    }

    /**
     * What is wrong with the refusal codes of a contract: a key of `x-catalogues.refusalCodes` that no response's
     * `x-refusalCodes` names, unless {@see self::GIVEN_IN_A_FIELD} names it with a property whose schema is a
     * refusal code; and a census line for a code some response carries.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @return list<string>
     */
    private static function findings(array $contract): array
    {
        $carried = self::carried($contract);
        $findings = [];
        foreach (array_keys((array) ($contract['x-catalogues']['refusalCodes'] ?? [])) as $code) {
            $code = (string) $code;
            $field = self::GIVEN_IN_A_FIELD[$code] ?? null;
            if (isset($carried[$code])) {
                if ($field !== null) {
                    $findings[] = "{$code}: a response carries it, so GIVEN_IN_A_FIELD names it for nothing";
                }

                continue;
            }
            if ($field === null) {
                $findings[] = "{$code}: no response carries it, and GIVEN_IN_A_FIELD does not name it";

                continue;
            }
            if (! self::holdsACode($contract, $field)) {
                $findings[] = "{$code}: GIVEN_IN_A_FIELD names {$field}, which is no field holding a refusal code";
            }
        }

        return $findings;
    }

    /**
     * The codes the responses of a contract carry, by code.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @return array<string, true>
     */
    private static function carried(array $contract): array
    {
        $carried = [];
        $walk = static function (mixed $node) use (&$walk, &$carried): void {
            if (! is_array($node)) {
                return;
            }
            if (is_array($node['x-refusalCodes'] ?? null)) {
                foreach ($node['x-refusalCodes'] as $code) {
                    $carried[(string) $code] = true;
                }
            }
            foreach ($node as $child) {
                $walk($child);
            }
        };
        $walk($contract['paths'] ?? []);
        $walk($contract['components']['responses'] ?? []);

        return $carried;
    }

    /**
     * Whether a property, `schema.property`, is a refusal code or one or null.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @param  string  $field  The property.
     */
    private static function holdsACode(array $contract, string $field): bool
    {
        [$schema, $property] = explode('.', $field, 2) + [1 => ''];
        $found = (array) ($contract['components']['schemas'][$schema]['properties'][$property] ?? []);
        $references = [$found['$ref'] ?? null];
        foreach ((array) ($found['anyOf'] ?? $found['oneOf'] ?? []) as $part) {
            $references[] = is_array($part) ? $part['$ref'] ?? null : null;
        }

        return in_array(self::SCHEMAS.'refusalCode', $references, true);
    }
}
