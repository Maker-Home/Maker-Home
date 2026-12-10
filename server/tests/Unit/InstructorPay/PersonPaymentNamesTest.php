<?php

declare(strict_types=1);

namespace Tests\Unit\InstructorPay;

use App\Enums\Catalogue\Permission;
use PHPUnit\Framework\TestCase;

/**
 * The payment that hands money to a person is a person payment and the line it pays a person earning
 * (docs/design.md INS-4, INS-6): the committed contract and the catalogue of permissions carry the new names,
 * and the old operation ids and permission keys are gone from both.
 */
final class PersonPaymentNamesTest extends TestCase
{
    /** The operation ids the two records were known by, gone. */
    private const array OLD_OPERATIONS = [
        'listInstructorEarnings', 'listPersonInstructorEarnings', 'approveInstructorEarning', 'correctInstructorEarning',
        'listInstructorPaymentsDue', 'listInstructorPayments', 'recordInstructorPayment', 'readInstructorPayment',
        'voidInstructorPayment', 'listPersonInstructorPayments',
    ];

    /** The operation ids they are known by now. */
    private const array NEW_OPERATIONS = [
        'listAllPersonEarnings', 'listPersonPersonEarnings', 'approvePersonEarning', 'correctPersonEarning',
        'listPersonPaymentsDue', 'listAllPersonPayments', 'recordPersonPayment', 'readPersonPayment',
        'voidPersonPayment', 'listPersonPersonPayments',
    ];

    /** The permission keys, old to new. */
    private const array PERMISSIONS = [
        'money.instructorEarning.approve' => 'money.personEarning.approve',
        'money.instructorEarning.correct' => 'money.personEarning.correct',
        'money.instructorEarning.mine.view' => 'money.personEarning.mine.view',
        'money.instructorEarning.view' => 'money.personEarning.view',
        'money.instructorPayment.create' => 'money.personPayment.create',
        'money.instructorPayment.mine.view' => 'money.personPayment.mine.view',
        'money.instructorPayment.view' => 'money.personPayment.view',
        'money.instructorPayment.void' => 'money.personPayment.void',
    ];

    public function test_the_contract_and_the_catalogue_carry_the_new_names_and_not_the_old(): void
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

        $this->assertSame([], array_values(array_diff(self::NEW_OPERATIONS, $operations)), 'The contract read is the one that holds the operations.');
        $this->assertSame([], array_values(array_intersect(self::OLD_OPERATIONS, $operations)));
        $this->assertSame([], array_values(array_diff(self::PERMISSIONS, $catalogue)), 'The catalogue read is the one that holds the keys.');
        $this->assertSame([], array_values(array_intersect(array_keys(self::PERMISSIONS), $catalogue)));
        $enum = array_map(static fn (Permission $permission): string => $permission->value, Permission::cases());
        $this->assertSame([], array_values(array_diff(self::PERMISSIONS, $enum)), 'The enum read is the one that holds the keys.');
        $this->assertSame([], array_values(array_intersect(array_keys(self::PERMISSIONS), $enum)));
    }
}
