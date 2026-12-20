{{--
    The audit trail (App\Http\Controllers\Admin\Audit\ListAuditEntries, AUD-1, AUD-7, ADM-1): $entries is a
    page of the API's list of transactions, the newest first, each whole with its entries, and $cursor the
    page's cursor. Over it stands the list's bar (<x-list-bar>, $bar), drawn from what the list declares
    (App\Http\Controllers\Admin\Audit\AuditList): Views, with its built-in views and the saved views of the
    list's report; then one form with Entry type, When and Done by, which opens on everything, and under Add
    filter the person who did it, the API key, the personal access token, the person it is about, the record's
    type and id, the setting, the action, the request and the transaction, sent by its one Apply; then Clear
    all. A refusal of a saved view's Save view, Share, Unshare or Delete is shown above the bar. $entries is
    null where the API refused, with $refusal then, shown above the entries.

    Each transaction is one row of a table that stacks on a phone: when, which links to the list of that one
    transaction; the type of its first entry; who did it, through what and from where; what was done, the
    action's words or, where there is none, the cause's, then the first record changed and "and N more
    records" where there are more; and its changes. What made a row tall is folded under it, in a <details>
    element, so it opens on a press with script off: for a row of one entry, each field's change as its
    audit class allows; for a row of several, each entry in order, its record as the first record is drawn
    and its field changes, leaving out a field set from empty to a record of the same row, which is drawn
    above it (a reference cleared or moved stays), and where the API gave only the first page of its entries, how many of how many, with a link to
    the transaction; then the link to everything done in the same request. A person, a key, a record, an action, a
    request and a transaction in a row each link to the list with that filter set, which the bar draws as a
    pill, redrawn in place with the bar (App\Support\Admin\Lists\ListBar::TARGET); the links to an action, a
    key and a personal token keep the list's Done by, and the others send none, so a history read from a row
    is whole. The column From shows the address stated for the caller, else the address of the connection,
    and nothing where there is neither, as for the system's own work (SEC-54). A row made with a personal
    access token says so beside who acted, "with the token" and the token's name, which links to the list
    of that token's entries, and under it what the token could do, in the words of $choices
    (App\Support\SignIn\TokenChoiceWords): everything they can do, or the areas and the admin work chosen.

    Filtered to one transaction ($transactionId), the page draws that transaction's entries one per row,
    read by listAuditEntries under every filter of the bar and paged by the pager, under one header of when,
    who and the action or the cause, read once from the transaction ($header), so it is the same on every
    page; the bar is drawn as on every view, and its Clear all leaves the transaction.

    Every value of the contract's lists is put in words here, the type of entry by
    App\Support\Admin\AuditWords as the bar's choices are, and with App\Support\Admin\Words for a value
    this page does not know. The API gives who acted, the person it was for and the key as a reference, its
    id and its name, and the record by id with its name where it has one: the name is then the link's text and
    the id follows it, small, so it can still be read and copied (admin.audit.record). Where the API gives no
    name, or a person or key not on file named by its id, the id is the link's text.
--}}
@inject('organizationTime', 'App\Services\Admin\OrganizationTime')
@php
    use App\Support\Admin\AuditWords;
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
    $typeBadge = static fn (string $type): string => match ($type) {
        'security' => 'bg-warning-lt',
        'signIn' => 'bg-azure-lt',
        default => 'bg-secondary-lt',
    };
    // Who did it, where a word says it: a person needs none, since the link to their entries names them.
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
            $head === 'scheduledJob' => 'By a scheduled job',
            $head === 'queuedJob' => 'By a background job',
            $head === 'importRun' => 'By an import run',
            $head === 'deferredSteps' => 'By a database update',
            $head === 'install' => 'Set up when the system was installed',
            $cause === 'signInPage' => 'On the sign-in page',
            $cause === 'tokenAddress' => 'While signing in',
            $cause === 'publicCall' => 'From a public page, by someone not signed in',
            $cause === 'frontendSignIn' => 'While signing in on this site',
            $cause === 'checkoutDeclines' => 'Too many declined payments on the public pages',
            $cause === 'sampleData' => 'Sample data',
            str_contains($cause, '.') => 'Scheduled job: '.mb_strtolower(implode(' ', array_map(Words::of(...), explode('.', $cause)))),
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
        default => mb_strtolower($words($scope)),
    };
    // The type of record, in words where its split name does not read well.
    $recordWords = static fn (string $type): string => match ($type) {
        'roleGrant' => 'Role granted to a person',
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
        'databaseMigration' => 'Database migration',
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
        'notificationDestination' => 'Chat channel of a notification',
        'unlinkedChatAccount' => 'Unlinked chat account',
        'suppressedAddress' => 'Address on the suppression list',
        'textConsent' => 'Consent to text messages',
        'taskList' => 'Task list',
        'taskListRole' => 'Role that sees a task list',
        'taskListDestination' => 'Chat channel of a task list',
        'taskNote' => 'Note on a task',
        'taskAssignment' => 'Assignee of a task',
        'taskResolution' => 'Resolution of a task',
        'importedDocument' => 'Imported invoice or payment',
        'importedMembershipRecord' => 'Imported membership record',
        'payment' => 'Payment',
        'invoice' => 'Invoice',
        'invoiceLine' => 'Invoice line',
        'registration' => 'Registration',
        'membership' => 'Membership',
        'certificationHolding' => 'Certification held',
        'certificationGrant' => 'Grant of a certification',
        'personGravatar' => 'Gravatar picture',
        'householdMember' => 'Household member',
        'chatAccount' => 'Chat account',
        'message' => 'Message',
        'storedFile' => 'Stored file',
        'sessionInstructor' => 'Instructor',
        'sessionArea' => 'Area',
        'sessionAccessArea' => 'Area it gives access to',
        'sessionAccessTool' => 'Tool it gives access to',
        'programAccessArea' => 'Area it gives access to',
        'programAccessTool' => 'Tool it gives access to',
        'programActiveInstructor' => 'Instructor',
        'programAgeLine' => 'Age rule',
        'programCategory' => 'Category',
        'programDocument' => 'Page',
        'programEditableField' => 'Profile field asked',
        'programPicture' => 'Picture',
        'programRequiredCertification' => 'Required certification',
        'rolePermission' => 'Permission',
        'accessRecord' => 'Access check',
        'toolSession' => 'Tool session',
        'agreementSignatureVoid' => 'Void of a signature',
        'announcementPin' => 'Pinned announcement',
        'pinnedDestination' => 'Chat channel for pinned announcements',
        'appData' => 'App data',
        'areaAgeLine' => 'Age rule',
        'areaCertification' => 'Certification needed',
        'areaHoursPeriod' => 'Open hours',
        'badgeEnrollment' => 'Badge',
        'invoiceRenewal' => 'Invoice renewal',
        'renewalResumption' => 'Renewals resumed',
        'broadcastDestination' => 'Chat channel of a broadcast',
        'broadcastList' => 'Mailing list of a broadcast',
        'calendarFeed' => 'Calendar feed',
        'certificationDocument' => 'Page of a certification',
        'certificationPermission' => 'Permission a certification gives',
        'checkout' => 'Checkout',
        'checkoutLine' => 'Line of a checkout',
        'closure' => 'Closure',
        'directorySync' => 'Directory sync',
        'feedbackReport' => 'Feedback report',
        'hardwareRelease' => 'Hardware release',
        'identityCheck' => 'ID check',
        'instructorApplication' => 'Instructor application',
        'personEarning' => 'Instructor earning',
        'personEarningApproval' => 'Approval of an earning',
        'personPayment' => 'Payment to an instructor',
        'personPaymentLine' => 'Line of a payment to an instructor',
        'personPaymentVoid' => 'Void of a payment to an instructor',
        'programPayArrangement' => 'Pay arrangement',
        'sessionPayArrangement' => 'Pay arrangement',
        'sessionPayShare' => 'Share of pay',
        'submittedPayArrangement' => 'Submitted pay arrangement',
        'submittedPayShare' => 'Submitted share of pay',
        'itemIncludedUnit' => 'Units included',
        'itemPicture' => 'Picture',
        'itemPurchase' => 'Extra service bought',
        'itemWaitlistEntry' => 'Place on a waiting list',
        'listedItem' => 'Extra service listed',
        'recurringItem' => 'Extra service held',
        'recurringItemPeriod' => 'Period of an extra service held',
        'unitRelease' => 'Release of a unit',
        'membershipPurchase' => 'Membership bought',
        'credit' => 'Credit',
        'creditRelease' => 'Release of credit',
        'creditVoid' => 'Void of credit',
        'refund' => 'Refund',
        'refundCredit' => 'Credit from a refund',
        'refundLine' => 'Line of a refund',
        'heldPayment' => 'Held payment',
        'legacySubscription' => 'Old subscription',
        'legacySubscriptionReport' => 'Report on an old subscription',
        'listSubscription' => 'Subscription',
        'listSubscriptionRequest' => 'Request to subscribe',
        'listUnsubscribe' => 'Unsubscribe',
        'messageAddress' => 'Email address',
        'freeMonthGrant' => 'Free months',
        'graceExtension' => 'Grace extension',
        'membershipInvitation' => 'Invitation to a membership',
        'membershipPlanChange' => 'Change of plan',
        'planArea' => 'Area of a plan',
        'planHoursPeriod' => 'Hours of a plan',
        'noShowAppeal' => 'Appeal of a no-show',
        'registrationBlock' => 'Block on registering',
        'adminMessage' => 'Message from an admin',
        'notificationPreference' => 'Notification preference',
        'dispute' => 'Dispute',
        'disputeEvent' => 'Dispute event',
        'disputeNote' => 'Note on a dispute',
        'refundOrder' => 'Refund request',
        'refundOrderLine' => 'Line of a refund request',
        'charge' => 'Charge',
        'affiliation' => 'Affiliation',
        'household' => 'Household',
        'personNote' => 'Note',
        'personPrivatePhoto' => 'Private photo',
        'suspension' => 'Suspension',
        'roleNeededCertification' => 'Certification a role needs',
        'purchase' => 'Purchase',
        'purchaseLine' => 'Line of a purchase',
        'purchaseMade' => 'Record a purchase made',
        'externalSale' => 'Outside sale',
        'externalSaleRefund' => 'Refund of an outside sale',
        'payout' => 'Payout',
        'payoutItem' => 'Item of a payout',
        'providerTransaction' => 'Payment company transaction',
        'recoveryCase' => 'Recovery case',
        'recoveryCaseLine' => 'Line of a recovery case',
        'recoveryCaseNote' => 'Note on a recovery case',
        'recoveryClosure' => 'Closing of a recovery case',
        'recoveryHold' => 'Hold on a recovery case',
        'referral' => 'Referral',
        'referralCode' => 'Referral code',
        'checkIn' => 'Check-in',
        'earnedCertification' => 'Certification earned',
        'noShow' => 'No-show',
        'pricingLevelChangeCharge' => 'Charge for a change of pricing level',
        'pricingLevelChangePurchase' => 'Purchase of a change of pricing level',
        'registrationMessage' => 'Message about a registration',
        'sessionPass' => 'Session pass',
        'sessionPurchase' => 'Seats bought',
        'sessionPurchaseSeat' => 'Seats at a pricing level',
        'sessionWaitlistEntry' => 'Place on a waiting list',
        'signatureRequest' => 'Request to sign',
        'walkInCode' => 'Walk-in code',
        'reimbursementReceipt' => 'Receipt',
        'reimbursementRequest' => 'Reimbursement request',
        'export' => 'Report export',
        'requirement' => 'Requirement',
        'passkey' => 'Passkey',
        'recoveryCode' => 'Recovery code',
        'sessionChangeRequest' => 'Request to change a session',
        'sessionListing' => 'Listing of a session',
        'sessionPublisherDefault' => 'Listing default',
        'sessionRequest' => 'Session request',
        'sessionRequestMessage' => 'Message on a session request',
        'sessionReview' => 'Review',
        'sessionReviewPicture' => 'Picture of a review',
        'sessionReviewQuestion' => 'Answer of a review',
        'password' => 'Password',
        'organizationLogo' => 'Logo',
        'teachingOffer' => 'Offer to teach',
        'timeEntry' => 'Time entry',
        'toolAgeLine' => 'Age rule',
        'toolCertification' => 'Certification needed',
        'violation' => 'Violation',
        'websiteDirectoryListing' => 'Website directory listing',
        // Entries written under an earlier name keep the names they were written with.
        'queue' => 'Task list',
        'queueRole' => 'Role that sees a task list',
        'queueSharedPlace' => 'Chat channel of a task list',
        'notificationSharedPlace' => 'Chat channel of a notification',
        'taskListSharedPlace' => 'Chat channel of a task list',
        'untiedChatAccount' => 'Unlinked chat account',
        'doNotSendAddress' => 'Address on the suppression list',
        'queueItemNote' => 'Note on a task',
        'queueItemTake' => 'Task taken by an admin',
        'queueItemAssignment' => 'Assignee of a task',
        'queueItemResolution' => 'Resolution of a task',
        'scheduledJob' => 'Scheduled job',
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
    $items = $entries !== null ? $entries->items : [];
    // The links to an action and to a personal token keep the list's Done by, which the address holds where it
    // is not the default; a record's, a person's, a request's and a transaction's history sends none, so it is whole.
    $doneBy = array_intersect_key($kept, [\App\Http\Controllers\Admin\Audit\AuditList::DONE_BY => true]);
@endphp
<x-layouts.admin title="Audit trail">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Audit trail">
        Who changed what, and when. Also every sign-in and every security alert. Entries cannot be changed or removed.
    </x-page-header>
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Lists\ListViewForms::FORM, 'asNotice' => true])

    <x-list-bar :bar="$bar" label="Audit trail" class="mb-3" />

    <x-list-bar.results>
        <section class="card" aria-labelledby="entriesTitle" data-testid="auditEntries">
            <div class="card-header"><h2 class="card-title" id="entriesTitle">Entries</h2></div>
            @if ($refusal !== null)
                <div class="card-body"><x-refusal :refusal="$refusal" /></div>
            @elseif ($items === [])
                <x-empty testid="noEntries">
                    No entries found.
                    @if ($filtered)
                        <x-slot:action><x-button :href="route('admin.audit')" :target="\App\Support\Admin\Lists\ListBar::TARGET">Show all entries</x-button></x-slot:action>
                    @endif
                </x-empty>
            @elseif ($transactionId !== null)
                @php
                    $head = $header ?? $items[0];
                    $token = $head->credential->personalToken;
                    $credential = $token === null ? $credentialWords($head->credential->type) : '';
                    $inPage = array_values(array_filter(array_map(static fn (\App\ApiClient\AuditEntry $entry): ?string => $entry->record->id, $items)));
                @endphp
                <div class="card-body border-bottom" data-testid="auditTransactionHeader">
                    <div><x-moment :at="$head->at" /></div>
                    <div>{{ $actorWords($head->actor->type) }}
                        @if ($head->actor->person !== null)
                            <a href="{{ route('admin.audit', ['actorPersonId' => $head->actor->person->id]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">@if ($head->actor->person->name !== $head->actor->person->id){{ $head->actor->person->name }}@else<code>{{ $head->actor->person->id }}</code>@endif</a>
                        @endif
                        @if ($head->actor->integrationKey !== null)
                            <a href="{{ route('admin.audit', ['integrationKeyId' => $head->actor->integrationKey->id]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">{{ $head->actor->integrationKey->name }}</a>
                        @endif
                        @if ($token !== null)
                            <span data-testid="auditPersonalToken">with the token {{ $token->name }}</span>
                        @elseif ($credential !== '')
                            <span class="small text-secondary">{{ $credential }}</span>
                        @endif
                    </div>
                    @if ($head->operationId !== null)
                        <div><a href="{{ route('admin.audit', ['operationId' => $head->operationId]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">{{ Words::of($head->operationId) }}</a></div>
                    @elseif ($head->actor->cause !== null)
                        <div data-testid="auditWhatCause">{{ $causeWords($head->actor->cause) }}</div>
                    @endif
                </div>
                <x-table label="Entries of the transaction" :headings="['Record', 'Changes']">
                    @foreach ($items as $entry)
                        @php
                            $shownChanges = array_values(array_filter($entry->changes, static fn (\App\ApiClient\AuditChange $change): bool => ! ($change->before === null && in_array($change->after, $inPage, true))));
                        @endphp
                        <tr data-testid="auditTransactionEntry" data-id="{{ $entry->id }}">
                            <td>@include('admin.audit.record', ['record' => $entry->record])</td>
                            <td>
                                @if ($shownChanges === [])
                                    <span class="text-secondary">None</span>
                                @else
                                    <ul class="list-unstyled mb-0">@include('admin.audit.changes', ['changes' => $shownChanges])</ul>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-table>
            @else
                <x-table label="Audit trail" :headings="['When', 'Type', 'Who', 'What', 'Changes', 'From']">
                    @foreach ($items as $transaction)
                        @php
                            $first = $transaction->entries[0] ?? null;
                            $actor = $actorWords($transaction->actor->type);
                            $token = $transaction->credential->personalToken;
                            $credential = $token === null ? $credentialWords($transaction->credential->type) : '';
                            $scope = $token === null ? $scopeWords($transaction->credential->scopes[0] ?? '') : '';
                            $how = $token === null
                                ? trim($credential.($scope === '' ? '' : ($credential === '' ? 'Limited to ' : ', limited to ').$scope))
                                : $choices->say($transaction->credential->scopes, false);
                            $several = count($transaction->entries) > 1;
                            // Inside a row of several entries, a field set where it was empty to a record of the same row is left out: that record is drawn above it. A reference cleared or moved stays.
                            $inRow = $several ? array_values(array_filter(array_map(static fn (\App\ApiClient\AuditEntry $entry): ?string => $entry->record->id, $transaction->entries))) : [];
                            $shown = static fn (\App\ApiClient\AuditEntry $entry): array => array_values(array_filter(
                                $entry->changes,
                                static fn (\App\ApiClient\AuditChange $change): bool => ! ($change->before === null && in_array($change->after, $inRow, true)),
                            ));
                            $changeCount = array_sum(array_map(static fn (\App\ApiClient\AuditEntry $entry): int => count($shown($entry)), $transaction->entries));
                            $more = $transaction->entryCount - 1;
                        @endphp
                        <tr data-testid="auditTransaction" data-id="{{ $transaction->id }}">
                            <td><a href="{{ route('admin.audit', ['transactionId' => $transaction->id]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}" data-testid="auditTransactionLink"><x-moment :at="$transaction->at" /></a></td>
                            <td>@if ($first !== null)<span class="badge {{ $typeBadge($named($first->type)) }}">{{ AuditWords::entryType($first->type) }}</span>@endif</td>
                            <td>
                                <div>{{ $actor }}
                                    @foreach ([['actorPersonId', $transaction->actor->person], ['integrationKeyId', $transaction->actor->integrationKey]] as [$filter, $mention])
                                        @if ($mention !== null)
                                            <a href="{{ route('admin.audit', [$filter => $mention->id, ...($filter === 'actorPersonId' ? [] : $doneBy)]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">@if ($mention->name !== $mention->id){{ $mention->name }}@else<code>{{ $mention->id }}</code>@endif</a>
                                            @if ($mention->name !== $mention->id)
                                                <code class="small">{{ $mention->id }}</code>
                                            @endif
                                        @endif
                                    @endforeach
                                    @if ($token !== null)
                                        <span data-testid="auditPersonalToken">with the token <a href="{{ route('admin.audit', ['personalTokenId' => $token->id, ...$doneBy]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">{{ $token->name }}</a></span>
                                    @endif
                                </div>
                                @if ($transaction->actor->forPerson !== null)
                                    <div class="small">For @if ($transaction->actor->forPerson->name !== $transaction->actor->forPerson->id){{ $transaction->actor->forPerson->name }} <code>{{ $transaction->actor->forPerson->id }}</code>@else<code>{{ $transaction->actor->forPerson->id }}</code>@endif</div>
                                @endif
                                @if ($transaction->actor->cause !== null)
                                    <div class="small" data-testid="auditCause">{{ $causeWords($transaction->actor->cause) }}</div>
                                @endif
                                @if ($how !== '')
                                    <div class="small text-secondary" data-testid="auditCredential">{{ $how }}</div>
                                @endif
                            </td>
                            <td>
                                @if ($transaction->operationId !== null)
                                    <div><a href="{{ route('admin.audit', ['operationId' => $transaction->operationId, ...$doneBy]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">{{ Words::of($transaction->operationId) }}</a></div>
                                @elseif ($transaction->actor->cause !== null)
                                    <div data-testid="auditWhatCause">{{ $causeWords($transaction->actor->cause) }}</div>
                                @endif
                                <div @class(['small text-secondary' => $transaction->operationId !== null || $transaction->actor->cause !== null])>
                                    @include('admin.audit.record', ['record' => $transaction->record])
                                    @if ($more > 0)
                                        <span data-testid="auditMoreRecords">and {{ $more === 1 ? '1 more record' : $more.' more records' }}</span>
                                    @endif
                                </div>
                            </td>
                            <td>
                                @if (! $several && ($first === null || $first->changes === []))
                                    <span class="text-secondary">None</span>
                                    @if ($transaction->requestId !== null)
                                        <div class="small"><a href="{{ route('admin.audit', ['requestId' => $transaction->requestId]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">Everything done in the same step</a></div>
                                    @endif
                                @elseif (! $several)
                                    <details data-testid="auditChanges">
                                        <summary class="link-primary">{{ count($first->changes) === 1 ? '1 change' : count($first->changes).' changes' }}</summary>
                                        <ul class="list-unstyled mb-0 mt-1">
                                            @include('admin.audit.changes', ['changes' => $first->changes])
                                        </ul>
                                        @if ($transaction->requestId !== null)
                                            <div class="small mt-1"><a href="{{ route('admin.audit', ['requestId' => $transaction->requestId]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">Everything done in the same step</a></div>
                                        @endif
                                    </details>
                                @else
                                    <details data-testid="auditChanges">
                                        <summary class="link-primary">{{ $transaction->entryCount }} records, {{ $changeCount === 1 ? '1 change' : $changeCount.' changes' }}</summary>
                                        <ol class="list-unstyled mb-0 mt-1">
                                            @foreach ($transaction->entries as $entry)
                                                <li data-testid="auditTransactionEntry" @class(['mt-2' => ! $loop->first])>
                                                    <div>@include('admin.audit.record', ['record' => $entry->record])</div>
                                                    @if ($shown($entry) !== [])
                                                        <ul class="list-unstyled ms-3 mb-0">
                                                            @include('admin.audit.changes', ['changes' => $shown($entry)])
                                                        </ul>
                                                    @endif
                                                </li>
                                            @endforeach
                                        </ol>
                                        @if ($transaction->entriesTruncated)
                                            <div class="small mt-1" data-testid="auditTruncated">Showing the first {{ count($transaction->entries) }} of {{ $transaction->entryCount }} records. <a href="{{ route('admin.audit', ['transactionId' => $transaction->id]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">See this transaction</a></div>
                                        @endif
                                        @if ($transaction->requestId !== null)
                                            <div class="small mt-1"><a href="{{ route('admin.audit', ['requestId' => $transaction->requestId]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">Everything done in the same step</a></div>
                                        @endif
                                    </details>
                                @endif
                            </td>
                            <td data-testid="auditFrom">{{ $transaction->from->statedAddress ?? $transaction->from->connectionAddress ?? '' }}</td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-pager :list="$entries" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.audit', $kept) : null"
                           :previous="$entries !== null && $entries->previousCursor !== null ? route('admin.audit', [...$kept, 'cursor' => $entries->previousCursor]) : null"
                           :next="$entries !== null && $entries->nextCursor !== null ? route('admin.audit', [...$kept, 'cursor' => $entries->nextCursor]) : null" label="Pages of the audit trail" />
        </section>
    </x-list-bar.results>
</x-layouts.admin>
