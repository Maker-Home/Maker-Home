{{--
    The person's saved views of a report (App\Http\Controllers\Admin\Reports\ShowSavedViews, ADM-1, REP-3),
    the oldest first, each a link that opens the report with it, or, asked from an admin list ($list, its
    address), the list with the view's filters. The page asking opens it in a modal, by the element marked
    data-mh-modal-body; with script off it is a page of its own, with a way back.
--}}
@use('App\Http\Controllers\Admin\Reports\ListViews')
<x-layouts.admin title="Saved views" width="reading">
    <section class="mh-modal-page" data-mh-modal-body data-mh-modal-title="Saved views" data-mh-modal-title-id="savedViewsTitle" aria-labelledby="savedViewsTitle" data-testid="savedViewList">
        <header class="mh-modal__header">
            <h1 class="mh-modal__title" id="savedViewsTitle">Saved views</h1>
            <p class="mh-modal__line">Your saved views of {{ $report->name }}. Only you see them.</p>
        </header>
        <div class="mh-modal__answer">
            @if ($views === [])
                <p class="mb-0" data-testid="noViews">{{ $list === null ? 'You have no saved view of this report. Run it with the filters you want, then press Save view.' : 'You have no saved view of this list. Filter it as you want, then press Save view.' }}</p>
            @else
                <ul class="list-unstyled mb-0">
                    @foreach ($views as $view)
                        <li class="mb-1" data-testid="savedViewLink"><a href="{{ $list === null ? route('admin.reports.view', ['reportKey' => $report->key, 'savedViewId' => $view->id]) : ListViews::opening($list, $view->id) }}">{{ $view->name }}</a></li>
                    @endforeach
                </ul>
            @endif
        </div>
        <footer class="mh-modal__actions">
            <a class="btn btn-outline-secondary" href="{{ $list ?? route('admin.reports.show', ['reportKey' => $report->key]) }}" data-mh-modal-close>Close</a>
        </footer>
    </section>
</x-layouts.admin>
