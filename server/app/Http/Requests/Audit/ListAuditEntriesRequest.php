<?php

declare(strict_types=1);

namespace App\Http\Requests\Audit;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\DayRangeFields;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\DayRange;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of searching the audit trail (docs/design.md AUD-7): a span of time or a preset of days, who
 * acted, where the work that acted started, the integration key or personal token it was done with, the record, the type of entry, the
 * operation, the request, the transaction, the person the entries are about and the system setting they
 * are about, each optional, and the page, as {@see AuditTrailFields} reads them.
 */
#[Describes('Only entries at or after this time.', field: 'from')]
#[Describes('Only entries before this time.', field: 'to')]
#[Describes(DayRange::DESCRIPTION, field: 'datePreset', checkedBeyondRules: true)]
#[Describes('Only what this person did.', field: 'actorPersonId')]
#[Describes('Only what work that started in one of these places did, by their values with a comma between, as `request,commandLine`: `request` for a call to the API or a sign-in page, `commandLine` for a command run on the server, `job` for a queued or scheduled job and `import` for an import (AUD-4). Left out for every origin.', field: 'actorOrigin')]
#[Describes('Only what was done with this integration key.', field: 'integrationKeyId')]
#[Describes('Only what was done with this personal token, revoked or ended since or not.', field: 'personalTokenId')]
#[Describes('Only entries about this type of record. Used with recordId.', field: 'recordType')]
#[Describes('Only entries about this record.', field: 'recordId')]
#[Describes('Only entries of this type.', field: 'type')]
#[Describes('Only entries made through this operation.', field: 'operationId')]
#[Describes('Only entries this request led to (LOG-2).', field: 'requestId')]
#[Describes('Only entries this transaction committed (AUD-1), by the `transactionId` an entry carries. For an entry written before the trail kept it, the entry\'s own id.', field: 'transactionId')]
#[Describes('Only entries about this person: what was done to their record, what they did and what was done for them, under their id and the ids of the records merged into theirs.', field: 'aboutPersonId')]
#[Describes('Only entries about the system setting of this key: every value it was given, changed or put back to its default, across the rows that held it.', field: 'settingKey')]
#[Filter('from', reads: 'at')]
#[Filter('to', reads: 'at')]
#[Filter('datePreset', reads: 'at')]
#[DayRange(from: 'from', to: 'to', preset: 'datePreset', moments: true)]
#[Filter('actorPersonId', reads: 'actor')]
#[Filter('actorOrigin', reads: 'actor')]
#[Filter('integrationKeyId', reads: 'credential')]
#[Filter('personalTokenId', reads: 'credential')]
#[Filter('recordType', reads: 'record')]
#[Filter('recordId', reads: 'record')]
#[Filter('type')]
#[Filter('operationId')]
#[Filter('requestId')]
#[Filter('transactionId')]
#[Filter('aboutPersonId', reads: 'record')]
#[Filter('settingKey', reads: 'record')]
final class ListAuditEntriesRequest extends ApiRequest
{
    use AuditTrailFields;
    use DayRangeFields;
    use PagedRequest;
}
