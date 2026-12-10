<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * One line of a record posted to the books (docs/design.md PAY-15): the account of the plain file it falls
 * under, or for a payment to a person their pay or a reimbursement, and its amount in minor units of the
 * record's currency. A line's amount is what it adds to that account: below nothing for an amount taken from it.
 */
final readonly class AccountingLine
{
    /** The account of an instructor's pay, which the books count toward the 1099 (QBO-4). */
    public const string PAY = 'Instructor pay';

    /** The account of a reimbursement, posted to the expense account its approval named (PAY-76). */
    public const string REIMBURSEMENT = 'Reimbursement';

    /**
     * @param  string  $account  The plain file's account, such as a type of line, a tax by its name or Credit; or {@see PAY} or {@see REIMBURSEMENT}.
     * @param  int  $amount  What it adds to the account, in minor units.
     * @param  string  $words  What it is, for a person reading the books.
     * @param  ?string  $taxName  For a tax, its name; null otherwise.
     * @param  ?SettingChoice  $expenseAccount  For a reimbursement, the expense account its approval named; null where it named none.
     */
    public function __construct(
        public string $account,
        public int $amount,
        public string $words,
        public ?string $taxName = null,
        public ?SettingChoice $expenseAccount = null,
    ) {}
}
