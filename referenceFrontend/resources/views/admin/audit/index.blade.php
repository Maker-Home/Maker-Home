{{--
    The audit trail (App\Http\Controllers\Admin\Audit\ListAuditEntries): a search by time, by who, by
    record, by a setting's key, by the person it is about, by type, by operation and by request, and the
    entries found, each with who did it, through what, from where, and each field's change as its audit
    class allows.

    Each entry is one row of a table that stacks on a phone. What made a row tall is folded under it: its
    changes, with the link to everything done in the same request. A fold is a <details> element, so it
    opens on a press with script off. The type of entry is asked as plain choices; the other filters are
    typed. The record's id and the request's id are set by the links in an entry, so their fields are
    drawn only while they are set, to be seen and cleared.

    Every value of the contract's lists is put in words here, with App\Support\Admin\Words for a value
    this page does not know. The API names a person, a key and a record by its id alone, so those are
    shown as ids until it gives their names.

    The header offers Saved views and Export of the list's report, with the filters as it takes them
    ($reportFilters).
--}}
@inject('organizationTime', 'App\Services\Admin\OrganizationTime')
@php
    use App\Support\Admin\Words;

    $named = static fn (mixed $value): string => is_string($value) ? $value : ($value instanceof BackedEnum ? (string) $value->value : '');
    // A value of one of the contract's lists, in words; nothing where there is none.
    $words = static fn (mixed $value): string => $value instanceof BackedEnum || (is_string($value) && $value !== '') ? Words::of($value) : '';
    // A value a change held: Yes or No for true or false, a moment in the organization's time, and any
    // other value as the text the API sent.
    $value = static function (mixed $held) use ($organizationTime): string {
        if ($held === null) {
            return '—';
        }
        if (is_bool($held)) {
            return $held ? 'Yes' : 'No';
        }
        if (is_string($held)) {
            $moment = preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $held) === 1 ? date_create_immutable($held) : false;

            return $moment instanceof DateTimeImmutable ? $organizationTime->show($moment) : $held;
        }

        return (string) json_encode($held, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    };
    $typeWords = static fn (mixed $type): string => match ($named($type)) {
        'change' => 'Change',
        'sensitiveRead' => 'Sensitive details viewed',
        'signIn' => 'Sign-in',
        'security' => 'Security alert',
        default => $words($type),
    };
    $typeBadge = static fn (string $type): string => match ($type) {
        'security' => 'bg-warning-lt',
        'sensitiveRead' => 'bg-info-lt',
        'signIn' => 'bg-azure-lt',
        default => 'bg-secondary-lt',
    };
    // Who did it, where a word says it: a person is named by their id alone.
    $actorWords = static fn (mixed $type): string => match ($named($type)) {
        'person' => '',
        'integrationKey' => 'API key',
        'system' => 'The system',
        'commandLine' => 'A system admin, on the server',
        'link' => 'Someone with an emailed link',
        default => $words($type),
    };
    // Why the system acted, from the cause the server wrote.
    $causeWords = static function (string $cause) use ($words): string {
        [$head] = explode(':', $cause, 2);

        return match (true) {
            $head === 'scheduledJob' => 'By a scheduled task',
            $head === 'queuedJob' => 'By a background task',
            $head === 'importRun' => 'By an import run',
            $head === 'deferredSteps' => 'By a database update',
            $head === 'install' => 'Set up when the system was installed',
            $cause === 'signInPage' => 'On the sign-in page',
            $cause === 'tokenAddress' => 'While signing in',
            $cause === 'publicCall' => 'From a public page, by someone not signed in',
            $cause === 'frontendSignIn' => 'While signing in on this site',
            $cause === 'checkoutDeclines' => 'Too many declined payments on the public pages',
            $cause === 'sampleData' => 'Sample data',
            str_contains($cause, '.') => 'Scheduled task: '.mb_strtolower(implode(' ', array_map(Words::of(...), explode('.', $cause)))),
            default => $words($cause),
        };
    };
    // What the credential was, where it adds to who did it; nothing where it does not.
    $credentialWords = static fn (mixed $type): string => match ($named($type)) {
        'token' => 'Signed in',
        'personalToken' => 'With a personal access token',
        'integrationKey', 'commandLine' => '',
        'none' => 'Not signed in',
        'link' => 'With an emailed link',
        'handOver' => 'On an admin\'s device, lent to them',
        default => $words($type),
    };
    // What the sign-in was limited to; nothing where it was not, or where the credential says it.
    $scopeWords = static fn (mixed $scope): string => match ($named($scope)) {
        '', 'everything', 'personalToken', 'handOver' => '',
        'payLink' => 'a link to pay what is overdue',
        'confirmSubscriptionLink' => 'a link to confirm a mailing list',
        'subscriptionsLink' => 'a link to manage mailing lists',
        'stopDonationLink' => 'a link to stop a donation',
        default => mb_strtolower($words($scope)),
    };
    // The type of record, in words where its split name does not read well.
    $recordWords = static fn (string $type): string => match ($type) {
        'roleGrant' => 'Role given to a person',
        'rolePermissionApart' => 'Extra permission on a role',
        'client' => 'App',
        'signInSession' => 'Sign-in',
        'reauthentication' => 'Confirming it is you',
        'singlePurposeLink' => 'Emailed link',
        'linkExchange' => 'Use of an emailed link',
        'signInLink' => 'Sign-in link',
        'authenticator' => 'Authenticator app',
        'contactPoint' => 'Contact detail',
        'signInAddressChange' => 'Sign-in email change',
        'signInAddressCheck' => 'Sign-in email confirmation',
        'guardianship' => 'Guardian',
        'personPhoto' => 'Photo',
        'profileFieldValue' => 'Profile answer',
        'agreementSignature' => 'Signature on an agreement',
        'membershipPeriod' => 'Paid period of a membership',
        'membershipPeriodCorrection' => 'Correction to a paid period',
        'planGracePeriod' => 'Grace period of a plan',
        'accountBillingDay' => 'Billing day',
        'paymentAllocation' => 'Payment applied to an invoice',
        'invoiceAdjustment' => 'Void or waived amount on an invoice',
        'invoiceLinePriceChange' => 'Price change on an invoice line',
        'invoiceLineTax' => 'Tax on an invoice line',
        'creditPayoutOrder' => 'Request to pay out credit',
        'creditPayout' => 'Payout of credit',
        'paymentMethod' => 'Saved payment method',
        'methodRemoval' => 'Removal of a saved payment method',
        'chargeLine' => 'Line of a charge',
        'discountRedemption' => 'Use of a discount code',
        'lineTypeTaxClass' => 'Tax class of a charge type',
        'tax' => 'Tax rate',
        'service' => 'Extra service',
        'serviceTerm' => 'Term of an extra service',
        'serviceUnit' => 'Unit of an extra service',
        'item' => 'Extra service',
        'itemPrice' => 'Term of an extra service',
        'itemUnit' => 'Unit of an extra service',
        'webhookSubscription' => 'Outgoing webhook',
        'pluginRecord' => 'Plugin',
        'pluginStoreEntry' => 'Data a plugin keeps',
        'importLink' => 'Link to an imported record',
        'importedPaymentDetail' => 'Details of an imported payment',
        'notificationWording' => 'Notification text',
        'notificationSharedPlace' => 'Chat channel of a notification',
        'untiedChatAccount' => 'Unlinked chat account',
        'doNotSendAddress' => 'Address we must not send to',
        'textConsent' => 'Consent to text messages',
        'queueRole' => 'Role that sees a needs-attention list',
        'queueSharedPlace' => 'Chat channel of a needs-attention list',
        'queueItemNote' => 'Note on a needs-attention item',
        'queueItemTake' => 'Needs-attention item taken by an admin',
        'scheduledJob' => 'Scheduled task',
        'blockedAddress' => 'Blocked IP address',
        'reportSchedule' => 'Scheduled report',
        'pageFile' => 'File on a page',
        'document' => 'Page',
        'documentVersion' => 'Page version',
        'documentFile' => 'File on a page',
        'documentVersionFile' => 'Page version file',
        'checkoutPause' => 'Pause of payments on the public pages',
        default => Words::of($type),
    };
    $typed = [
        'from' => ['From', 'datetime-local'],
        'to' => ['Until', 'datetime-local'],
        'actorPersonId' => ['Done by', 'text'],
        'integrationKeyId' => ['Done with the API key', 'text'],
        'aboutPersonId' => ['About', 'text'],
        'recordType' => ['Record type', 'text'],
        'recordId' => ['Record id', 'text'],
        'settingKey' => ['Setting', 'text'],
        'operationId' => ['Action', 'text'],
        'requestId' => ['Request id', 'text'],
    ];
    // Set by a link in an entry, and drawn only while set.
    $setByLinks = ['recordId', 'requestId'];
    $typeChoices = ['' => 'All'];
    foreach ($types as $type) {
        $typeChoices[$type->value] = $typeWords($type);
    }
    $active = count(array_filter($filters, static fn (?string $value): bool => $value !== null && $value !== ''));
@endphp
<x-layouts.admin title="Audit trail">
    <x-page-header title="Audit trail">
        Who changed what, and when. Also every sign-in, every security alert and every time someone viewed sensitive details. Entries cannot be changed or removed.
        <x-slot:actions>
            <x-admin.list-report :report="\App\Http\Controllers\Admin\Audit\ListAuditEntries::REPORT" :filters="$reportFilters" :list="route('admin.audit', [], false)" />
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Reports\ExportListReport::FORM])

    <x-filters :action="route('admin.audit')" id="auditFilters" :active="$active" label="Search the audit trail" data-testid="auditSearch">
        @foreach ($typed as $filterName => [$filterLabel, $filterType])
            @continue(in_array($filterName, $setByLinks, true) && ($filters[$filterName] ?? '') === '')
            <div>
                <label class="form-label" for="audit-{{ $filterName }}">{{ $filterLabel }}</label>
                <input type="{{ $filterType }}" @class(['form-control', 'is-invalid' => $listRefusal?->concerns($filterName)]) id="audit-{{ $filterName }}" name="{{ $filterName }}" value="{{ $filters[$filterName] ?? '' }}" spellcheck="false"
                       @if ($listRefusal?->concerns($filterName)) aria-describedby="audit-{{ $filterName }}-error" aria-invalid="true" @endif>
                @if ($listRefusal?->concerns($filterName))
                    <div class="invalid-feedback" id="audit-{{ $filterName }}-error">{{ $listRefusal->fields[$filterName] }}</div>
                @endif
            </div>
        @endforeach
        <x-choices name="type" id="audit-type" label="Entry type" :choices="$typeChoices" :value="$filters['type'] ?? ''" />
        <p class="form-hint mb-0" data-testid="auditTimes">Times are in the organization's own time zone.</p>
    </x-filters>

    <section class="card" aria-labelledby="entriesTitle" data-testid="auditEntries">
        <div class="card-header"><h2 class="card-title" id="entriesTitle">Entries</h2></div>
        @if ($listRefusal !== null)
            <div class="card-body"><x-refusal :refusal="$listRefusal" /></div>
        @elseif ($entries === [])
            <x-empty testid="noEntries">
                No entries found.
                @if ($active > 0)
                    <x-slot:action><a class="btn btn-outline-secondary" href="{{ route('admin.audit') }}">Show all entries</a></x-slot:action>
                @endif
            </x-empty>
        @else
            <x-table label="Audit entries" :headings="['When', 'Type', 'Who', 'What', 'Changes', 'IP address']">
                @foreach ($entries as $entry)
                    @php
                        $actor = $actorWords($entry->actor->type);
                        $credential = $credentialWords($entry->credential->type);
                        $scope = $scopeWords($entry->credential->scope);
                        $how = trim($credential.($scope === '' ? '' : ($credential === '' ? 'Limited to ' : ', limited to ').$scope));
                    @endphp
                    <tr data-testid="auditEntry" data-id="{{ $entry->id }}">
                        <td><x-moment :at="$entry->at" /></td>
                        <td><span class="badge {{ $typeBadge($named($entry->type)) }}">{{ $typeWords($entry->type) }}</span></td>
                        <td>
                            <div>{{ $actor }}
                                @if ($entry->actor->personId !== null)
                                    <a href="{{ route('admin.audit', ['actorPersonId' => $entry->actor->personId]) }}"><code>{{ $entry->actor->personId }}</code></a>
                                @endif
                                @if ($entry->actor->integrationKeyId !== null)
                                    <a href="{{ route('admin.audit', ['integrationKeyId' => $entry->actor->integrationKeyId]) }}"><code>{{ $entry->actor->integrationKeyId }}</code></a>
                                @endif
                            </div>
                            @if ($entry->actor->forPersonId !== null)
                                <div class="small">For <code>{{ $entry->actor->forPersonId }}</code></div>
                            @endif
                            @if ($entry->actor->cause !== null)
                                <div class="small" data-testid="auditCause">{{ $causeWords($entry->actor->cause) }}</div>
                            @endif
                            @if ($how !== '')
                                <div class="small text-secondary" data-testid="auditCredential">{{ $how }}</div>
                            @endif
                        </td>
                        <td>
                            @if ($entry->operationId !== null)
                                <div><a href="{{ route('admin.audit', ['operationId' => $entry->operationId]) }}">{{ Words::of($entry->operationId) }}</a></div>
                            @endif
                            <div @class(['small text-secondary' => $entry->operationId !== null])>
                                {{ $recordWords($entry->record->type) }}
                                <a href="{{ route('admin.audit', ['recordType' => $entry->record->type, 'recordId' => $entry->record->id]) }}"><code>{{ $entry->record->id }}</code></a>
                            </div>
                        </td>
                        <td>
                            @if ($entry->changes === [])
                                <span class="text-secondary">None</span>
                                @if ($entry->requestId !== null)
                                    <div class="small"><a href="{{ route('admin.audit', ['requestId' => $entry->requestId]) }}">Everything done in the same step</a></div>
                                @endif
                            @else
                                <details data-testid="auditChanges">
                                    <summary class="link-primary">{{ count($entry->changes) === 1 ? '1 change' : count($entry->changes).' changes' }}</summary>
                                    <ul class="list-unstyled mb-0 mt-1">
                                        @foreach ($entry->changes as $change)
                                            <li data-testid="auditChange">
                                                <strong>{{ $words($change->field) }}</strong>
                                                @if ($named($change->auditClass) === 'secret')
                                                    changed (a secret, never recorded)
                                                @elseif ($named($change->auditClass) === 'sensitive' && $change->before === null && $change->after === null)
                                                    changed (the values were removed, or you do not have permission to see them)
                                                @else
                                                    {{ $value($change->before) }} → {{ $value($change->after) }}
                                                    @if ($named($change->auditClass) === 'sensitive')
                                                        <span class="text-secondary small">(sensitive)</span>
                                                    @endif
                                                @endif
                                            </li>
                                        @endforeach
                                    </ul>
                                    @if ($entry->requestId !== null)
                                        <div class="small mt-1"><a href="{{ route('admin.audit', ['requestId' => $entry->requestId]) }}">Everything done in the same step</a></div>
                                    @endif
                                </details>
                            @endif
                        </td>
                        <td>{{ $entry->from->statedAddress ?? '—' }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <div class="card-footer">
            <x-admin.pager :next="$next" :first="$first" />
        </div>
    </section>
</x-layouts.admin>
