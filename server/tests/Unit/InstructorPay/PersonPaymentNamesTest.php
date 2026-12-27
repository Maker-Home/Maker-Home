<?php

declare(strict_types=1);

namespace Tests\Unit\InstructorPay;

use App\Enums\Catalogue\Permission;
use PHPUnit\Framework\TestCase;

/**
 * The committed contract and the catalogue of permissions name a person payment and a person earning (INS-4,
 * INS-6).
 */
final class PersonPaymentNamesTest extends TestCase
{
    /** The operation ids the two records are known by. */
    private const array OPERATIONS = [
        'listAllPersonEarnings', 'listPersonPersonEarnings', 'approvePersonEarning', 'correctPersonEarning',
        'listPersonPaymentsDue', 'listAllPersonPayments', 'recordPersonPayment', 'readPersonPayment',
        'voidPersonPayment', 'listPersonPersonPayments',
    ];

    /** Their permission keys. */
    private const array PERMISSIONS = [
        'money.personEarning.approve', 'money.personEarning.correct', 'money.personEarning.mine.view', 'money.personEarning.view',
        'money.personPayment.create', 'money.personPayment.mine.view', 'money.personPayment.view', 'money.personPayment.void',
    ];

    public function test_the_contract_the_catalogue_and_the_enum_carry_the_names(): void
    {
        $contract = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/api/openapi.json'), true, flags: JSON_THROW_ON_ERROR);
        $operations = [];
        foreach ($contract['paths'] as $methods) {
            foreach ($methods as $operation) {
                if (is_array($operation) && isset($operation['operationId'])) {
                    $operations[] = $operation['operationId'];
                }
            }
        }
        $catalogue = array_keys($contract['x-catalogues']['permissions']);

        $this->assertSame([], array_values(array_diff(self::OPERATIONS, $operations)), 'The contract read is the one that holds the operations.');
        $this->assertSame([], array_values(array_diff(self::PERMISSIONS, $catalogue)), 'The catalogue read is the one that holds the keys.');
        $enum = array_map(static fn (Permission $permission): string => $permission->value, Permission::cases());
        $this->assertSame([], array_values(array_diff(self::PERMISSIONS, $enum)), 'The enum read is the one that holds the keys.');
    }
}
