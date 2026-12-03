<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Proofs;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/proofTypes/{proofTypeId}/rename`: the form that renames a type of proof for a lower price
 * (docs/design.md MEM-23), with the name it has now, as readProofType answers it. The list opens it in a
 * modal, and it is a page of its own with script off.
 */
final readonly class ShowRenameProofType
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $proofTypeId  The type's id, from the path.
     */
    public function __invoke(string $proofTypeId): Response
    {
        $this->access->token();
        $type = $this->pool->readProofType($proofTypeId)->answer();
        if ($type instanceof Refusal) {
            return $this->pages->refusedPage($type, 'readProofType', 'Rename the proof type');
        }

        return new Response($this->views->make('admin.proofs.typeRename', ['type' => $type])->render());
    }
}
