<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Recovery\RecoveryCaseInclude;
use App\Http\Resources\Recovery\RecoveryCaseCharge;
use App\Models\Recovery\RecoveryCase;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * A case's charges as an include of its read (API-25, PAY-22): the first page of the list of the charge that
 * failed and every charge since that pays its lines, the oldest first, 25 to a page, which
 * listRecoveryCaseCharges goes on from. Both build their page here, so a page and its cursor are the same
 * wherever they are read.
 */
final readonly class RecoveryCaseChargesInclude implements RecordInclude
{
    /** How many charges the include holds. */
    public const int SIZE = 25;

    /** The most statements a page is read in: the case as it stands, which reads its charges with it. */
    private const int STATEMENTS = 14;

    /**
     * @param  RecoveryReader  $reader  The case as it stands.
     * @param  CursorPager  $pager  Pages the lines.
     */
    public function __construct(
        private RecoveryReader $reader,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the case's charges, the oldest first.
     *
     * @return Page<RecoveryCaseCharge>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(RecoveryCase $case, PageRequest $page): Page|Refusal
    {
        $charges = array_map(RecoveryCaseCharge::of(...), $this->reader->view($case)->charges);

        return $this->pager->slice($charges, $page, static fn (RecoveryCaseCharge $charge): string => $charge->chargeId->value, boundTo: 'recoveryCaseCharges:'.$case->public_id);
    }

    /**
     * Its name: charges.
     */
    #[\Override]
    public function name(): RecoveryCaseInclude
    {
        return RecoveryCaseInclude::Charges;
    }

    /**
     * The list's own permission, and its mine twin.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyRecoveryCaseView, Permission::MoneyRecoveryCaseMineView];
    }

    /**
     * It asks no reauthentication.
     */
    #[\Override]
    public function reauthentication(): Reauthentication
    {
        return Reauthentication::None;
    }

    /**
     * The list's own scopes: a case's link reads the charges that pay its case.
     *
     * @return non-empty-list<TokenScope>
     */
    #[\Override]
    public function scopes(): array
    {
        return [TokenScope::Everything, TokenScope::PayLink];
    }

    /**
     * None of its own: the read of the case already asks the payer's money.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The statements that read the case as it stands, its charges with it.
     */
    #[\Override]
    public function statements(): int
    {
        return self::STATEMENTS;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listRecoveryCaseCharges';
    }

    /**
     * 25, as the case's page shows them.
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
     * The first page of the case's charges, with the list's total.
     *
     * @param  object  $record  The case, a {@see RecoveryCase}.
     * @return Page<RecoveryCaseCharge>|Refusal
     *
     * @throws \LogicException When the record is not a case.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof RecoveryCase) {
            throw new \LogicException('The charges are an include of a recovery case.');
        }

        return $this->page($record, new PageRequest(null, self::SIZE, returnTotalSize: true));
    }
}
