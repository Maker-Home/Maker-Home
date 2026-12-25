<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\System;

use App\Http\Resources\System\PluginInterfaceSpecification;
use App\Services\System\PluginInterfaces;

/**
 * Read the server's plugin interfaces (INT-19): the specification someone writes a plugin from,
 * read from the code as the contract is. What every plugin implements and the fields of its manifest; each
 * capability's interface with its version, the part of the server that calls it, its methods with their
 * signatures, the refusals each may answer and the ability it needs, its abilities with the PHP interface
 * each adds, and the fake and the conformance suite a plugin starts from; the receiver of calls and the
 * rules a plugin implements beside its capability; what the core hands a plugin and the services a manifest
 * may name; every typed object those methods take and answer, field by field, by name; and the steps of
 * adding a plugin. Its words are the code's own doc comments. It names no plugin that is installed. The set
 * is fixed by the code, so it is one record, answered whole.
 */
final readonly class ReadPluginInterfaces
{
    /**
     * @param  PluginInterfaces  $interfaces  The plugin interfaces, read from the code.
     */
    public function __construct(private PluginInterfaces $interfaces) {}

    /** The plugin interfaces. */
    public function __invoke(): PluginInterfaceSpecification
    {
        return $this->interfaces->read();
    }
}
