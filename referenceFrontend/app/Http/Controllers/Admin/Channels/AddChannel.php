<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Channels;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\MailingLists\MailingListChoices;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\ChannelWords;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/channels`: make a channel automatic (docs/design.md SLK-4, createAutomaticChannel), from its
 * form ({@see ChannelInput}), with the idempotency key the form drew, so a second press makes it once.
 * The API asks for a recent reauthentication: the modal then closes and the one dialog that confirms it
 * is you is drawn over the Channels page, whose one answer sends this form again as it was typed, key and
 * all ({@see FormOutcome::refused()}). Done, the browser goes back to the Channels page, or to the course's
 * page the form was opened on ({@see ChannelInput::backTo()}), which the modal redraws in place. Refused,
 * the form is drawn again with the refusal in the API's words, what was typed put back, and its set fixed
 * where it was opened so ({@see ChannelInput::formAgain()}).
 */
final readonly class AddChannel
{
    /** The form's name on its page. */
    public const string FORM = 'automaticChannel';

    /**
     * @param  ApiClient  $api  The API.
     * @param  MailingListChoices  $choices  The sets of people, which say the type of record each is chosen with.
     * @param  UrlGenerator  $urls  The Channels page and the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  A fault of the form found here.
     */
    public function __construct(
        private ApiClient $api,
        private MailingListChoices $choices,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $sets = $this->choices->sets();
        $backTo = ChannelInput::formAgain($request, $this->urls, $sets instanceof ShownRefusal ? [] : $sets);
        $create = ChannelInput::toCreate($request, $sets instanceof ShownRefusal ? [] : $sets);
        if ($create instanceof ShownRefusal) {
            $this->feedback->refused($sets instanceof ShownRefusal ? $sets : $create, self::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        $made = $this->api->createAutomaticChannel($create, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createAutomaticChannel', self::FORM, $backTo, []);
        }

        return $this->outcome->done($request, ChannelInput::backTo($request, $this->urls, $this->urls->route('admin.channels.index')), ChannelWords::ADDED);
    }
}
