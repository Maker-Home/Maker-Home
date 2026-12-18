{{--
    The audit trail (App\Http\Controllers\Admin\Audit\ListAuditEntries, AUD-7, ADM-1): $entries is a page
    of the API's list, the newest first, and $cursor the page's cursor. Over it stands the list's bar
    (<x-list-bar>, $bar), drawn from what the list declares (App\Http\Controllers\Admin\Audit\AuditList):
    Views, with its built-in views and the saved views of the list's report; then one form with Entry type,
    When and Done by, which opens on people and keys, and under Add filter the person who did it, the API key, the personal access token, the person it is about, the record's type and
    id, the setting, the action and the request, sent by its one Apply; then Clear all. A refusal of a
    saved view's Save view, Share, Unshare or Delete is shown above the bar. $entries is null where the API refused, with $refusal then, shown above the entries.

    Each entry is one row of a table that stacks on a phone, with who did it, through what, from where,
    and each field's change as its audit class allows. What made a row tall is folded under it: its
    changes, with the link to everything done in the same request. A fold is a <details> element, so it
    opens on a press with script off. A person, a key, a record, an action and a request in an entry each
    link to the list with that filter set, which the bar draws as a pill, redrawn in place with the bar
    (App\Support\Admin\Lists\ListBar::TARGET); each keeps the list's Done by, so a record's history from the
    system's work is the system's too, but for Everything done in the same step, which lists everything. The column From shows the address stated for the caller, else the
    address of the connection, and nothing where there is neither, as for the system's own work (SEC-54).
    An entry made with a personal
    access token says so beside who acted, "with the token" and the token's name, which links to the list
    of that token's entries, and under it what the token could do, in the words of $choices
    (App\Support\SignIn\TokenChoiceWords): everything they can do, or the areas and the admin work chosen.

    Every value of the contract's lists is put in words here, the type of entry by
    App\Support\Admin\AuditWords as the bar's choices are, and with App\Support\Admin\Words for a value
    this page does not know. The API gives who acted, the person it was for and the key as a reference, its
    id and its name, and the record by id with its name where it has one: the name is then the link's text and
    the id follows it, small, so it can still be read and copied. Where the API gives no name, or a person or
    key not on file named by its id, the id is the link's text. A row the API names through the record it
    belongs to has that record drawn first, "{parent words} {parent name} › {record words}", its name linked
    to its own entries as the record's is (AUD-7). A database
    migration has no id and no page: it is named by the name the trail keeps, as plain text with no link.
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
    // A link to a record's or a person's history opens on everything, as the link to the same step does, so
    // a history read from an entry is whole; the other links from an entry keep the list's Done by, which the
    // address holds where it is not the default.
    $doneBy = array_intersect_key($kept, [\App\Http\Controllers\Admin\Audit\AuditList::DONE_BY => true]);
    $everything = [\App\Http\Controllers\Admin\Audit\AuditList::DONE_BY => 'everything'];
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
            @else
                <x-table label="Audit entries" :headings="['When', 'Type', 'Who', 'What', 'Changes', 'From']">
                    @foreach ($items as $entry)
                        @php
                            $actor = $actorWords($entry->actor->type);
                            $token = $entry->credential->personalToken;
                            $credential = $token === null ? $credentialWords($entry->credential->type) : '';
                            $scope = $token === null ? $scopeWords($entry->credential->scopes[0] ?? '') : '';
                            $how = $token === null
                                ? trim($credential.($scope === '' ? '' : ($credential === '' ? 'Limited to ' : ', limited to ').$scope))
                                : $choices->say($entry->credential->scopes, false);
                        @endphp
                        <tr data-testid="auditEntry" data-id="{{ $entry->id }}">
                            <td><x-moment :at="$entry->at" /></td>
                            <td><span class="badge {{ $typeBadge($named($entry->type)) }}">{{ AuditWords::entryType($entry->type) }}</span></td>
                            <td>
                                <div>{{ $actor }}
                                    @foreach ([['actorPersonId', $entry->actor->person], ['integrationKeyId', $entry->actor->integrationKey]] as [$filter, $mention])
                                        @if ($mention !== null)
                                            <a href="{{ route('admin.audit', [$filter => $mention->id, ...($filter === 'actorPersonId' ? $everything : $doneBy)]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">@if ($mention->name !== $mention->id){{ $mention->name }}@else<code>{{ $mention->id }}</code>@endif</a>
                                            @if ($mention->name !== $mention->id)
                                                <code class="small">{{ $mention->id }}</code>
                                            @endif
                                        @endif
                                    @endforeach
                                    @if ($token !== null)
                                        <span data-testid="auditPersonalToken">with the token <a href="{{ route('admin.audit', ['personalTokenId' => $token->id, ...$doneBy]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">{{ $token->name }}</a></span>
                                    @endif
                                </div>
                                @if ($entry->actor->forPerson !== null)
                                    <div class="small">For @if ($entry->actor->forPerson->name !== $entry->actor->forPerson->id){{ $entry->actor->forPerson->name }} <code>{{ $entry->actor->forPerson->id }}</code>@else<code>{{ $entry->actor->forPerson->id }}</code>@endif</div>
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
                                    <div><a href="{{ route('admin.audit', ['operationId' => $entry->operationId, ...$doneBy]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">{{ Words::of($entry->operationId) }}</a></div>
                                @endif
                                <div @class(['small text-secondary' => $entry->operationId !== null])>
                                    @if ($entry->record->parent !== null)
                                        {{ $recordWords($entry->record->parent->type) }}
                                        <a href="{{ route('admin.audit', ['recordType' => $entry->record->parent->type, 'recordId' => $entry->record->parent->id, ...$everything]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}" data-testid="auditRecordParent">@if ($entry->record->parent->name !== null){{ $entry->record->parent->name }}@else<code>{{ $entry->record->parent->id }}</code>@endif</a>
                                        ›
                                    @endif
                                    {{ $recordWords($entry->record->type) }}
                                    @if ($entry->record->id !== null)
                                        <a href="{{ route('admin.audit', ['recordType' => $entry->record->type, 'recordId' => $entry->record->id, ...$everything]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">@if ($entry->record->name !== null)<span data-testid="auditRecordName">{{ $entry->record->name }}</span>@else<code>{{ $entry->record->id }}</code>@endif</a>
                                        @if ($entry->record->name !== null)
                                            <code class="small">{{ $entry->record->id }}</code>
                                        @endif
                                    @elseif ($entry->record->name !== null)
                                        <code data-testid="auditRecordName">{{ $entry->record->name }}</code>
                                    @endif
                                </div>
                            </td>
                            <td>
                                @if ($entry->changes === [])
                                    <span class="text-secondary">None</span>
                                    @if ($entry->requestId !== null)
                                        <div class="small"><a href="{{ route('admin.audit', ['requestId' => $entry->requestId, ...$everything]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">Everything done in the same step</a></div>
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
                                            <div class="small mt-1"><a href="{{ route('admin.audit', ['requestId' => $entry->requestId, ...$everything]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">Everything done in the same step</a></div>
                                        @endif
                                    </details>
                                @endif
                            </td>
                            <td data-testid="auditFrom">{{ $entry->from->statedAddress ?? $entry->from->connectionAddress ?? '' }}</td>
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
