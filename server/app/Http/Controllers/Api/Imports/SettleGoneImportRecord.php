<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Imports;

use App\Http\Requests\Imports\SettleGoneImportRecordRequest;
use App\Services\Imports\HandLinks;
use App\Services\Imports\ImportRuns;
use App\Support\Refusal;

/**
 * Settle a record linked here that the source no longer gives (docs/design.md MIG-3, R117, R251), with a
 * fresh proof each time: the import ends nothing by itself, so an admin says the record is dealt with.
 * Its link ends as settled, and it is listed and counted no more; for a membership the source bills, a
 * last day can be given, and each of its spans that reads later is corrected to it. Only a record that
 * the newest finished run of the whole source listed as no longer given is settled.
 */
final readonly class SettleGoneImportRecord
{
    /**
     * @param  ImportRuns  $runs  The import sources in use.
     * @param  HandLinks  $links  Settles the record.
     */
    public function __construct(
        private ImportRuns $runs,
        private HandLinks $links,
    ) {}

    /**
     * Settle it.
     *
     * @param  SettleGoneImportRecordRequest  $request  The source, the record and the membership's last day.
     * @return null|Refusal A refusal: `unknownReference` for a provider that is not an import source in
     *                      use, or a record its newest whole run did not list as no longer given;
     *                      `runInProgress` while a run of the source waits or runs; `malformed` naming
     *                      `endsOn` for a day given for a record that is not a membership's;
     *                      `inChargeElsewhere` for a day given for a membership this system bills.
     */
    public function __invoke(SettleGoneImportRecordRequest $request): ?Refusal
    {
        $source = null;
        foreach ($this->runs->sources() as $one) {
            if ($one->id->value === $request->providerId() && $one->recordId !== null) {
                $source = $one;
            }
        }
        if ($source === null) {
            return ImportRuns::notASource();
        }
        $settled = $this->links->settleGone($source, $request->kind()->value, $request->sourceReference(), $request->endsOn());

        return $settled instanceof Refusal ? $settled : null;
    }
}
