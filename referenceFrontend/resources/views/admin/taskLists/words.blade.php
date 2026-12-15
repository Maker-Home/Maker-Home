{{--
    A task list's words for a value the API sends as a key, until the API gives each a name of its own:
    $of says which list ('event', a type of security alert; 'record', a type of record a task is about, which
    heads a task with no title of its own and, for a fault, says in its details what type of record it is;
    'per', what a limit counts by) and $value is the value, a case of the client's enum or the text a
    newer server sent, which reads as its key in words.
--}}
@php
    $wordValue = $value instanceof \BackedEnum ? (string) $value->value : (string) $value;
    $wordLists = [
        'event' => [
            'overLimit' => 'Too many attempts',
            'badCredential' => 'A sign-in or key that was not accepted',
            'addressBlocked' => 'Tried from a blocked IP address',
            'wrongPassword' => 'Wrong passwords from one IP address',
            'wrongPasswordForAddress' => 'Wrong passwords for one sign-in email',
            'keyNewAddress' => 'A key used from a new IP address',
            'keyOutsideBuilding' => 'Hardware that does not work: it called from outside the building\'s network',
            'permissionRefused' => 'Tried something without permission',
            'keyUnusualVolume' => 'A key far busier than usual',
            'keyPasswordChecksOverLimit' => 'A site checked too many passwords',
            'keyLinkRequestsOverLimit' => 'A site asked for too many sign-in links',
            'keyBrowsersOverLimit' => 'A site opened too many sign-ins',
            'markedKeyOutlivesMaker' => 'A sign-in site\'s key whose maker can no longer back it',
            'failureLimitReached' => 'Too many failed attempts',
            'challengeNotChecked' => 'Payments refused: the check that a payer is a person could not be checked',
        ],
        'record' => [
            'jobQueueItem' => 'Background job',
            'scheduledJobRun' => 'Scheduled job',
            'webhookDelivery' => 'Webhook delivery',
            'logEntry' => 'System log',
            'pluginFault' => 'Plugin',
            'securityEvent' => 'Security event',
            'integrationKey' => 'Key',
            'recoveryCase' => 'A failed payment',
            'recurringItem' => 'An extra service',
            'dispute' => 'A payment dispute',
            'accountingPosting' => 'A posting to the books',
            'heldPayment' => 'Unmatched payment',
            'payment' => 'A payment waiting for a decision',
            'registration' => 'A registration for a class',
            'sessionChangeRequest' => 'A request to move or cancel a class',
            'event' => 'A class whose attendance is due',
            'program' => 'A program',
            'teachingOffer' => 'An offer to teach',
            'registrationBlock' => 'A block to approve',
            'noShowAppeal' => 'Appeal',
            'instructorApplication' => 'An instructor application',
            'sessionListing' => 'A listing to post',
            'feedbackReport' => 'A feedback report',
            'violation' => 'A violation to review',
        ],
        'per' => [
            'address' => 'IP address',
            'target' => 'Recipient or account',
            'person' => 'Person',
            'token' => 'Personal access token',
            'key' => 'Key',
        ],
    ];
@endphp
{{ $wordLists[$of][$wordValue] ?? \App\Support\Admin\Words::of($wordValue) }}
