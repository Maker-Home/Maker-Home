<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Recovery\RecoveryCaseInclude;
use App\Http\Resources\Recovery\RecoveryCaseLine;
use App\Models\Recovery\RecoveryCase;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Recovery\RecoveryCaseLineView;
use App\Support\Refusal;

/**
 * A case's lines as an include of its read (API-25, PAY-22): the first page of the list of the invoice lines
 * it is open for, with what each still owes, in the order they were added, 25 to a page, which
 * listRecoveryCaseLines goes on from. Both build their page here, so a page and its cursor are the same
 * wherever they are read.
 */
final readonly class RecoveryCaseLinesInclude implements RecordInclude
{
    /** How many lines the include holds. */
    public const int SIZE = 25;

    /** The most statements a page is read in: the case as it stands, which reads its lines with it. */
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
     * One page of the case's lines, in the order they were added.
     *
     * @return Page<RecoveryCaseLine>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(RecoveryCase $case, PageRequest $page): Page|Refusal
    {
        $view = $this->reader->view($case);
        $lines = array_map(static fn (RecoveryCaseLineView $line): RecoveryCaseLine => RecoveryCaseLine::of($line, $view->currency), $view->lines);

        return $this->pager->slice($lines, $page, static fn (RecoveryCaseLine $line): string => $line->lineId->value, boundTo: 'recoveryCaseLines:'.$case->public_id);
    }

    /**
     * Its name: lines.
     */
    #[\Override]
    public function name(): RecoveryCaseInclude
    {
        return RecoveryCaseInclude::Lines;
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
     * The list's own scopes: a case's link reads what its case owes.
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
     * The statements that read the case as it stands, its lines with it.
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
        return 'listRecoveryCaseLines';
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
     * The first page of the case's lines, with the list's total.
     *
     * @param  object  $record  The case, a {@see RecoveryCase}.
     * @return Page<RecoveryCaseLine>|Refusal
     *
     * @throws \LogicException When the record is not a case.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof RecoveryCase) {
            throw new \LogicException('The lines are an include of a recovery case.');
        }

        return $this->page($record, new PageRequest(null, self::SIZE, returnTotalSize: true));
    }
}
