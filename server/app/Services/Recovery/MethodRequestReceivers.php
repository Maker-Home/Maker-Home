<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\Notifications\SequenceReceivers;
use App\Contracts\SettingsReader;
use App\Support\Notifications\NotificationSequence;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\PublicId;
use App\Support\System\SystemSettings;

/**
 * Who a step of a request to save a method tells (docs/design.md PAY-49, R178, NTF-4): the person asked,
 * while the request waits, with the address of the portal's payment page, where they sign in. No link
 * that saves a method is made: a link that saved one by itself would let whoever holds the message put
 * their own card on the person's account.
 */
final readonly class MethodRequestReceivers implements SequenceReceivers
{
    /**
     * @param  MethodRequests  $requests  The request, and whether it waits.
     * @param  SettingsReader  $settings  The organization's name and the frontend's address.
     */
    public function __construct(
        private MethodRequests $requests,
        private SettingsReader $settings,
    ) {}

    /**
     * The person asked, while the request waits.
     *
     * @param  NotificationSequence  $sequence  The sequence.
     * @param  PublicId  $subjectId  The request.
     * @return list<NotificationTarget>
     */
    #[\Override]
    public function targets(NotificationSequence $sequence, PublicId $subjectId): array
    {
        $request = $this->requests->find($subjectId->value);
        if ($request === null || $this->requests->savedAt($request) !== null) {
            return [];
        }
        $person = $this->requests->personOf($request);

        return [new NotificationTarget(Recipient::person($person), [
            'name' => $person->name,
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'why' => RecoveryNotices::why($request->reason),
            'address' => rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/').RecoveryNotices::SAVE_METHOD_PATH,
            'requestId' => $request->public_id,
        ])];
    }
}
