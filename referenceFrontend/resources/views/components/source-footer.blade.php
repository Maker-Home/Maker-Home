{{--
    The footer of every page: the offer of the source that the license asks a copy run over a network
    to make (docs/design.md POR-17, D181). The address is MH_SOURCE_URL, never written in a template.
--}}
<footer class="footer footer-transparent d-print-none">
    <div class="container-xl">
        <p class="mb-0 text-secondary">
            MakerHome is free software under the GNU Affero General Public License.
            <a href="{{ app(\App\Support\FrontendWiring::class)->sourceUrl() }}" class="link-secondary" data-testid="sourceLink">
                <x-icon name="code" />
                Get the source of this copy
            </a>
        </p>
    </div>
</footer>
