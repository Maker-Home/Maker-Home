<?php

declare(strict_types=1);

namespace App\Jobs\MailingLists;

use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Jobs\JobQueue\QueuedJob;
use App\Services\MailingLists\ListSubscriptions;
use App\Services\MailingLists\MailingListRepository;
use App\Services\MailingLists\SubscriptionLinks;
use App\Support\MailingLists\MailingListNotices;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\SignIn\SinglePurposeLinkSettings;
use App\Support\System\SystemSettings;
use Psr\Log\LoggerInterface;

/**
 * Sends the email that asks the owner of an address to confirm a sign-up to a mailing list (docs/design.md
 * MSG-3, SEC-14): pushed in the transaction of the public request, so the request answers the same way and
 * in the same time whatever is on file, and everything that reads the address is done here, in the worker.
 *
 * The list is read again, and an address that is on it already is sent nothing. Otherwise the request is
 * the one waiting for that list and address, or a new one, its link is made here, so its secret is never
 * in the queue, and the email goes to the address alone, as the notifier holds such an email: by email
 * only, within the day's cap of an address nobody confirmed and never to an address on the do-not-send
 * list. The job's own id names the ask, so a try of it again sends no second email.
 */
final class SendSubscriptionConfirmation extends QueuedJob
{
    /**
     * @param  string  $mailingListId  The public id of the list.
     * @param  string  $address  The address, as it was typed.
     */
    public function __construct(
        public readonly string $mailingListId,
        public readonly string $address,
    ) {}

    /**
     * Send it, where the list still takes sign-ups and the address is not on it.
     *
     * @param  MailingListRepository  $lists  The list.
     * @param  ListSubscriptions  $subscriptions  The address and the request.
     * @param  SubscriptionLinks  $links  Makes the link.
     * @param  Notifier  $notifier  Sends the email.
     * @param  SettingsReader  $settings  The organization's name and the link's life.
     * @param  LoggerInterface  $log  Notes what was not sent, by the list's id alone.
     *
     * @throws \LogicException When it is handled outside the queue, where it has no id.
     * @throws MessageNotYetSent When no transport can take the email now: the job is tried again.
     */
    public function handle(MailingListRepository $lists, ListSubscriptions $subscriptions, SubscriptionLinks $links, Notifier $notifier, SettingsReader $settings, LoggerInterface $log): void
    {
        $ask = $this->job?->uuid() ?? throw new \LogicException('A sign-up is confirmed by an email sent from a queued job.');
        $list = $lists->find($this->mailingListId);
        if ($list === null || ! MailingListRepository::takesSignUps($list)) {
            $log->info('No sign-up email sent: the list no longer takes sign-ups', ['mailingListId' => $this->mailingListId]);

            return;
        }
        $address = $subscriptions->address($this->address);
        if ($subscriptions->isOn($list, $address)) {
            $log->info('No sign-up email sent: the address is on the list already', ['mailingListId' => $list->public_id, 'messageAddressId' => $address->public_id]);

            return;
        }
        $request = $subscriptions->request($list, $address);
        $link = $links->confirmLink($request);
        if ($link === null) {
            $log->warning('No sign-up email sent: no first-party frontend is registered for the link to open', ['mailingListId' => $list->public_id]);

            return;
        }
        $days = (string) max(1, intdiv($settings->integer(SinglePurposeLinkSettings::lifetime(SinglePurposeLinkType::ConfirmSubscription)), 86_400));
        $notifier->send(MailingListNotices::CONFIRM_SUBSCRIPTION, new NotificationTarget(
            Recipient::address($address->address),
            ['organization' => $settings->text(SystemSettings::ORGANIZATION_NAME), 'list' => $list->name, 'days' => $days],
            ['link' => $link],
        ), 'mailingLists.signUp.'.$ask);
        $log->info('Sign-up email passed on to be sent', ['mailingListId' => $list->public_id, 'listSubscriptionRequestId' => $request->public_id]);
    }
}
