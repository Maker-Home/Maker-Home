<?php

declare(strict_types=1);

namespace Tests\Unit\SecondFactor;

use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Support\SecondFactor\StoredValueSearch;

/**
 * The search the second factor's tests make for a code in stored text (docs/design.md SEC-2, LOG-3): a code
 * of digits written as a value is found wherever it was written, and the same digits standing by chance
 * inside a moment's fraction of a second, a random id or a fingerprint are not; a long secret is found
 * anywhere.
 */
final class StoredValueSearchTest extends TestCase
{
    /** A code an app shows. */
    private const string CODE = '418914';

    public function test_a_code_written_as_a_value_is_found_however_it_was_written(): void
    {
        foreach ([
            '[{"code":"418914"}]',
            '[{"context":{"code":418914}}]',
            'The code 418914 was refused.',
            '<li><code>418914</code></li>',
            '{"message":"Typed:\n418914"}',
            (string) json_encode(['changes' => (string) json_encode(['line' => "first\n418914"])]),
        ] as $text) {
            $this->assertTrue(StoredValueSearch::holds($text, self::CODE), $text);
        }
    }

    public function test_the_same_digits_inside_a_moment_an_id_or_a_fingerprint_are_not_the_code(): void
    {
        $now = CarbonImmutable::now()->utc();
        foreach ([
            '{"created_at":"'.$now->format('Y-m-d H:i:s').'.418914+00"}',
            '{"at":"'.$now->format('Y-m-d\\TH:i:s').'.418914Z"}',
            '{"public_id":"7hrnPa418914HQFgmBoIyz"}',
            '{"fingerprint":"9f04a8418914cd7e"}',
            '{"id":14189140}',
        ] as $text) {
            $this->assertFalse(StoredValueSearch::holds($text, self::CODE), $text);
        }
    }

    public function test_a_long_secret_is_found_anywhere_it_stands(): void
    {
        $this->assertTrue(StoredValueSearch::holds('prefixJBSWY3DPEHPK3PXPsuffix', 'JBSWY3DPEHPK3PXP'));
        $this->assertFalse(StoredValueSearch::holds('nothing of it here', 'JBSWY3DPEHPK3PXP'));
    }

    public function test_an_empty_value_is_no_search(): void
    {
        $this->expectException(\LogicException::class);
        StoredValueSearch::holds('any text', '');
    }
}
