<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * One saved view in the Views menu of a list's bar (docs/design.md ADM-1, REP-3): its name, the list's
 * address with its filters, its order and its id (`view`), and whether it is the open view. A view of the
 * person's own carries Share or Unshare and Delete, each with its address; another person's shared view
 * says who shared it where the API names them, and carries no control. Its controls send back the
 * view's version tag as the list of views read it (App\Support\Admin\RecordTags).
 */
final readonly class BarView
{
    /**
     * @param  string  $id  The view's id.
     * @param  string  $label  Its name.
     * @param  string  $href  The list's address with its filters, its order and its id, at the first page.
     * @param  bool  $current  Whether it is the open view.
     * @param  bool  $mine  Whether it is the person's own.
     * @param  bool  $shared  Whether it is shared with everyone who can open the list.
     * @param  ?string  $by  The name of the person who shared it, for another person's where the API names them; null otherwise.
     * @param  ?string  $share  Where Share or Unshare is sent, for one of the person's own; null otherwise.
     * @param  ?string  $delete  Where Delete is sent, for one of the person's own; null otherwise.
     * @param  string  $etag  The view's version tag, as the list of views read it.
     */
    public function __construct(
        public string $id,
        public string $label,
        public string $href,
        public bool $current,
        public bool $mine,
        public bool $shared,
        public ?string $by,
        public ?string $share,
        public ?string $delete,
        public string $etag = '',
    ) {}
}
