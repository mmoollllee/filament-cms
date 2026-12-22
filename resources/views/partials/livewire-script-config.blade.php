{{--
    Tells the app's bundle that this page has a Livewire component: with
    `window.livewireScriptConfig` set, the bundle starts Livewire, which brings the
    page's one Alpine. Without it Livewire injects a script of its own, and the bundle
    loads a second Alpine next to it. Nothing on a page without a component, which gets
    by with the smaller standalone Alpine. The onepager shell sets it on every page: its
    forms arrive later, with their sections.
    <x-site.layout> includes this; an app with its own shell adds
    @include('cms::partials.livewire-script-config') before </body>.
--}}
@if (\Livewire\Features\SupportAutoInjectedAssets\SupportAutoInjectedAssets::$hasRenderedAComponentThisRequest && ! app(\Livewire\Mechanisms\FrontendAssets\FrontendAssets::class)->hasRenderedScripts)
    @livewireScriptConfig
@endif
