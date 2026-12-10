<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\AccountingPostings;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\AccountingPostings\CreateAccountingPayeeRequest;
use App\Http\Resources\AccountingPostings\AccountingPayeeLine;
use App\Models\People\Person;
use App\Services\Accounting\AccountingExport;
use App\Services\Accounting\AccountingPostings;
use App\Support\Refusal;

/**
 * Name a person's customer or vendor in the books (docs/design.md QBO-4, W-150): where a vendor of the
 * person's name already exists, the plugin matches none by itself and waits; the treasurer picks it, or
 * another, and presses Retry. It is kept at the accounting plugin the money settings name, for the company it
 * posts to, in place of any kept before, and every later posting refers to it. One id of a company is one
 * person's: an id another person holds is refused.
 */
final readonly class CreateAccountingPayee
{
    /**
     * @param  AccountingExport  $export  Which plugin.
     * @param  AccountingPostings  $postings  Keeps it.
     */
    public function __construct(
        private AccountingExport $export,
        private AccountingPostings $postings,
    ) {}

    /**
     * Keep it.
     *
     * @param  CreateAccountingPayeeRequest  $request  The id picked.
     * @param  Person  $personId  The person the path names.
     * @return AccountingPayeeLine|Refusal A refusal with code `unavailable` where no accounting plugin is on, or it is connected to no company;
     *                                     `takenByAnother` for an id of the company already another person's.
     */
    public function __invoke(CreateAccountingPayeeRequest $request, Person $personId): AccountingPayeeLine|Refusal
    {
        $chosen = $this->export->chosen();
        if ($chosen === null) {
            return new Refusal(RefusalCode::Unavailable, 'No accounting plugin is named in the money settings.', 'The setting accountingExportPlugin is empty.');
        }
        if ($chosen instanceof Refusal) {
            return $chosen;
        }
        $scope = $this->export->scopeOrRefusal();
        if ($scope instanceof Refusal) {
            return $scope;
        }
        $holder = $this->postings->payeeHolder((int) $chosen[0]->recordId, $scope->company, $request->payeeType(), $request->reference());
        if (($holder !== null && $holder !== $personId->id) || ! $this->postings->keepPayeeOf((int) $chosen[0]->recordId, $scope->company, $personId->id, $request->payeeType(), $request->reference(), $request->payeeName())) {
            return new Refusal(RefusalCode::TakenByAnother, 'That '.$request->payeeType()->value.' is already another person\'s in the books. Pick another.', 'The company\'s id is kept for another person.', ['reference' => 'Another person\'s.']);
        }

        return new AccountingPayeeLine($chosen[0]->name(), $request->payeeType(), $request->reference(), $request->payeeName());
    }
}
