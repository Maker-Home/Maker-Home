<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Agreements;

use App\Http\Requests\Agreements\CreateAgreementRequest;
use App\Http\Resources\Agreements\Agreement;
use App\Services\Agreements\AgreementBook;
use App\Support\Refusal;

/**
 * Make an agreement with the text of its first version (docs/design.md AGR-1, AGR-3, MEM-6), which takes
 * effect at once and is announced as published. Signatures never run out unless a lifetime is given.
 * Holding memberships, it holds from tomorrow a membership whose cover begins at pending until it is signed,
 * where agreements hold memberships here at all.
 */
final readonly class CreateAgreement
{
    /**
     * @param  AgreementBook  $book  The agreements.
     */
    public function __construct(private AgreementBook $book) {}

    /**
     * Make it.
     *
     * @param  CreateAgreementRequest  $request  Its facts and its first text.
     * @return Agreement|Refusal A refusal with code `agreementKeyTaken` naming `key` for a key in use already.
     */
    public function __invoke(CreateAgreementRequest $request): Agreement|Refusal
    {
        $agreement = $this->book->create($request->agreement());
        if ($agreement instanceof Refusal) {
            return $agreement;
        }

        return Agreement::of($agreement, $this->book->currentVersions([$agreement])[$agreement->id]);
    }
}
