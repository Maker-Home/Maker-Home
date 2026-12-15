<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\SettingsReader;
use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Services\Notifications\Receivers\PersonOfHook;
use App\Services\SignInPages\FrontendHome;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Recovery\RecoveryCaseView;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Psr\Log\LoggerInterface;

/**
 * Who a message about a case goes to, and with what values (docs/design.md PAY-23, PAY-24, PAY-28,
 * PAY-29, SEC-32, R42): the payer, with what is owed, for what, what to do, and the case's own link,
 * which is made here, as the message is sent, by the worker that sends it. The link's secret goes into
 * the message's secret parameter and nowhere else: never a job's payload, a hook, the log or the
 * message's record. A case whose link cannot be made is told nothing. A notice to the payer of a payment
 * being recovered goes, by email, to the address they sign in with as well, where their messages go to
 * another, as {@see PersonOfHook} tells a person, with the same link (NTF-9).
 */
final readonly class RecoveryTargets
{
    /**
     * @param  RecoveryReader  $reader  The case as it stands.
     * @param  SinglePurposeLinkRepository  $links  Makes the case's link.
     * @param  SettingsReader  $settings  The organization's name.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     * @param  LoggerInterface  $log  The log.
     * @param  PersonOfHook  $person  Tells the payer at each of their addresses.
     */
    public function __construct(
        private RecoveryReader $reader,
        private SinglePurposeLinkRepository $links,
        private SettingsReader $settings,
        private FrontendHome $frontendHome,
        private LoggerInterface $log,
        private PersonOfHook $person,
    ) {}

    /**
     * The payer of a case, with the case's link made now; null where the link is refused, as it is for a
     * case that no longer stands.
     *
     * @param  RecoveryCase  $case  The case.
     * @param  array<string, string>  $more  More plain values.
     */
    public function payerWithLink(RecoveryCase $case, array $more = []): ?NotificationTarget
    {
        $secret = $this->links->issue(SinglePurposeLinkType::PayOverdue, $case->public_id);
        if ($secret instanceof Refusal) {
            $this->log->warning('A case\'s link could not be made, so its message is not sent', ['recoveryCaseId' => $case->public_id, 'code' => $secret->code->value]);

            return null;
        }
        $view = $this->reader->view($case);
        $url = $this->frontend().RecoveryNotices::LINK_PATH.'?'.http_build_query([RecoveryNotices::LINK_QUERY => $secret]);

        return new NotificationTarget(Recipient::person($view->payer), [...$this->values($view, $view->payer), ...$more], ['payLink' => $url]);
    }

    /**
     * The payer of a case at each of their addresses, each with the case's link made now: where their
     * messages go, and by email the address they sign in with where that is another (NTF-9). None where the
     * link is refused.
     *
     * @param  RecoveryCase  $case  The case.
     * @param  array<string, string>  $more  More plain values.
     * @return list<NotificationTarget>
     */
    public function payerEverywhereWithLink(RecoveryCase $case, array $more = []): array
    {
        $payer = $this->payerWithLink($case, $more);
        $person = $payer?->recipient->person;
        if ($payer === null || $person === null) {
            return [];
        }

        return array_map(static fn (NotificationTarget $target): NotificationTarget => new NotificationTarget($target->recipient, $target->parameters, $payer->secrets), $this->person->of($person, $payer->parameters));
    }

    /**
     * One person told of a case with no link: a person on the plan who is not its payer, or the payer
     * asked to come back.
     *
     * @param  RecoveryCase  $case  The case.
     * @param  Person  $person  The person.
     * @param  array<string, string>  $more  More plain values.
     */
    public function withoutLink(RecoveryCase $case, Person $person, array $more = []): NotificationTarget
    {
        return new NotificationTarget(Recipient::person($person), [...$this->values($this->reader->view($case), $person), ...$more]);
    }

    /**
     * The first-party frontend's origin, with no slash at its end; empty while none is registered (SLK-8).
     */
    public function frontend(): string
    {
        return $this->frontendHome->origin() ?? '';
    }

    /**
     * The plain values every message about a case is filled with.
     *
     * @param  RecoveryCaseView  $view  The case.
     * @param  Person  $person  Who it goes to.
     * @return array<string, string>
     */
    private function values(RecoveryCaseView $view, Person $person): array
    {
        $what = $view->lines === [] ? 'your payment' : $view->lines[0]->line->words;

        return [
            'name' => $person->display_name,
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'amount' => LedgerAmounts::words(new Money($view->owed(), $view->currency)),
            'what' => $what,
            'whatToDo' => RecoveryNotices::whatToDo($view->case->cause, $this->reader->latestFailure($view->charges)),
            'caseId' => $view->case->public_id,
        ];
    }
}
