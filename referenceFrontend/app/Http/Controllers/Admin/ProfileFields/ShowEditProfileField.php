<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ProfileFields;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/profileFields/{profileFieldKey}/edit`: the form that changes a profile field (docs/design.md
 * MEM-13), drawn from the field as the API's list answers it ({@see ProfileFieldOnList}): its name, who
 * sees a person's value and the website directory's tick, with its key shown and never sent. The list
 * opens it in a modal, and it is a page of its own with script off. A field on no page of the list is the
 * not-found page.
 */
final readonly class ShowEditProfileField
{
    /**
     * @param  ProfileFieldOnList  $fields  Finds the field.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ProfileFieldOnList $fields,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $profileFieldKey  The field's key, from the path.
     *
     * @throws NotFoundHttpException When no page of the list holds the field.
     */
    public function __invoke(string $profileFieldKey): Response
    {
        $field = $this->fields->find($profileFieldKey);
        if ($field instanceof Refusal) {
            return $this->pages->refusedPage($field, 'listProfileFields', 'Edit the field');
        }
        if ($field === null) {
            throw new NotFoundHttpException;
        }

        return new Response($this->views->make('admin.profileFields.edit', ['field' => $field])->render());
    }
}
