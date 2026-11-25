{{--
    The problems section of a plugin's page (App\Http\Controllers\Admin\Plugins\ShowPlugin): each problem
    with its settings that the plugin reports, as a notice in the plugin's own words, what cannot be done
    in bold and then what to change, with when the plugin last met it.
--}}
<div id="pluginProblems" data-testid="pluginProblems">
    @foreach ($problems as $problem)
        <div class="alert alert-danger" role="status" data-testid="pluginProblem">
            <strong>{{ $problem->title }}.</strong> {{ $problem->detail }}@if ($problem->since !== null) <span class="text-secondary">Last seen <x-moment :at="$problem->since" />.</span>@endif
        </div>
    @endforeach
</div>
