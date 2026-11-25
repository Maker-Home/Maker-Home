<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Charges;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Payments\PaymentsSavedMethod;
use App\Models\People\Person;
use App\Services\Payments\PaymentsReader;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Payments\SavedMethodView;
use App\Support\Refusal;

/**
 * List a person's saved payment methods (docs/design.md PAY-3, PAY-20, POR-6): the one their renewals
 * are charged to, with the plugin of the payment company that keeps it, the hints that company gave, and whether it runs out before the
 * next renewal it would pay. Never a token. A member reads their own; who else may is the permission
 * function's (PRM-15). A caller who may not see the person's money is refused naming the permission that
 * shows it, exactly as for an id that names nobody, so nobody can count another's methods (R129).
 */
final readonly class ListPersonPaymentMethods
{
    /**
     * @param  PaymentsReader  $reader  The methods.
     * @param  PermissionAnswer  $permissions  Whether the caller sees the person's money.
     */
    public function __construct(
        private PaymentsReader $reader,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * One page of the person's saved methods.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return Page<PaymentsSavedMethod>|Refusal A refusal with code `permissionMissing` for a person whose money the
     *                                           caller may not see, or `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        if (! in_array(VisibilityClass::Money, $this->permissions->visibleClasses(Caller::of($request), $personId->publicId()), true)) {
            return RecordPermissions::notPermitted($request, VisibilityClass::Money);
        }
        $page = $this->reader->savedMethods($personId, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(static fn (SavedMethodView $view): PaymentsSavedMethod => PaymentsSavedMethod::of($view), $page->items), $page->nextCursor);
    }
}
