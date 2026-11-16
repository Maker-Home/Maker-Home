<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Services;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/services/new` and `GET /admin/services/{serviceId}/change`: the form that adds a service or
 * changes one (docs/design.md SVC-1, SVC-3): its name, a price by the month, by the year or both, who may
 * take it, its grace in days and whether it may be taken now; a new one also asks whether it hands out
 * numbered units, which never changes. A change starts from the service as readService gives it, one
 * call; a new one calls nothing. The list opens it in a modal, and it is a page of its own with script off.
 */
final readonly class ShowServiceForm
{
    /**
     * @param  ApiClient  $api  The API.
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
     * @param  ?string  $serviceId  The service changed, from the path; null for a new one.
     */
    public function __invoke(?string $serviceId = null): Response
    {
        $service = null;
        if ($serviceId !== null) {
            $service = $this->api->readService($serviceId);
            if ($service instanceof Refusal) {
                return $this->pages->refusedPage($service, 'readService', 'Change the service');
            }
        }

        return new Response($this->views->make('admin.services.form', ['service' => $service])->render());
    }
}
