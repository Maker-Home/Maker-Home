<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Billing\AccountInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Payments\PaymentsSavedMethod;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Payments\SavedMethodView;
use App\Support\Refusal;

/**
 * A payer's saved payment methods as an include of the read of their account (docs/design.md API-25, R577,
 * PAY-3, PAY-32): the first page of the list of them, ten to a page, which listPersonPaymentMethods goes on
 * from. Both build their page here, so a page and its cursor are the same wherever they are read. A caller given
 * the account is shown the payer's money, which the list asks besides.
 */
final readonly class AccountPaymentMethodsInclude implements RecordInclude
{
    /** How many methods the include holds. */
    private const int SIZE = 10;

    /**
     * @param  PaymentsReader  $reader  The methods.
     */
    public function __construct(
        private PaymentsReader $reader,
    ) {}

    /**
     * One page of the payer's saved methods.
     *
     * @param  Person  $payer  The payer.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<PaymentsSavedMethod>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Person $payer, PageRequest $page): Page|Refusal
    {
        $found = $this->reader->savedMethods($payer, $page);
        if ($found instanceof Refusal) {
            return $found;
        }

        return $found->withItems(array_map(static fn (SavedMethodView $view): PaymentsSavedMethod => PaymentsSavedMethod::of($view), $found->items));
    }

    /**
     * Its name: paymentMethods.
     */
    #[\Override]
    public function name(): AccountInclude
    {
        return AccountInclude::PaymentMethods;
    }

    /**
     * The list's own permission, and its mine twin.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyPaymentMethodView, Permission::MoneyPaymentMethodMineView];
    }

    /**
     * It asks no reauthentication, as the list asks none.
     */
    #[\Override]
    public function reauthentication(): Reauthentication
    {
        return Reauthentication::None;
    }

    /**
     * The list's own scopes.
     *
     * @return non-empty-list<TokenScope>
     */
    #[\Override]
    public function scopes(): array
    {
        return [TokenScope::Everything];
    }

    /**
     * None of its own: the read of the account already asks the payer's money, the class its list names.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * Twelve: the page, and each fact its rows name, read once for the whole page. Two more count the list's total.
     */
    #[\Override]
    public function statements(): int
    {
        return 12;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listPersonPaymentMethods';
    }

    /**
     * Ten, as the account's page shows them.
     */
    #[\Override]
    public function size(): int
    {
        return self::SIZE;
    }

    /**
     * None: it is a list.
     */
    #[\Override]
    public function resource(): ?string
    {
        return null;
    }

    /**
     * The first page of the payer's saved methods, with the list's total.
     *
     * @param  object  $record  The payer, a {@see Person}.
     * @param  Caller  $caller  Who is calling.
     * @return Page<PaymentsSavedMethod>|Refusal
     *
     * @throws \LogicException When the record is not a person.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The saved methods are an include of a payer\'s account.');
        }

        return $this->page($record, new PageRequest(null, self::SIZE, returnTotalSize: true));
    }
}
