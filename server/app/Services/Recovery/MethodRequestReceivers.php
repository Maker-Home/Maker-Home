<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\Notifications\SequenceReceivers;
use App\Contracts\SettingsReader;
use App\Contracts\SignIn\SinglePurposeLinks;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\Recovery\MethodRequest;
use App\Services\Payments\PaymentMethods;
use App\Support\Notifications\NotificationSequence;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\SignIn\SinglePurposeLinkSettings;
use App\Support\System\SystemSettings;
use Psr\Log\LoggerInterface;

/**
 * Who a step of a request to save a method tells (docs/design.md PAY-49, D130, D227, NTF-4): the person
 * asked, while the request still asks. A person who holds no saved method is sent a link of the request's
 * own, made as the step is sent, that saves one and never replaces one, and they need not sign in; a
 * person who holds one is sent the portal's payment page, where they sign in, and no link is made. The
 * address is a secret parameter, so it is kept in no message record. A link that is refused sends nothing.
 */
final readonly class MethodRequestReceivers implements SequenceReceivers
{
    /** The seconds in a day, for how long a link works in whole days. */
    private const int DAY_SECONDS = 86_400;

    /**
     * @param  MethodRequests  $requests  The request, and whether it still asks.
     * @param  PaymentMethods  $methods  Whether the person holds a saved method.
     * @param  SinglePurposeLinks  $links  Makes the request's link.
     * @param  SettingsReader  $settings  The organization's name, the frontend's address and how long a link works.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private MethodRequests $requests,
        private PaymentMethods $methods,
        private SinglePurposeLinks $links,
        private SettingsReader $settings,
        private LoggerInterface $log,
    ) {}

    /**
     * The person asked, while the request still asks.
     *
     * @param  NotificationSequence  $sequence  The sequence.
     * @param  PublicId  $subjectId  The request.
     * @return list<NotificationTarget>
     */
    #[\Override]
    public function targets(NotificationSequence $sequence, PublicId $subjectId): array
    {
        $request = $this->requests->find($subjectId->value);
        $target = $request === null ? null : $this->targetOf($request);

        return $target === null ? [] : [$target];
    }

    /**
     * The person a request asks, with the address the message leads to, made now; null where the request
     * no longer asks, or its link is refused.
     *
     * @param  MethodRequest  $request  The request.
     */
    public function targetOf(MethodRequest $request): ?NotificationTarget
    {
        if (! $this->requests->stillAsks($request)) {
            return null;
        }
        $person = $this->requests->personOf($request);
        $frontend = rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/');
        if ($this->methods->savedFor($person) !== null) {
            $address = $frontend.RecoveryNotices::SAVE_METHOD_PATH;
            $how = 'You will be asked to sign in.';
        } else {
            $secret = $this->links->issue(SinglePurposeLinkType::SaveMethod, $request->public_id);
            if ($secret instanceof Refusal) {
                $this->log->warning('A request\'s link could not be made, so its message is not sent', ['methodRequestId' => $request->public_id, 'code' => $secret->code->value]);

                return null;
            }
            $address = $frontend.RecoveryNotices::SAVE_LINK_PATH.'?'.http_build_query([RecoveryNotices::LINK_QUERY => $secret]);
            $days = max(1, intdiv($this->settings->integer(SinglePurposeLinkSettings::lifetime(SinglePurposeLinkType::SaveMethod)), self::DAY_SECONDS));
            $how = 'You do not need to sign in. The link works for '.$days.' '.($days === 1 ? 'day' : 'days').'.';
        }

        return new NotificationTarget(Recipient::person($person), [
            'name' => $person->name,
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'why' => RecoveryNotices::why($request->reason),
            'how' => $how,
            'requestId' => $request->public_id,
        ], ['address' => $address]);
    }
}
