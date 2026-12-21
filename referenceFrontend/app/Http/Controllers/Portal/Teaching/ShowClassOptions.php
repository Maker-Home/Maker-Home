<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\Relationship;
use App\ApiClient\Session;
use App\ApiClient\SessionChangeRequest;
use App\ApiClient\SessionChangeRequestList;
use App\Http\Controllers\Portal\Reimbursements\ShowAskReimbursement;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalResponses;
use App\Services\Sessions\ChangeRequestReader;
use App\Services\Sessions\CheckInTabletsCard;
use App\Support\Admin\FormFaults;
use App\Support\Sessions\ChangeRequestWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Illuminate\Session\Store;

/**
 * `GET /portal/teaching/{sessionId}/options`: the class's options (docs/design.md POR-12, EVT-11, HW-11, PAY-74),
 * which Class options in the head of the teaching card ({@see ShowTeachingCard}) opens in the kit's modal, a page
 * of its own with script off: everything about the class that is not check-in, in sections. People: Message the
 * class ({@see ShowSessionMessage}), drawn disabled where the class's own answer says the person may not message
 * its people now (`yours.mayMessage`). This session: Note ({@see ShowSessionNote}) and Links
 * ({@see ShowSessionLinks}), drawn disabled where the person may not set them (`yours.maySetLinks`), then Ask to
 * move and Ask to cancel ({@see ShowAskToMove}, {@see ShowAskToCancel}, EVT-11), or Move and Cancel class where a
 * change by this person would be made at once (`yours.mayMoveOrCancel`); while a request of the class waits for
 * an admin, its notice stands at the top, with its reason and the day it was asked, read from the class's
 * requests ({@see ChangeRequestReader}), and Withdraw behind the kit's "are you sure" ({@see WithdrawChangeRequest}),
 * and the two buttons are then drawn only where they read Move and Cancel class. Neither asks first whether the
 * person may ask: the server refuses where they may not, in its own words. Check-in tablets: the card of the
 * tablets ({@see CheckInTabletsCard}), from which a tablet is pointed at the class and released, whose presses
 * come back to this page. The class: Edit the class ({@see ProgramTextEntry}), drawn disabled for a person not
 * on the program's list of instructors. Money: Ask for a reimbursement ({@see ShowAskReimbursement}), drawn
 * disabled with the kit's sentence for a person who may not ask, as their relationship to the class gives it.
 * Each act opens its form in the same dialog, and each press closes it and redraws the card
 * ({@see ShowTeachingCard::FOOT}).
 */
final readonly class ShowClassOptions
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalResponses  $responses  The page when the class cannot be read.
     * @param  OrganizationTime  $organization  The time zone every time is shown in.
     * @param  UrlGenerator  $urls  The page's routes.
     * @param  Store  $sessionStore  What the last form left.
     * @param  Factory  $views  Blade.
     * @param  ChangeRequestReader  $changeRequests  The request of the class that waits.
     * @param  CheckInTabletsCard  $tablets  The card of the check-in tablets.
     * @param  ProgramTextEntry  $programText  Edit the class.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private PortalResponses $responses,
        private OrganizationTime $organization,
        private UrlGenerator $urls,
        private Store $sessionStore,
        private Factory $views,
        private ChangeRequestReader $changeRequests,
        private CheckInTabletsCard $tablets,
        private ProgramTextEntry $programText,
    ) {}

    /**
     * The page.
     *
     * @param  string  $sessionId  The class.
     */
    public function __invoke(string $sessionId): Response
    {
        $this->access->token();
        $session = $this->pool->readSession($sessionId)->answer();
        if ($session instanceof Refusal) {
            return $this->responses->refusedPage($session, 'readSession', ShowTeachingCard::CLASS_OPTIONS);
        }
        $askedTablets = $this->tablets->ask($sessionId);
        $askedProgram = $this->programText->ask($session);
        $requestsAsked = $session->pendingChangeRequest !== null ? $this->changeRequests->ask($sessionId) : null;
        $faults = FormFaults::fromSession($this->sessionStore);

        return new Response($this->views->make('portal.teaching.options', [
            'session' => $session,
            'title' => ShowTeachingCard::CLASS_OPTIONS,
            'whenWhere' => ShowTeachingCard::whenWhere($session, $this->organization->zone()),
            'back' => $this->urls->route('portal.teaching.session', ['sessionId' => $sessionId]),
            'refused' => ShowTeachingCard::refusals($faults, false),
            'pending' => $this->pending($session, $requestsAsked),
            'ask' => $this->ask($session),
            'tablets' => $this->tablets->of($sessionId, 'portal.teaching', $askedTablets),
            'message' => $this->message($session),
            'linksAct' => $this->links($session),
            'noteAct' => $session->cancellation === null ? ['address' => $this->urls->route('portal.teaching.note', ['sessionId' => $session->id]), 'allowed' => ShowSessionNote::allowed($this->access, $session)] : null,
            'editProgram' => $this->programText->of($session, $askedProgram),
            'reimbursements' => $this->reimbursementAsk($session),
        ])->render());
    }

    /**
     * The two buttons under the roster, with their words: Move and Cancel class where a change by this
     * person would be made at once, and otherwise Ask to move and Ask to cancel, which are not drawn while
     * a request of the class waits.
     *
     * @param  Session  $session  The class.
     * @return ?array{move: string, cancel: string, moveWords: string, cancelWords: string, atOnce: bool} Null where neither is drawn; `atOnce` where the change is made at once, so its form, saved, leads to the page drawn whole.
     */
    private function ask(Session $session): ?array
    {
        $atOnce = $session->yours?->mayMoveOrCancel === true;
        if (! $atOnce && $session->pendingChangeRequest !== null) {
            return null;
        }

        return [
            'move' => $this->urls->route('portal.teaching.changeRequests.move', ['sessionId' => $session->id]),
            'cancel' => $this->urls->route('portal.teaching.changeRequests.cancel', ['sessionId' => $session->id]),
            'moveWords' => $atOnce ? 'Move' : ShowTeachingCard::ASK_TO_MOVE,
            'cancelWords' => $atOnce ? 'Cancel class' : ShowTeachingCard::ASK_TO_CANCEL,
            'atOnce' => $atOnce,
        ];
    }

    /**
     * Message the class: where its form is, and whether the person may send it now, as the class's own
     * answer says (`yours.mayMessage`).
     *
     * @param  Session  $session  The class.
     * @return ?array{address: string, allowed: bool} Null for a canceled class, which has no such act.
     */
    private function message(Session $session): ?array
    {
        if ($session->cancellation !== null) {
            return null;
        }

        return [
            'address' => $this->urls->route('portal.teaching.message', ['sessionId' => $session->id]),
            'allowed' => $session->yours?->mayMessage === true,
        ];
    }

    /**
     * Links: where the form of the class's own links is, and whether the person may set them now, as the
     * class's own answer says (`yours.maySetLinks`).
     *
     * @param  Session  $session  The class.
     * @return ?array{address: string, allowed: bool} Null for a canceled class, whose links are not set.
     */
    private function links(Session $session): ?array
    {
        if ($session->cancellation !== null) {
            return null;
        }

        return [
            'address' => $this->urls->route('portal.teaching.links', ['sessionId' => $session->id]),
            'allowed' => $session->yours?->maySetLinks === true,
        ];
    }

    /**
     * The request of the class that waits for an admin, as its notice draws it: what was asked, the reason
     * and the day, where the class's requests can be read, and Withdraw.
     *
     * @param  Session  $session  The class.
     * @param  ?PendingCall<SessionChangeRequestList>  $asked  The class's requests, asked with the card's reads; null where none waits.
     * @return ?array{words: string, reason: ?string, asked: ?string, withdraw: string, etag: ?string} Null where none waits; the reason, the day and the request's version tag are null where the requests cannot be read.
     */
    private function pending(Session $session, ?PendingCall $asked): ?array
    {
        $pending = $session->pendingChangeRequest;
        $words = $pending === null ? null : ChangeRequestWords::yours($pending->type);
        if ($pending === null || $words === null) {
            return null;
        }
        $request = $this->changeRequests->find($session->id, $pending->id, $asked);
        $read = $request instanceof SessionChangeRequest ? $request : null;

        return [
            'words' => $words,
            'reason' => $read?->reason,
            'asked' => $read?->createdAt->setTimezone($this->organization->zone())->format('l j F'),
            'withdraw' => $this->urls->route('portal.teaching.changeRequests.withdraw', ['sessionId' => $session->id, 'sessionChangeRequestId' => $pending->id]),
            'etag' => $read?->etag,
        ];
    }

    /**
     * Ask for a reimbursement, among the class's options: where its form is, and the person's relationship to the
     * class, by which it is drawn disabled with the kit's sentence for a person who may not ask. A class canceled
     * or submitted still offers it, since supplies bought are owed either way.
     *
     * @param  Session  $session  The class.
     * @return ?array{ask: string, relationships: list<Relationship>} Null on the practice class's card where who is calling is not known.
     */
    private function reimbursementAsk(Session $session): ?array
    {
        // The person asks for their own; a class is named on an ask only by a person the class names (PAY-74).
        $personId = $this->access->id();
        if ($personId === null) {
            return null;
        }
        $named = array_filter($session->instructors ?? [], static fn (object $instructor): bool => $instructor->id === $personId) !== [];

        return [
            'ask' => $this->urls->route('portal.teaching.reimbursements.new', ['sessionId' => $session->id]),
            'relationships' => $named ? [Relationship::Own] : [],
        ];
    }
}
