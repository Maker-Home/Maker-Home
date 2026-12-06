<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Kit\FileUploads;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/store/{itemId}/pictures`: add a picture to an item, after the ones it has (docs/design.md
 * SVC-1, `addItemPicture`), from the file chooser Add picture on the item's card Pictures opens, which sends
 * the picture as soon as it is chosen, or, with script off, from its form ({@see ShowAddItemPicture}). Its bytes go to the API as they
 * came, as a person's photo does, and the API reads their type from them and refuses a file that is no
 * picture it takes, one too large, or a seventh, in its own words; the frontend keeps nothing of it. The
 * press carries the idempotency key its page drew, so a second press adds it once. Back to the item's page,
 * where the card drawn again shows the new picture and nothing more is said, or with the refusal to the
 * card where the press came from it ({@see FROM_CARD}), else to the form, drawn again; of what was sent only the key is put back,
 * since a file cannot be, so a press after an unsure answer sends the same key.
 */
final readonly class AddItemPicture
{
    /** The query's field of a press sent from the card's file chooser, whose refusal is drawn in the card. */
    public const string FROM_CARD = 'fromCard';

    /** The form's name on the item's page. */
    public const string FORM = 'itemPicture';

    /** The field of the picture. */
    public const string FILE_FIELD = 'picture';

    /**
     * @param  ApiClient  $api  The API.
     * @param  IdempotencyKeys  $keys  A fresh key, where the form sent none.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  FormOutcome  $outcome  How the write is answered: the one path.
     * @param  UrlGenerator  $urls  The item's page and the form's.
     * @param  FileUploads  $uploads  The picture, as it arrived.
     */
    public function __construct(
        private ApiClient $api,
        private IdempotencyKeys $keys,
        private RefusalsForPeople $refusals,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private FileUploads $uploads,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with the picture and its idempotency key.
     * @param  string  $itemId  The item.
     */
    public function __invoke(Request $request, string $itemId): RedirectResponse
    {
        $back = $this->urls->route('admin.store.show', ['itemId' => $itemId]);
        $form = $request->query(self::FROM_CARD) === '1' ? $back : $this->urls->route('admin.store.pictures.new', ['itemId' => $itemId]);
        $key = FormInput::filled($request, IdempotencyKeys::FIELD) ?? $this->keys->forForm($request, self::FORM);
        $file = $request->files->get(self::FILE_FIELD);
        $upload = $this->uploads->read($file, 'Choose a picture to add.');
        if ($upload->fault !== null) {
            return $this->refused($request, new Refusal(new RefusalError(RefusalCode::Malformed->value, $upload->fault,
                'The picture form carried no file that was uploaded whole.', [], null, null, null, null, null, null, null, null, null, null, null, null)), $key, $form);
        }
        $added = $this->api->addItemPicture($itemId, $upload->bytes, $key);
        if ($added instanceof Refusal) {
            return $this->refused($request, $added, $key, $form);
        }

        return $this->outcome->shown($request, $back, ShowItem::PICTURES);
    }

    /**
     * Back to the form, with the refusal and the key put back.
     *
     * @param  Request  $request  The form.
     * @param  Refusal  $refusal  The refusal.
     * @param  string  $key  The idempotency key the press sent.
     * @param  string  $back  The form's page.
     */
    private function refused(Request $request, Refusal $refusal, string $key, string $back): RedirectResponse
    {
        return $this->outcome->refusedShown($request, $this->refusals->forPerson($refusal, 'addItemPicture'), self::FORM, $back, [IdempotencyKeys::FIELD => $key]);
    }
}
