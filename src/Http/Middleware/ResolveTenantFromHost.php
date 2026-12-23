<?php

namespace Mmoollllee\Cms\Http\Middleware;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Mmoollllee\Cms\Cms;
use Mmoollllee\Cms\Support\CacheKeys;
use Mmoollllee\Cms\Support\ModelCache;
use Mmoollllee\Cms\Support\Preview\PreviewMode;
use Mmoollllee\Cms\Support\Tenancy\CurrentTenant;
use Mmoollllee\Cms\Support\Tenancy\TenantDomain;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Resolves the current tenant from the request's Host header.
 *
 * Looks up the Tenant whose `primary_domain` matches the request host.
 * Stores the tenant in CurrentTenant (singleton) and as a request attribute
 * so downstream controllers and views can access it.
 *
 * Applied to all frontend routes. A tenant answers with and without `www.`: the
 * spelling that is not its `primary_domain` redirects to the one that is. Returns
 * 404 if no tenant matches either.
 *
 * @see CurrentTenant — value holder for the resolved tenant
 */
class ResolveTenantFromHost
{
    public function __construct(
        protected CurrentTenant $currentTenant,
        protected PreviewMode $previewMode,
    ) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $tenant = $this->tenantFor($request->getHost());

        if ($tenant === null) {
            return $this->redirectToOwnSpelling($request) ?? throw new NotFoundHttpException;
        }

        $this->currentTenant->set($tenant);
        $request->attributes->set('tenant', $tenant);

        // Draft preview ("Vorschau"): toggled via ?preview=1/0, remembered in the
        // session, only effective for superadmins/members of THIS tenant.
        $this->previewMode->activateFromRequest($request, $tenant);

        return $next($request);
    }

    protected function tenantFor(string $host): ?Model
    {
        $cacheKey = CacheKeys::tenantDomain($host);

        // Cached as a scalar attribute array (ModelCache) — L13 cache stores refuse
        // to unserialize objects (`cache.serializable_classes = false` default).
        $tenant = ModelCache::unpack(Cms::tenantModel(), Cache::get($cacheKey));

        if ($tenant === null) {
            $tenant = Cms::tenantModel()::query()
                ->where('primary_domain', $host)
                ->first();

            // Cache only a real hit — NEVER the miss. The host comes from the (spoofable)
            // Host header, so rememberForever'ing a null miss would let an attacker grow the
            // cache store without bound with junk hosts, and would also shadow a domain later
            // assigned to a tenant until a manual cache clear.
            if ($tenant !== null) {
                Cache::forever($cacheKey, ModelCache::pack($tenant));
            }
        }

        return $tenant;
    }

    /**
     * The same page under the spelling the site uses itself. Not served under both: search
     * engines would see every page twice, a visitor would have two sets of cookies, and the
     * panel's routes know the `primary_domain` only.
     *
     * Only for what is opened. Nothing can be submitted from here, as no page is ever shown
     * under the other spelling.
     */
    protected function redirectToOwnSpelling(Request $request): ?Response
    {
        if (! $request->isMethodCacheable()) {
            return null;
        }

        $domain = $this->tenantFor(TenantDomain::otherSpelling($request->getHost()))?->getAttribute('primary_domain');

        if ($domain === null) {
            return null;
        }

        $port = Str::after($request->getHttpHost(), $request->getHost());

        return redirect()->away($request->getScheme().'://'.$domain.$port.$request->getRequestUri(), 301);
    }
}
