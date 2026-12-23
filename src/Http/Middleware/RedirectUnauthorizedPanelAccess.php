<?php

namespace Mmoollllee\Cms\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate as FilamentAuthenticate;
use Filament\Models\Contracts\FilamentUser;
use Illuminate\Database\Eloquent\Model;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\Response;

class RedirectUnauthorizedPanelAccess extends FilamentAuthenticate
{
    /**
     * @param  array<string>  $guards
     *
     * Handle an incoming request.
     */
    public function handle($request, Closure $next, ...$guards): Response
    {
        $guard = Filament::auth();

        if (! $guard->check()) {
            $this->authenticate($request, $guards);

            return $next($request);
        }

        $this->auth->shouldUse(Filament::getAuthGuard());

        /** @var Model $user */
        $user = $guard->user();

        if (! $user instanceof FilamentUser) {
            abort_if(! app()->isLocal(), 403);

            return $next($request);
        }

        $panel = Filament::getCurrentOrDefaultPanel();

        if ($user->canAccessPanel($panel)) {
            return $next($request);
        }

        // A redirect would take Livewire's request, not the page, and the browser refuses to
        // follow it to the domain of another site: a click would do nothing and say nothing.
        abort_if(Livewire::isLivewireRequest(), 403);

        $defaultTenant = Filament::getUserDefaultTenant($user);
        $defaultUrl = $panel->getUrl($defaultTenant);

        if (filled($defaultUrl) && $defaultUrl !== $request->fullUrl()) {
            return redirect()->to($defaultUrl);
        }

        abort(403);
    }
}
