<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\DirectorySyncs;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Http\Controllers\Admin\MailingLists\MailingListChoices;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/directory-syncs/new`: add a directory sync (docs/design.md SLK-4, createDirectorySync), from its
 * page ({@see DirectorySyncInput}), with the idempotency key the page drew, so a second press makes it once.
 * The API asks for a recent reauthentication: the form is sent to the page's own address, which GET opens as
 * the page, so the one dialog that confirms it is you is drawn over the page, and its one answer sends this
 * form again as it was typed, key and all ({@see FormOutcome::refused()}). Done, the browser goes to the
 * Directory sync page, or to the program's page its part of the directory was fixed to
 * ({@see DirectorySyncInput::addedTo()}), saying "{chat service} channel {channel} is now synced." Refused,
 * the page is drawn again with the refusal in the API's words, what was typed put back, its part of the
 * directory fixed where it was opened so, and where it was opened from kept
 * ({@see DirectorySyncInput::formAgain()}).
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class AddDirectorySync
{
    /** The form's name on its page. */
    public const string FORM = 'directorySync';

    /**
     * @param  ApiClient  $api  The API.
     * @param  MailingListChoices  $choices  The sets of people, which say the type of record each is chosen with.
     * @param  UrlGenerator  $urls  The Directory sync page and the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private MailingListChoices $choices,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $sets = $this->choices->sets();
        $backTo = DirectorySyncInput::formAgain($request, $this->urls, $sets instanceof ShownRefusal ? [] : $sets);
        $create = DirectorySyncInput::toCreate($request, $sets instanceof ShownRefusal ? [] : $sets);
        if ($create instanceof ShownRefusal) {
            return $this->outcome->refusedShown($request, $sets instanceof ShownRefusal ? $sets : $create, self::FORM, $backTo);
        }
        $made = $this->api->createDirectorySync($create, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createDirectorySync', self::FORM, $backTo, []);
        }

        return $this->outcome->to(DirectorySyncInput::addedTo($request, $this->urls));
    }
}
