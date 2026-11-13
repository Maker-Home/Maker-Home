<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Keys;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\PermissionCatalogue;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/keys/new`: the form that makes an integration key (docs/design.md API-22, PRM-12): its
 * name, the permissions it is given from the catalogue, every one but those for a person only, its end
 * and how often it is expected to call. Which of them the maker may give is the API's to say.
 */
final readonly class ShowNewIntegrationKey
{
    /**
     * @param  PermissionCatalogue  $catalogue  The permissions a key may be given.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private PermissionCatalogue $catalogue,
        private AdminAnswers $answers,
        private Factory $views,
    ) {}

    /**
     * The form.
     */
    public function __invoke(): Response
    {
        $permissions = $this->catalogue->all();
        if ($permissions instanceof Refusal) {
            return $this->answers->refusedPage($permissions, 'listPermissions', 'New integration key');
        }

        return new Response($this->views->make('admin.keys.new', ['permissions' => PermissionCatalogue::forKeys($permissions)])->render());
    }
}
