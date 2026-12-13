<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Picks;

use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Kit\Pills;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `GET /admin/picks/add`: a result of a search page opened with script off ({@see PickSearch}), which
 * leads back to the form it was opened from with the thing picked added to its line, among what was typed
 * there (App\Support\Kit\Pills::added()). The form, its line and its page are those the session kept when
 * the line's add control was pressed, so nothing in the address leads anywhere else; with none kept it
 * leads to the admin's home. Nothing is sent to the server: the thing is saved with the form's Save.
 */
final readonly class AddPick
{
    /** The field of the thing's id. */
    public const string ID = 'id';

    /** The field of the thing's name. */
    public const string NAME = 'name';

    /** The field of the thing's type, where its set has several. */
    public const string TYPE = 'type';

    /**
     * @param  FormOutcome  $outcome  Back to the form, with what was typed and the thing added.
     */
    public function __construct(private FormOutcome $outcome) {}

    /**
     * Back to the form.
     *
     * @param  Request  $request  The request, with the thing in its query.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $id = FormInput::query($request, self::ID);
        $name = FormInput::query($request, self::NAME);
        if ($id === null || preg_match('/^'.Pills::THING.'$/', $id) !== 1 || $name === null) {
            return $this->outcome->to('/admin');
        }

        return $this->outcome->pillPicked($request, $id, $name, FormInput::query($request, self::TYPE) ?? '');
    }
}
