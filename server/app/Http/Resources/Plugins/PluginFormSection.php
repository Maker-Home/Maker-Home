<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Contracts\Capabilities\PluginForm;
use App\Support\Contract\AtMost;
use App\Support\Contract\Example;

/**
 * A section of a form on a plugin's page (INT-6): its fields, and the one action its Save sends with the
 * values by field key, whose label is the Save's words.
 */
#[Example(['fields' => []])]
final readonly class PluginFormSection
{
    /**
     * @param  list<PluginFormField>  $fields  Its fields, in order.
     * @param  PluginActionEntry  $action  What its Save sends.
     */
    public function __construct(
        #[AtMost(PluginForm::MOST_FIELDS)] public array $fields,
        public PluginActionEntry $action,
    ) {}
}
