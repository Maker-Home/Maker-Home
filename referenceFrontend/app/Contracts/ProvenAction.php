<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Support\Api\ShownRefusal;

/**
 * Something a person does on a page that may have to wait for a reauthentication (docs/design.md SEC-59):
 * the call to the API, made from the data the form gave. It is made once when the form is sent and,
 * when the API answered that a reauthentication is needed, once more when the form is sent again after the
 * person has given it in the dialog that confirms it is you (App\Services\Admin\SystemScreenResponses).
 */
interface ProvenAction
{
    /**
     * Make the call.
     *
     * @param  array<string, mixed>  $data  What the form gave, as the action's page built it.
     * @return string|ShownRefusal The sentence that says it was done, or the API's refusal as a person
     *                             may see it, `reauthenticationNeeded` among them.
     */
    public function perform(array $data): string|ShownRefusal;
}
