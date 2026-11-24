<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ProfileFields;

use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * `GET /admin/profileFields/new`: the form for a new profile field (docs/design.md MEM-13): its name, its
 * key, who sees a person's value and whether a member may show it in the website directory. The list
 * opens it in a modal, and it is a page of its own with script off. Whether the person may make one is
 * the API's answer when the form is sent. The form carries an idempotency key ({@see IdempotencyKeys}),
 * the one it last sent where that sending's outcome is not known, so a second press makes no second
 * field (API-4).
 */
final readonly class ShowCreateProfileField
{
    /**
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     */
    public function __construct(private Factory $views, private IdempotencyKeys $keys) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     */
    public function __invoke(Request $request): View
    {
        return $this->views->make('admin.profileFields.create', ['idempotencyKey' => $this->keys->forForm($request, CreateProfileField::FORM)]);
    }
}
