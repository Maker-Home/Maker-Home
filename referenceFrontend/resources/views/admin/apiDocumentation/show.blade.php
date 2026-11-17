{{--
    The API documentation (App\Http\Controllers\Admin\ApiDocumentation\ShowApiDocumentation): under the
    title, the one element of the committed viewer (public/assets/vendor/redoc/), which reads the contract
    from the frontend's own address and draws it in the browser, with its reporting to its maker turned off
    and the contract's markup cleaned. Every word below the title is the viewer's own. With script off the
    page says it needs JavaScript and links to the OpenAPI file.
--}}
<x-layouts.admin title="API documentation" width="full">
    <x-slot:scripts>
        <script type="module" src="/assets/vendor/redoc/redoc.standalone.js?v={{ (int) filemtime(public_path('assets/vendor/redoc/redoc.standalone.js')) }}"></script>
    </x-slot:scripts>
    <x-page-header title="API documentation" />
    <noscript>
        <p data-testid="needsScript">This page needs JavaScript. <a href="{{ route('admin.apiDocumentation.contract', [], false) }}">Download the OpenAPI file</a></p>
    </noscript>
    <redoc spec-url="{{ route('admin.apiDocumentation.contract', [], false) }}" disable-telemetry="true" sanitize="true" data-testid="apiDocumentation"></redoc>
</x-layouts.admin>
