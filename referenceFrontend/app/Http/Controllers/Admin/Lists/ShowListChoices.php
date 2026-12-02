<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Lists;

use App\Enums\ListFilterType;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListAddress;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Admin\Lists\RecordChoices;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/listViews/choices`: the choices of a list's filter of a record, which its pill on the list's
 * bar fetches when it is opened (docs/design.md ADM-1; docs/codingStandards.md, Pages: the choices of one
 * form are fetched when they are asked for). It takes the list's address as the bar has it (`from`), read by
 * the registered lists, and the field of the filter (`field`), which must be a filter of a record of that
 * list whose field the person is shown; anything else is answered as a list not found. It reads the
 * records to choose among by the filter's own reader, once, and names each as a link to the list's address
 * with the field set to it, at its first page, the open view kept. With script, public/assets/listBar.js
 * asks for it as JSON (`{field, choices: [{value, name}]}`, never kept) and draws each as a radio of the
 * pill, sending nothing; with script off it is a page of its own, a choice's link opens the list with it
 * set, and Back leads to the list.
 */
final readonly class ShowListChoices
{
    /** The query's name of the filter's field. */
    public const string FIELD = 'field';

    /** What the page says where no record can be chosen. */
    public const string NONE = 'There is nothing to choose from.';

    /**
     * @param  ListRegistry  $lists  The registered lists.
     * @param  ListBars  $bars  Whether the person is shown the filter.
     * @param  ListViewForms  $forms  The list's open view, and the page for a list not found.
     * @param  Container  $container  Makes the filter's reader of its choices.
     * @param  UrlGenerator  $urls  The list's address with a choice set.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ListRegistry $lists,
        private ListBars $bars,
        private ListViewForms $forms,
        private Container $container,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's address and the field in its query; one that asks for JSON is answered the choices alone.
     */
    public function __invoke(Request $request): Response|JsonResponse
    {
        $field = FormInput::query($request, self::FIELD);
        if ($field === null) {
            return $this->forms->noList(ListBars::SHOW_CHOICES);
        }
        $list = null;
        $filter = null;
        foreach ($this->lists->allAt(FormInput::query($request, ListAddress::FIELD)) as $read) {
            $found = in_array($field, $read->list->routeParameters, true) ? null : $read->list->filterOf($field);
            if ($found !== null && $found->type === ListFilterType::Record && $found->records !== null && $found->field === $field && $this->bars->shows($found)) {
                [$list, $filter] = [$read, $found];
                break;
            }
        }
        if ($list === null || $filter === null || $filter->records === null) {
            return $this->forms->noList(ListBars::SHOW_CHOICES);
        }
        $reader = $this->container->make($filter->records);
        $choices = $reader instanceof RecordChoices ? ($reader->choices() ?? []) : [];
        if ($request->expectsJson()) {
            $values = [];
            foreach ($choices as $id => $name) {
                $values[] = ['value' => (string) $id, 'name' => $name];
            }

            return new JsonResponse(['field' => $field, 'choices' => $values], 200, ['Cache-Control' => 'no-store, private']);
        }
        $view = $this->forms->viewOf($list);
        $links = [];
        foreach ($choices as $id => $name) {
            $links[] = ['value' => (string) $id, 'name' => $name, 'href' => $this->urls->route($list->list->routeName, [
                ...$list->routeParameters,
                ...$list->query->with([$field => (string) $id]),
                ...($view === null ? [] : [ListDeclaration::VIEW => $view]),
            ])];
        }

        return new Response($this->views->make('admin.lists.choices', [
            'title' => $filter->label,
            'field' => $field,
            'links' => $links,
            'back' => $this->forms->back($list),
        ])->render());
    }
}
