<?php

declare(strict_types=1);

namespace App\Support\Admin;

use Illuminate\Http\Request;

/**
 * What an admin form or page hands over in case the API asks for a reauthentication (docs/design.md SEC-59):
 * the record the reauthentication is for, and the request, which is offered to send again once the reauthentication is given
 * (App\Services\Admin\Reauthentications).
 */
final readonly class ReauthenticationFor
{
    /**
     * @param  array<string, string>  $pathParameters  The record, as the operation's path parameters by name.
     * @param  Request  $request  The form the person sent, or the page they asked for.
     */
    public function __construct(
        public array $pathParameters,
        public Request $request,
    ) {}
}
