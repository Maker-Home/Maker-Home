<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Enums\Catalogue\HookName;

/**
 * Announces a hook (docs/design.md section 6.3, INT-7): the one way a part says that something
 * happened.
 *
 * It writes the announcement in the transaction that made the change, so a change rolled back is never
 * announced and a change committed always is; listeners and outgoing webhooks run afterwards, each as a
 * job of its own. It refuses outside a transaction, and a record brought in by an import is announced to
 * nobody (MIG-22).
 *
 * A part that changed a record and knows which of its fields changed says so, by the names the API gives
 * those fields (`dateOfBirth`, never `date_of_birth`), so a subscriber can tell what to read again. The
 * list is empty where the hook is not about a change of fields.
 */
interface HookAnnouncer
{
    /**
     * Announce one hook.
     *
     * @param  HookName  $hook  What happened.
     * @param  array<string, string|int|bool|null>  $about  The public ids and plain facts it is about,
     *                                                      such as `['personId' => ...]`; never a secret.
     * @param  list<string>  $changedFields  The API's names of the fields that changed, each once.
     *
     * @throws \LogicException When no transaction is open, or a changed field is not a lowerCamelCase name.
     */
    public function announce(HookName $hook, array $about, array $changedFields = []): void;
}
