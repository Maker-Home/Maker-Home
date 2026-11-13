{{-- The jobs screens' own pages, one tab each, the one shown marked. --}}
<nav aria-label="Jobs pages" class="mb-3">
    <ul class="nav nav-pills">
        @foreach (['admin.jobs' => 'Schedule', 'admin.jobs.schedulable' => 'Schedule a job', 'admin.jobs.runs' => 'Runs', 'admin.jobs.queue' => 'Job queue'] as $tabRoute => $tabLabel)
            <li class="nav-item">
                <a @class(['nav-link', 'active' => request()->routeIs($tabRoute)]) href="{{ route($tabRoute) }}" @if (request()->routeIs($tabRoute)) aria-current="page" @endif>{{ $tabLabel }}</a>
            </li>
        @endforeach
    </ul>
</nav>
