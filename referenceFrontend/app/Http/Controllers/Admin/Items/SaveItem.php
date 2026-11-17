<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Items;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/services` and `PATCH /admin/services/{itemId}`: add an item or change one
 * (docs/design.md SVC-1, SVC-3, createItem, changeItem), from its form ({@see ItemInput}), and go
 * back to the list. A refusal goes back to the form in the API's words, with what was typed put back.
 */
final readonly class SaveItem
{
    /** The form's name on its page. */
    public const string FORM = 'item';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The list and the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form ({@see ItemInput}).
     * @param  ?string  $itemId  The item changed, from the path; null for a new one.
     */
    public function __invoke(Request $request, ?string $itemId = null): RedirectResponse
    {
        $backTo = $itemId === null ? $this->urls->route('admin.items.new') : $this->urls->route('admin.items.edit', ['itemId' => $itemId]);
        $operation = $itemId === null ? 'createItem' : 'changeItem';
        $input = new ItemInput($request);
        if ($itemId === null) {
            $body = $input->toCreate();
            $saved = $body instanceof Refusal ? $body : $this->api->createItem($body);
        } else {
            $body = $input->toChange();
            $saved = $body instanceof Refusal ? $body : $this->api->changeItem($itemId, $body);
        }
        if ($saved instanceof Refusal) {
            return $this->outcome->refused($request, $saved, $operation, self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.items.index'), $itemId === null
            ? $saved->name.' was added.'.($saved->numbered ? ' Add its units next.' : '')
            : $saved->name.' was changed.');
    }
}
