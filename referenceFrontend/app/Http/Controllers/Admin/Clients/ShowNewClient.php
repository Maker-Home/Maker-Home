<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Clients;

use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/clients/new`: the form that registers a client (docs/design.md API-14): its name and the
 * exact addresses it may send people back to, one on each line.
 */
final readonly class ShowNewClient
{
    /**
     * @param  Factory  $views  Blade.
     */
    public function __construct(private Factory $views) {}

    /**
     * The form.
     */
    public function __invoke(): Response
    {
        return new Response($this->views->make('admin.clients.new')->render());
    }
}
