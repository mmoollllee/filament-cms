<?php

namespace Mmoollllee\Cms\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Mmoollllee\FilamentTenantAccess\Contracts\TenantOwner;

/**
 * The site layer's tenant: a website. Implemented by an application's tenant
 * model (registered via Cms::useTenantModel()).
 *
 * Extends the content engine's Tenant (membership, `site_key`) with what the
 * site shell, the head, the shortcodes and the panel read: branding, SEO
 * defaults, contact settings and social links. Membership is
 * filament-tenant-access' TenantOwner, fulfilled by the HasTenantUsers trait
 * every tenant model already uses. Auth-related methods take the framework
 * Authenticatable contract (not a concrete User).
 */
interface SiteTenant extends HasSeoDefaults, HasSiteSettings, Tenant, TenantOwner
{
    /** Human-readable brand/display name, used as a navigation fallback label. */
    public function displayName(): string;

    /** Whether the given (possibly null/guest) user may see this tenant. */
    public function isVisibleTo(?Authenticatable $user): bool;


    /** Tagline/claim shown alongside the brand name (null when unset). */
    public function resolvedBrandClaim(): ?string;

    /** Public URL of the primary (main) logo, with branding inheritance. */
    public function resolvedMainLogoUrl(): ?string;

    /** Public URL of the secondary logo, with branding inheritance. */
    public function resolvedSecondaryLogoUrl(): ?string;

    /** Dedicated raster e-mail logo path, with branding inheritance (null when unset). */
    public function resolvedMailLogoPath(): ?string;

    /** Mail-client-safe (raster, absolute) logo URL; null → fall back to text. */
    public function resolvedMailLogoUrl(): ?string;

    /** Public URL of the favicon, with branding inheritance (null when unset). */
    public function resolvedFaviconUrl(): ?string;

    /** Public URL of the default Open Graph image, with branding inheritance. */
    public function resolvedDefaultOgImageUrl(): ?string;

    /** Computed default SEO/document title for this tenant. */
    public function resolvedDefaultSeoTitle(): string;

    /** Frontend document title for a content record (null → the tenant default). */
    public function frontendTitleFor(?Content $content = null): string;

    /** Frontend document title for a raw title/path pair (unsaved form state). */


    /** Effective primary brand color (hex), falling back to the default. */
    public function resolvedPrimaryColor(): string;

    /** Resolve a branding/site setting attribute, applying inheritance + default. */

    /**
     * Social links prepared for display.
     *
     * @return array<int, array<string, mixed>>
     */
    public function resolvedSocialLinksForDisplay(): array;
}
