<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Agreements;

use App\Http\Requests\Agreements\PublishAgreementVersionRequest;
use App\Http\Resources\Agreements\AgreementVersion;
use App\Models\Agreements\Agreement as AgreementRecord;
use App\Services\Agreements\AgreementBook;

/**
 * Publish a new version of an agreement (docs/design.md AGR-1, AGR-3): its text takes effect at once,
 * it becomes the version a person signs, and it is announced. Everyone who signed an earlier version stays
 * current; only those signing from now on sign this one.
 */
final readonly class PublishAgreementVersion
{
    /**
     * @param  AgreementBook  $book  The agreements and their versions.
     */
    public function __construct(private AgreementBook $book) {}

    /**
     * Publish it.
     *
     * @param  PublishAgreementVersionRequest  $request  The text.
     * @param  AgreementRecord  $agreementKey  The agreement the path names.
     */
    public function __invoke(PublishAgreementVersionRequest $request, AgreementRecord $agreementKey): AgreementVersion
    {
        return AgreementVersion::of($agreementKey, $this->book->publish($agreementKey, $request->text()), true);
    }
}
