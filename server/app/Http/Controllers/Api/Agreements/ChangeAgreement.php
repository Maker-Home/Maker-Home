<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Agreements;

use App\Http\Requests\Agreements\ChangeAgreementRequest;
use App\Http\Resources\Agreements\Agreement;
use App\Models\Agreements\Agreement as AgreementRecord;
use App\Services\Agreements\AgreementBook;

/**
 * Change an agreement's name, whether it holds memberships and how long a signature counts (docs/design.md
 * AGR-1, AGR-3, MEM-6). Its key and its versions never change: a change of wording is a new version. A
 * lifetime set or lifted applies to every signature from then on, as being current is derived when asked.
 */
final readonly class ChangeAgreement
{
    /**
     * @param  AgreementBook  $book  The agreements.
     */
    public function __construct(private AgreementBook $book) {}

    /**
     * Change it.
     *
     * @param  ChangeAgreementRequest  $request  What changes.
     * @param  AgreementRecord  $agreementKey  The agreement the path names.
     */
    public function __invoke(ChangeAgreementRequest $request, AgreementRecord $agreementKey): Agreement
    {
        $agreement = $this->book->change($agreementKey, $request->change());

        return Agreement::of($agreement, $this->book->currentVersions([$agreement])[$agreement->id]);
    }
}
