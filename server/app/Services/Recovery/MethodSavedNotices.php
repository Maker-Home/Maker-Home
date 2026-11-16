<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Integrations\PaymentMethodType;
use App\Jobs\Recovery\SendMethodRequestReminder;
use App\Jobs\Recovery\SendMethodSavedNotice;
use App\Models\Payments\PaymentMethod;
use App\Models\Recovery\MethodRequest;
use App\Services\Payments\PaymentMethods;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Bus\Dispatcher;
use Psr\Log\LoggerInterface;

/**
 * What a request to save a method sends beside its sequence (docs/design.md PAY-49, R568): the message
 * that a method was saved, to a person who was asked, once for each method that answered their request;
 * and the request's message again, with a new link, when an admin sends it again. Both are pushed as jobs
 * in the transaction that causes them, and sent outside it, each under an origin of its own, so a job run
 * twice sends once.
 */
final readonly class MethodSavedNotices
{
    /** Where a message that a method was saved comes from, before the method's id. */
    public const string SAVED_ORIGIN = RecoveryNotices::METHOD_SAVED.'.';

    /** Where a reminder comes from, before its own id. */
    public const string REMINDER_ORIGIN = RecoveryNotices::METHOD_REQUESTED.'.reminder.';

    /**
     * @param  MethodRequests  $requests  The requests of the method's person.
     * @param  MethodRequestReceivers  $receivers  The person a request asks, with a new link.
     * @param  PaymentMethods  $methods  The method saved.
     * @param  Notifier  $notifier  Sends each.
     * @param  SettingsReader  $settings  The organization's name and the frontend's address.
     * @param  Dispatcher  $jobs  Pushes the jobs.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private MethodRequests $requests,
        private MethodRequestReceivers $receivers,
        private PaymentMethods $methods,
        private Notifier $notifier,
        private SettingsReader $settings,
        private Dispatcher $jobs,
        private LoggerInterface $log,
    ) {}

    /**
     * What follows a method saved, in the transaction that saves it: where it answers a request of its
     * person, the message that it was saved is pushed.
     *
     * @param  PaymentMethod  $method  The method, just saved.
     */
    public function onSavedMethod(PaymentMethod $method): void
    {
        if ($method->saved_at === null) {
            return;
        }
        foreach (MethodRequest::query()->where('person_id', $method->person_id)->orderBy('id')->get() as $request) {
            $savedAt = $this->requests->savedAt($request);
            if ($savedAt !== null && $savedAt->equalTo($method->saved_at)) {
                $this->jobs->dispatch(new SendMethodSavedNotice($method->public_id));
                $this->log->info('A person who was asked saved a payment method, and is to be told', ['methodRequestId' => $request->public_id, 'paymentMethodId' => $method->public_id]);

                return;
            }
        }
    }

    /**
     * Push the request's message again, with a new link, inside the caller's transaction.
     *
     * @param  MethodRequest  $request  The request, still pending.
     * @param  string  $reminderId  The reminder's own id, which its origin carries.
     */
    public function remind(MethodRequest $request, string $reminderId): void
    {
        $this->jobs->dispatch(new SendMethodRequestReminder($request->public_id, $reminderId));
        $this->log->info('A request to save a payment method is to be sent again', ['methodRequestId' => $request->public_id, 'reminderId' => $reminderId]);
    }

    /**
     * Tell the person a method was saved. Outside any transaction.
     *
     * @param  string  $methodId  The method's public id.
     * @return bool Whether it was handed to the notifier: false for a method gone or no longer saved.
     */
    public function sendSaved(string $methodId): bool
    {
        $method = $this->methods->find($methodId);
        if ($method === null || $method->saved_at === null || $method->ended_at !== null) {
            return false;
        }
        $person = $this->requests->personOfMethod($method);
        $this->notifier->send(RecoveryNotices::METHOD_SAVED, new NotificationTarget(Recipient::person($person), [
            'name' => $person->name,
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'method' => self::methodWords($method),
            'address' => rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/').RecoveryNotices::SAVE_METHOD_PATH,
            'methodId' => $method->public_id,
        ]), self::SAVED_ORIGIN.$method->public_id);

        return true;
    }

    /**
     * Send a request's message again, once, with a new link. Outside any transaction.
     *
     * @param  string  $requestId  The request's public id.
     * @param  string  $reminderId  The reminder's own id.
     * @return bool Whether it was handed to the notifier: false for a request gone or that no longer asks, or whose link is refused.
     */
    public function sendReminder(string $requestId, string $reminderId): bool
    {
        $request = $this->requests->find($requestId);
        $target = $request === null ? null : $this->receivers->targetOf($request);
        if ($target === null) {
            return false;
        }
        $this->notifier->send(RecoveryNotices::METHOD_REQUESTED, $target, self::REMINDER_ORIGIN.$reminderId);

        return true;
    }

    /**
     * What a message calls a saved method: a card by its last digits, where the company gave them.
     *
     * @param  PaymentMethod  $method  The method.
     */
    public static function methodWords(PaymentMethod $method): string
    {
        if ($method->last_four === null || $method->last_four === '') {
            return 'payment method';
        }

        return ($method->type === PaymentMethodType::Card ? 'card' : 'payment method').' ending '.$method->last_four;
    }
}
