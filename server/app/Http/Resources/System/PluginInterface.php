<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

use App\Enums\Integrations\PluginInterfaceRole;
use App\Enums\Integrations\ServerPart;
use App\Support\Contract\Example;

/**
 * One of the server's plugin interfaces (INT-19): its version, the part of the server that
 * calls it, its doc comment, its methods, its optional abilities, how a plugin says it implements it, and the
 * fake and the conformance suite a plugin starts from.
 */
#[Example(['id' => 'paymentInterface', 'name' => 'PaymentInterface', 'className' => 'App\\Contracts\\Plugins\\PaymentInterface', 'file' => 'server/app/Contracts/Plugins/PaymentInterface.php', 'role' => 'capability', 'version' => '3', 'part' => 'payments', 'summary' => 'What a payment plugin does: charge, refund and save a method.', 'references' => ['PAY-1'], 'declaredBy' => null, 'fake' => null, 'conformance' => null])]
final readonly class PluginInterface
{
    /**
     * @param  string  $id  The capability's key for a capability's interface (`paymentInterface`); otherwise the class's short name with a small first letter (`webhookReceiver`).
     * @param  string  $name  The class's short name.
     * @param  string  $className  The class's fully qualified name.
     * @param  string  $file  Its file, by its path from the repository's root.
     * @param  PluginInterfaceRole  $role  What it is to a plugin.
     * @param  ?string  $version  Its version (INT-12), which a plugin's manifest gives as the one it implements; null where it has none.
     * @param  ServerPart  $part  The part of the server that calls it.
     * @param  string  $summary  Its doc comment, as plain text, its paragraphs kept.
     * @param  list<string>  $references  The references to the design its doc comment makes, each as written, each once.
     * @param  list<PluginMethod>  $methods  Its methods, then those of each ability's own PHP interface in the order of the abilities.
     * @param  list<PluginInterfaceAbility>  $abilities  Its optional abilities, which a plugin declares in its manifest (INT-4); empty where it has none.
     * @param  ?string  $declaredBy  How a plugin says it implements it beside its capability; null for the others.
     * @param  ?string  $fake  The fully qualified class of its fake plugin, which a new plugin starts from (INT-5); null where it has none.
     * @param  ?string  $conformance  The fully qualified class of its conformance suite, which a plugin passes to be accepted (INT-5); null where it has none.
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $className,
        public string $file,
        public PluginInterfaceRole $role,
        public ?string $version,
        public ServerPart $part,
        public string $summary,
        public array $references,
        public array $methods,
        public array $abilities,
        public ?string $declaredBy,
        public ?string $fake,
        public ?string $conformance,
    ) {}
}
