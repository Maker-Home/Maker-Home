<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\NoShows;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\PersonSections;
use App\Support\Admin\RefererPage;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;

/**
 * What the forms of the no-shows share (docs/design.md EVT-21): the names each form is refused by, the
 * refusal of a reason left empty, and where a form goes back to. A form sent from a block's page carries
 * the block's id ({@see FROM_BLOCK}) and goes back there; one sent from a person's page carries the
 * person's id ({@see FROM_PERSON}) and goes back to the Registrations section of the person's page, where their no-shows are; one sent from an appeal's page carries the
 * appeal's id ({@see FROM_APPEAL}) and goes back there (EVT-22).
 */
final readonly class NoShowForms
{
    /** The form's field of the block whose page sent it. */
    public const string FROM_BLOCK = 'registrationBlockId';

    /** The form's field of the appeal whose page sent it. */
    public const string FROM_APPEAL = 'noShowAppealId';

    /** The field of an appeal's own Excuse and End block, which say once done that the appeal is granted. */
    public const string GRANTS_APPEAL = 'grantsAppeal';

    /** The form's field of the person whose page sent it. */
    public const string FROM_PERSON = 'personId';

    /** The form of Approve. */
    public const string APPROVE = 'approveBlock';

    /** The form of Decline. */
    public const string DECLINE = 'declineBlock';

    /** The form of an appeal's Decline. */
    public const string DECLINE_APPEAL = 'declineNoShowAppeal';

    /** What an id in a form looks like, as the routes take one. */
    private const string ID = '/^[A-Za-z0-9]{22,64}$/';

    /**
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private UrlGenerator $urls,
    ) {}

    /**
     * The name of End block's form for one block, as its refusal names it.
     *
     * @param  string  $registrationBlockId  The block.
     */
    public static function end(string $registrationBlockId): string
    {
        return 'endBlock-'.$registrationBlockId;
    }

    /**
     * The name of Excuse's form for one no-show, as its refusal names it.
     *
     * @param  string  $eventRegistrationId  The no-show's registration.
     */
    public static function excuse(string $eventRegistrationId): string
    {
        return 'excuseNoShow-'.$eventRegistrationId;
    }

    /**
     * The name of Clear excuse's form for one no-show, as its refusal names it.
     *
     * @param  string  $eventRegistrationId  The no-show's registration.
     */
    public static function clearExcuse(string $eventRegistrationId): string
    {
        return 'clearNoShowExcuse-'.$eventRegistrationId;
    }

    /**
     * Whether a form is an appeal's own Excuse or End block ({@see GRANTS_APPEAL}), whose page then says
     * that the appeal is granted by it; a row's Excuse on the same page acts on another no-show.
     *
     * @param  Request  $request  The form's request.
     */
    public static function grantsAppeal(Request $request): bool
    {
        return FormInput::text($request, self::GRANTS_APPEAL) === '1';
    }

    /**
     * The refusal of a form sent with its reason empty, which is never sent to the API.
     */
    public static function noReason(): Refusal
    {
        return new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, 'Give the reason.', 'The frontend did not send the form: the reason is empty.', ['reason' => 'Give the reason.'], null, null, null, null, null, null, null, null, null, null, null, null));
    }

    /**
     * Where a form goes back to: the appeal's page it names, else the block's page it names, else the
     * Registrations section of the page of the person it names, else the block's page given. An appeal's or a
     * block's page is the page as it was opened, as the press's Referer gives it, its way back and its
     * stepping kept ({@see self::asOpened()}).
     *
     * @param  Request  $request  The form's request.
     * @param  ?string  $registrationBlockId  The block the form acts on, where it does; null for a no-show's form.
     */
    public function backTo(Request $request, ?string $registrationBlockId): string
    {
        $appeal = FormInput::text($request, self::FROM_APPEAL);
        $block = FormInput::text($request, self::FROM_BLOCK);
        $person = FormInput::text($request, self::FROM_PERSON);

        return match (true) {
            preg_match(self::ID, $appeal) === 1 => self::asOpened($request, $this->urls->route('admin.noShows.appeal', ['noShowAppealId' => $appeal])),
            preg_match(self::ID, $block) === 1 => self::asOpened($request, $this->urls->route('admin.noShows.show', ['registrationBlockId' => $block])),
            preg_match(self::ID, $person) === 1 => $this->urls->route('admin.people.show', ['personId' => $person, ...OpenedFrom::keptOrSent($request)]).'#'.PersonSections::REGISTRATIONS,
            $registrationBlockId !== null => self::asOpened($request, $this->urls->route('admin.noShows.show', ['registrationBlockId' => $registrationBlockId])),
            default => $this->urls->route(BlockList::ROUTE),
        };
    }

    /**
     * A record's page a press made on it comes back to: as the press's Referer gives it, with its query, so the
     * page it was opened from and the list it steps through are kept, where the press was made on that page;
     * the page's own address otherwise.
     *
     * @param  Request  $request  The press.
     * @param  string  $page  The record's page, whole, as its route draws it.
     */
    public static function asOpened(Request $request, string $page): string
    {
        return RefererPage::at($request, $page) ?? $page;
    }
}
