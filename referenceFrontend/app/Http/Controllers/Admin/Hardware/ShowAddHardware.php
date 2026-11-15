<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\HardwareKind;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/hardware/new`: the form that adds a piece of hardware (docs/design.md D38, R586): its name
 * and its kind, a form's own page that the Hardware page opens in a modal. Adding asks the person to
 * confirm it is them each time, and the set-up code is shown on the whole page that answers. The form
 * carries an idempotency key ({@see IdempotencyKeys}), so a second press adds nothing more.
 */
final readonly class ShowAddHardware
{
    /**
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     */
    public function __construct(private Factory $views, private IdempotencyKeys $keys) {}

    /**
     * The form.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     */
    public function __invoke(Request $request): Response
    {
        return new Response($this->views->make('admin.hardware.new', ['kinds' => HardwareKind::cases(), 'idempotencyKey' => $this->keys->forForm($request, AddHardware::FORM)])->render());
    }
}
