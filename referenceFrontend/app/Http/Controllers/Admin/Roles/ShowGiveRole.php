<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Places;
use App\Support\Admin\AreaTree;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/roles/people/{personId}/give`: the form that gives a person a role, until a time or until
 * it is ended (docs/design.md PRM-4, PRM-6, PRM-7). It is a form's own page: the person's roles open it
 * in a modal over themselves, and it is a page of its own with script off. The roles offered are the
 * API's (`listRoles`); the person's name is read where the caller may read it, and otherwise the form
 * names nobody. A person the API does not find is not found here either, so the form is never drawn
 * for an id nobody has. Limited to offers Everything, or one of the areas the caller may see, drawn as
 * their tree (D126, D285); where the caller may see no area, it offers Everything alone.
 */
final readonly class ShowGiveRole
{
    /** The most roles the form offers: the largest page a list gives (SEC-48). */
    private const int ROLES_OFFERED = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses the roles.
     * @param  Places  $places  The areas a holding may be limited to.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private Places $places,
        private Factory $views,
    ) {}

    /**
     * The form.
     *
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(string $personId): Response
    {
        $roles = $this->api->listRoles(null, self::ROLES_OFFERED);
        if ($roles instanceof Refusal) {
            return $this->answers->refusedPage($roles, 'listRoles', 'Give a role');
        }
        $person = $this->api->readPerson($personId);
        if ($person instanceof Refusal && $person->error->code === RefusalCode::NotFound->value) {
            return $this->answers->refusedPage($person, 'readPerson', 'Give a role');
        }
        $areas = $this->places->all(HardwareLocationType::Area);

        return new Response($this->views->make('admin.roles.give', [
            'personId' => $personId,
            'name' => $person instanceof Refusal ? null : $person->displayName,
            'roles' => $roles->items,
            'areas' => $areas instanceof Refusal ? [] : AreaTree::of($areas)->choicesFor(null)->rows,
        ])->render());
    }
}
