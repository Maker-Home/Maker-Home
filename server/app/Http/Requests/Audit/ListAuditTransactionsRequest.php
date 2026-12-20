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
 * The input of reading the audit trail by transaction (docs/design.md AUD-1, AUD-7): the filters of
 * searching its entries, as {@see AuditTrailFields} reads them, each finding the transactions that hold an
 * entry it asks for, and the page.
 */
#[Describes('Only transactions with an entry at or after this time.', field: 'from')]
#[Describes('Only transactions with an entry before this time.', field: 'to')]
#[Describes(DayRange::DESCRIPTION, field: 'datePreset', checkedBeyondRules: true)]
#[Describes('Only what this person did.', field: 'actorPersonId')]
#[Describes('Only what work that started in one of these places did, by their values with a comma between, as `request,commandLine`: `request` for a call to the API or a sign-in page, `commandLine` for a command run on the server, `job` for a queued or scheduled job and `import` for an import (AUD-4). Left out for every origin.', field: 'actorOrigin')]
#[Describes('Only what was done with this integration key.', field: 'integrationKeyId')]
#[Describes('Only what was done with this personal token, revoked or ended since or not.', field: 'personalTokenId')]
#[Describes('Only transactions with an entry about this type of record. Used with recordId.', field: 'recordType')]
#[Describes('Only transactions with an entry about this record.', field: 'recordId')]
#[Describes('Only transactions with an entry of this type.', field: 'type')]
#[Describes('Only transactions made through this operation.', field: 'operationId')]
#[Describes('Only transactions this request led to (LOG-2).', field: 'requestId')]
#[Describes('Only this transaction (AUD-1), by its id.', field: 'transactionId')]
#[Describes('Only transactions with an entry about this person: what was done to their record, what they did and what was done for them, under their id and the ids of the records merged into theirs.', field: 'aboutPersonId')]
#[Describes('Only transactions with an entry about the system setting of this key: every value it was given, changed or put back to its default, across the rows that held it.', field: 'settingKey')]
#[Filter('from', reads: 'at')]
#[Filter('to', reads: 'at')]
#[Filter('datePreset', reads: 'at')]
#[DayRange(from: 'from', to: 'to', preset: 'datePreset', moments: true)]
#[Filter('actorPersonId', reads: 'actor')]
#[Filter('actorOrigin', reads: 'actor')]
#[Filter('integrationKeyId', reads: 'credential')]
#[Filter('personalTokenId', reads: 'credential')]
#[Filter('recordType', reads: 'entries')]
#[Filter('recordId', reads: 'entries')]
#[Filter('type', reads: 'entries')]
#[Filter('operationId')]
#[Filter('requestId')]
#[Filter('transactionId', reads: 'id')]
#[Filter('aboutPersonId', reads: 'entries')]
#[Filter('settingKey', reads: 'entries')]
final class ListAuditTransactionsRequest extends ApiRequest
{
    use AuditTrailFields;
    use DayRangeFields;
    use PagedRequest;
}
