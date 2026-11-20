<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\AccessCredentialType;
use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/hardware/{hardwareId}/credentialTypes`: the form that sets what a piece of hardware reads
 * (docs/design.md ACC-24): a tick for each type of credential, with those it reads now ticked. The
 * Hardware page opens it in a modal ({@see SetCredentialTypes}). Setting it asks a recent
 * reauthentication, and the person may be asked to confirm it is them.
 */
final readonly class ShowSetCredentialTypes
{
    /**
     * @param  ApiClient  $api  The piece.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $hardwareId  The piece's id, from the path.
     */
    public function __invoke(string $hardwareId): Response
    {
        $piece = $this->api->readHardware($hardwareId);
        if ($piece instanceof Refusal) {
            return $this->pages->refusedPage($piece, 'readHardware', 'Reads');
        }

        return new Response($this->views->make('admin.hardware.credentialTypes', [
            'piece' => $piece,
            'reads' => array_map(static fn (AccessCredentialType|string $type): string => $type instanceof AccessCredentialType ? $type->value : $type, $piece->credentialTypes),
        ])->render());
    }
}
