<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Services;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/services/units/{serviceUnitId}`: one unit and who holds it (docs/design.md SVC-12, W-24,
 * readServiceUnit), what answers "whose tote is this?": its number and where it is, whether it is free,
 * held or retired, and for a held one its holder, whether it is paid through today and the holding. One
 * call. Where the person may manage units it offers Change, Retire for a unit nobody holds, and "It is
 * empty" for a unit whose holding has ended or expired, which carries an idempotency key
 * ({@see IdempotencyKeys}) so a second press frees it once.
 */
final readonly class ShowUnit
{
    /** The page's title, before the unit's number. */
    public const string TITLE = 'Unit';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  IdempotencyKeys  $keys  The key the form that frees the unit sends.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of a form left.
     * @param  string  $serviceUnitId  The unit's id, from the path.
     */
    public function __invoke(Request $request, string $serviceUnitId): Response
    {
        $read = $this->api->readServiceUnit($serviceUnitId);
        if ($read instanceof Refusal) {
            return $this->pages->refusedPage($read, 'readServiceUnit', self::TITLE);
        }

        return new Response($this->views->make('admin.services.unit', [
            'read' => $read,
            'mayManage' => $this->access->holds(PermissionKey::MembersServiceUnitManage),
            'emptyKey' => $this->keys->forForm($request, ConfirmUnitEmpty::FORM),
        ])->render());
    }
}
