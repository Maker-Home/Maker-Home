<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Imports;

use App\Http\Requests\Imports\SettleGoneImportRecordRequest;
use App\Services\Imports\HandLinks;
use App\Services\Imports\ImportRuns;
use App\Support\Refusal;

/**
 * Settle a record linked here that the source no longer gives (docs/design.md MIG-3, R117, R251), with a
 * standing reauthentication: the import ends nothing by itself, so an admin says the record is dealt with.
 * Its link ends as settled, and it is listed and counted no more; for a membership the source bills, a
 * last day can be given, and each of its spans that reads later is corrected to it, in the caller's name.
 * A person's record also takes the person out of a household the source brought, their place ending
 * today, which is refused for the household's payer until someone else pays for it. Only a record that
 * the newest finished run of the whole source listed as no longer given is settled. While the server's
 * upgrade has not yet let a link end, it is refused as unavailable.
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
     * @return null|Refusal A refusal: `unknownReference` for a plugin that is not an import source in
     *                      use, or a record its newest whole run did not list as no longer given;
     *                      `runInProgress` while a run of the source waits or runs; `invalidArgument` naming
     *                      `endsOn` for a day given for a record that is not a membership's;
     *                      `inChargeElsewhere` for a day given for a membership this system bills;
     *                      `stillDependedOn` for the record of a person who pays for a household the
     *                      source brought; `unavailable` while the migration that lets a link end is
     *                      pending.
     */
    public function __invoke(SettleGoneImportRecordRequest $request): ?Refusal
    {
        $source = null;
        foreach ($this->runs->sources() as $one) {
            if ($one->id->value === $request->pluginId() && $one->recordId !== null) {
                $source = $one;
            }
        }
        if ($source === null) {
            return ImportRuns::notASource();
        }
        $settled = $this->links->settleGone($source, $request->type()->value, $request->sourceReference(), $request->endsOn());

        return $settled instanceof Refusal ? $settled : null;
    }
}
