import {
    anchorIdFromHash,
    debounce,
    HEADER_OFFSET,
    HISTORY_SETTLE_MS,
    indicatorLabel as resolveIndicatorLabel,
    isUnmodifiedPrimaryClick,
    navigationCurrentPath as resolveNavigationCurrentPath,
    navigationHomePath as resolveNavigationHomePath,
    navigationRootPath as resolveNavigationRootPath,
    normalizedHash,
    parseJsonDataset,
    rafThrottle,
    scrollWindowTo,
    selectorEscape,
} from './navigation-shared';

/** The visitor's own hand on the page: wheel, touch, a press on the scrollbar, keyboard. */
const VISITOR_INPUT_EVENTS = ['wheel', 'pointerdown', 'keydown'];

/** Input this recent makes a scroll the visitor's own, whatever moved along with it. */
const VISITOR_INPUT_WINDOW_MS = 300;

/** No scroll frame for this long: a smooth scroll has come to rest. */
const SMOOTH_SCROLL_SETTLE_MS = 200;

/** A smooth scroll is aimed anew at most this often: each aim starts it over from rest. */
const REAIM_INTERVAL_MS = 100;

/** Whether a scroll with this behavior animates — `auto` follows the page's `scroll-behavior`. */
const scrollsSmoothly = (behavior) => behavior === 'smooth'
    || (behavior === 'auto' && window.getComputedStyle(document.documentElement).scrollBehavior === 'smooth');

/** An element's top in the document (px). */
const documentTop = (element) => element.getBoundingClientRect().top + window.scrollY;

/**
 * How far the page still has to scroll to close a distance of `delta` px — less where it
 * cannot scroll that far, nothing where it is at its end.
 */
const remainingScroll = (delta) => {
    const maxScroll = Math.max(0, document.documentElement.scrollHeight - window.innerHeight);

    return Math.min(Math.max(window.scrollY + delta, 0), maxScroll) - window.scrollY;
};

/** How far a section is from where `scrollIntoView({ block: 'start' })` puts it (px). */
const sectionLandingDelta = (section) => section.getBoundingClientRect().top
    - (parseFloat(window.getComputedStyle(section).scrollMarginTop) || 0)
    - (parseFloat(window.getComputedStyle(document.documentElement).scrollPaddingTop) || 0);

/**
 * Alpine component behind the onepager shell (`frontend/onepager.blade.php`).
 *
 * Drives the section-based single page: lazy-loads section HTML from the
 * `content.fragment` endpoint, tracks the active section on scroll (updating
 * URL, document title and header indicator), handles in-page link clicks,
 * hash anchors and history navigation.
 *
 * View contract (see the shell Blade view):
 * - root element carries `data-content-endpoint`
 * - each section is `.onepager-section` with `data-path`, `data-loaded`,
 *   `data-title`, `data-label`, `data-navigation` and optional `data-anchor`
 *
 * Visual behavior (scroll hints, hero fades, header measuring, …) is NOT
 * part of this core: apps layer it on top via `registerCmsFrontend(Alpine,
 * overrides)` (see index.js) using the extension hooks `updateViewportState()`,
 * `showLogo()` and `onResize()`, typically from the app's own
 * `resources/js/site/`.
 */
export default (rootElement) => ({
    rootElement,
    sections: [],
    sectionMap: new Map(),
    sectionNavigationContexts: new Map(),
    sectionAnchorMap: new Map(),
    sectionAnchorPathMap: new Map(),
    sectionLoads: new Map(),
    activePath: '/',
    // How a navigation holds the section it went to: 'scrolling' while its smooth scroll
    // is under way (holdWhileScrolling()), 'landed' once it got there (holdLanded()),
    // null once the page is scrolled on. The URL names the section from the start,
    // before the opening jump has run.
    hold: 'landed',
    // The smooth navigation under way: its section, where it goes, how it scrolls there.
    navigation: null,
    // What a landed navigation went to: the section, or the anchor inside it.
    heldElement: null,
    // The page's own overflow-anchor while a smooth navigation has scroll anchoring off.
    overflowAnchorBefore: null,
    navigations: 0,
    visitorInputAt: Number.NEGATIVE_INFINITY,
    menuOpen: false,
    lastSectionTop: null,
    lastScrollY: null,
    lastHeldOffset: null,
    lastFrameScrollY: null,
    popstateHandled: false,
    init() {
        this.scrollFrame = rafThrottle(() => this.handleScrollFrame());
        this.resizeFrame = rafThrottle(() => this.handleResizeFrame());
        this.settleHistory = debounce(() => this.replaceHistory(this.activePath), HISTORY_SETTLE_MS);
        this.settleSmoothScroll = debounce(() => this.landHold(), SMOOTH_SCROLL_SETTLE_MS);

        this.sections = Array.from(this.rootElement.querySelectorAll('.onepager-section'));
        this.sectionMap = new Map(this.sections.map((section) => [section.dataset.path, section]));
        this.sectionNavigationContexts = new Map(this.sections.map((section) => [
            section.dataset.path,
            parseJsonDataset(section.dataset.navigation, null),
        ]));
        this.sectionAnchorMap = new Map(this.sections
            .filter((section) => Boolean(section.dataset.anchor))
            .map((section) => [section.dataset.path, section.dataset.anchor]));
        this.sectionAnchorPathMap = new Map(this.sections
            .filter((section) => Boolean(section.dataset.anchor))
            .map((section) => [section.dataset.anchor, section.dataset.path]));
        this.contentEndpoint = this.rootElement.dataset.contentEndpoint;
        this.activePath = this.pathForLocation(window.location.pathname || '/', window.location.hash)
            || window.location.pathname
            || '/';
        this.updateViewportState();

        this.loadingObserver = new IntersectionObserver((entries) => {
            entries.forEach((entry) => {
                if (!entry.isIntersecting) {
                    return;
                }

                void this.loadSection(entry.target.dataset.path);
            });
        }, {
            rootMargin: '320px 0px',
            threshold: 0.01,
        });

        this.sections.forEach((section) => this.loadingObserver.observe(section));
        this.anchorSectionsOnLoad();
        this.prefetchAdjacent(this.activePath);
        this.updateDocumentTitle(this.titleForPath(this.activePath));

        this.visitorInput = new AbortController();
        VISITOR_INPUT_EVENTS.forEach((type) => window.addEventListener(type, () => this.noteVisitorInput(), {
            capture: true,
            passive: true,
            signal: this.visitorInput.signal,
        }));

        window.requestAnimationFrame(async () => {
            const aliasedSectionPath = this.sectionPathFromHash(window.location.hash);

            if (aliasedSectionPath !== null) {
                await this.goToSection(aliasedSectionPath, false, 'auto', true);

                return;
            }

            await this.goToSection(this.activePath, false, 'auto', true);
            await this.handleHashNavigation(window.location.hash, this.activePath, 'auto');
        });
    },
    /**
     * Hold the reading position when a section ABOVE the active one changes height.
     *
     * A deep link (`/unternehmen`) renders that one section server-side and
     * leaves the rest as viewport-tall placeholders, so the opening scroll lands
     * on it before its predecessors hold anything. Every one of them that loads
     * afterwards grows past its placeholder and pushes the section the visitor
     * is reading down the page — for a section that ends up several viewports
     * tall (a pinned slider claiming a scroll runway, say) by more than a
     * screen, which drops the reader inside a section they never asked for. What
     * they see is the header indicator naming the deep-linked section and then
     * silently changing to another one.
     *
     * Browsers call this scroll anchoring and Chromium does it natively — but
     * WebKit long implemented none of it, and even where it exists it is suppressed
     * for the very layout changes that matter here (a computed `position`
     * change, which is exactly what a slider pinning itself does).
     *
     * So the correction is measured, not computed: how far the active section
     * ACTUALLY moved from where it was last seen (`lastSectionTop`), which is
     * the same residual the resize handler corrects. Measuring the residual
     * rather than summing the height changes is what makes it safe to run
     * alongside the browser's own anchoring and alongside `handleResizeFrame()`
     * — where either of those already did the work, the residual is zero and
     * this does nothing. Summing height deltas would instead correct a second
     * time, and would read a viewport resize (every section changes height at
     * once) as drift.
     *
     * Sections at or after the active one are ignored: growth below the reading
     * position moves nothing above it, and the active section resizing under the
     * reader is the pinned slider doing its job, not drift.
     */
    anchorSectionsOnLoad() {
        if (typeof ResizeObserver === 'undefined') {
            return;
        }

        this.heightObserver = new ResizeObserver((entries) => {
            // A smooth navigation under way keeps itself on course instead: a section at
            // or above its target changing height moves the target (or the anchor in it).
            if (this.hold === 'scrolling') {
                const targetIndex = this.sections.indexOf(this.sectionMap.get(this.navigation.path));

                if (entries.some((entry) => this.sections.indexOf(entry.target) <= targetIndex)) {
                    this.reaimSmoothScroll();
                }

                return;
            }

            const active = this.sectionMap.get(this.activePath);
            const activeIndex = this.sections.indexOf(active);

            // No recorded position yet (the opening scroll has not run), or
            // nothing above the active section to push it around.
            if (!active || activeIndex <= 0 || this.lastSectionTop === null) {
                return;
            }

            if (! entries.some((entry) => this.sections.indexOf(entry.target) < activeIndex)) {
                return;
            }

            const drift = active.getBoundingClientRect().top - this.lastSectionTop;

            // Sub-pixel movement is layout noise, not a moved reading position.
            if (Math.abs(drift) < 1) {
                return;
            }

            // At once: on a page with `scroll-behavior: smooth` an animated correction
            // would go on scrolling the page after it was recorded as done.
            window.scrollBy({ top: drift, behavior: 'instant' });
            this.trackSectionTop();
        });

        this.sections.forEach((section) => this.heightObserver.observe(section));
    },
    destroy() {
        this.loadingObserver?.disconnect();
        this.heightObserver?.disconnect();
        this.visitorInput?.abort();
        this.releaseHold();
    },
    /**
     * Keep the section a navigation landed on active until the page is scrolled on — by
     * the visitor or by a script — rather than by the browser's scroll anchoring or this
     * component's drift corrections.
     *
     * Those say nothing about what the visitor reads, and judged by the screen of that
     * moment they mislead twice over: the jump lands a section right below the
     * placeholder of the one before, and a section above that has just grown has pushed
     * the active one down, uncorrected so far (the scroll frame runs before the
     * ResizeObserver in a browser frame). A scroll frame that took that for the reading
     * position would leave the drift correction nothing to correct.
     *
     * Where the navigation landed is the reading position the drift correction holds the
     * section at, and the hold ends with a scroll that moved the page while `element` —
     * the section, or the anchor inside it the navigation went to — kept its place in the
     * document (scrolledOn()).
     */
    holdLanded(element) {
        this.clearNavigation();
        this.hold = 'landed';
        this.heldElement = element;
        this.suspendScrollAnchoring(false);
        this.trackSectionTop();
    },
    /**
     * A smooth navigation is under way, to `navigation.element` in the section at
     * `navigation.path`. The browser fixes the end of a smooth scroll as it starts, and
     * cuts the scroll short at any other scroll of the page. So the component keeps it on
     * course itself while it runs: the browser's scroll anchoring is off
     * (suspendScrollAnchoring()), a target moving in the document aims the scroll anew
     * (reaimSmoothScroll()), and once the scroll has come to rest the navigation lands
     * (landHold()). Meanwhile the page names the section on screen, as on any scroll.
     *
     * @param {{ path: string, element: Element, scroll: function(string): void, delta: function(): number }} navigation
     *        `scroll(behavior)` scrolls to the element as the navigation did; `delta()`
     *        is how far the element is from where that puts it
     */
    holdWhileScrolling(navigation) {
        this.clearNavigation();
        this.hold = 'scrolling';
        this.heldElement = null;
        this.navigation = {
            ...navigation,
            offset: documentTop(navigation.element),
            aimedAt: performance.now(),
            frameOffset: documentTop(navigation.element),
            remaining: Math.abs(remainingScroll(navigation.delta())),
            reaimTimer: null,
        };
        this.lastFrameScrollY = window.scrollY;
        this.suspendScrollAnchoring(true);
        this.settleSmoothScroll();
    },
    /**
     * A frame of the smooth navigation's scroll. One that takes the page away from the
     * target while the target stays put is not that scroll: the visitor scrolls by a
     * route no input event reaches (a scroll chained on from an embedded map or video),
     * and the navigation is theirs to end.
     */
    followSmoothScroll() {
        const navigation = this.navigation;
        const offset = documentTop(navigation.element);
        const remaining = Math.abs(remainingScroll(navigation.delta()));

        if (Math.abs(offset - navigation.frameOffset) <= 1 && remaining > navigation.remaining + 1) {
            this.abandonNavigation();

            return;
        }

        navigation.frameOffset = offset;
        navigation.remaining = remaining;

        // Frames keep coming while the scroll is under way.
        this.settleSmoothScroll();
    },
    /**
     * Something at or above the target of the smooth navigation changed height while the
     * scroll is under way: the target moved, the end of the browser's smooth scroll did
     * not. Aim the scroll anew at where the target is now — scrolling by the drift
     * instead would cut the smooth scroll short. Each aim starts the scroll over from
     * rest, so the scroll is aimed anew at most every REAIM_INTERVAL_MS, the last time
     * once the target stopped moving; a pixel either way is layout noise.
     */
    reaimSmoothScroll() {
        const navigation = this.navigation;

        if (this.hold !== 'scrolling' || !navigation) {
            return;
        }

        if (Math.abs(documentTop(navigation.element) - navigation.offset) <= 1) {
            return;
        }

        // Not at rest while there is still aiming to do.
        this.settleSmoothScroll();

        const wait = navigation.aimedAt + REAIM_INTERVAL_MS - performance.now();

        if (wait > 0) {
            clearTimeout(navigation.reaimTimer);
            navigation.reaimTimer = setTimeout(() => this.reaimSmoothScroll(), wait);

            return;
        }

        navigation.scroll('smooth');
        navigation.offset = documentTop(navigation.element);
        navigation.aimedAt = performance.now();
    },
    /**
     * The smooth navigation's scroll has come to rest. Where it reached its target, the
     * target's section is the one being read, held there (holdLanded()). Where something
     * else took the page elsewhere first — the visitor by a route no input event reaches,
     * a script, a stall — the page goes on naming the section on screen.
     */
    landHold() {
        const navigation = this.navigation;

        if (this.hold !== 'scrolling' || !navigation) {
            return;
        }

        // Still moving: a stall held back the frames that would have said so.
        if (Math.abs(window.scrollY - this.lastFrameScrollY) >= 1) {
            this.settleSmoothScroll();

            return;
        }

        if (Math.abs(remainingScroll(navigation.delta())) > 1) {
            this.abandonNavigation();

            return;
        }

        if (this.activePath !== navigation.path) {
            this.activePath = navigation.path;
            this.prefetchAdjacent(this.activePath);
            this.updateDocumentTitle(this.titleForPath(this.activePath));
            this.settleHistory();
        }

        this.holdLanded(navigation.element);
    },
    releaseHold() {
        this.clearNavigation();
        this.hold = null;
        this.heldElement = null;
        this.suspendScrollAnchoring(false);
    },
    /**
     * The smooth navigation ends short of its target. The URL it pushed follows the
     * section on screen again, as on any scroll.
     */
    abandonNavigation() {
        this.releaseHold();
        this.settleHistory();
    },
    clearNavigation() {
        clearTimeout(this.navigation?.reaimTimer);
        this.navigation = null;
    },
    /**
     * The visitor's hand is on the page. It ends a smooth navigation still under way:
     * they take over from it. A landed hold ends only once the page actually scrolls
     * (scrolledOn()) — a tap or a key press that scrolls nothing leaves it as it is.
     */
    noteVisitorInput() {
        this.visitorInputAt = performance.now();

        if (this.hold === 'scrolling') {
            this.abandonNavigation();
        }
    },
    /**
     * The browser's own scroll anchoring adjusts the page while sections load — a section
     * between the target and the screen growing, such as a neighbour the navigation loads
     * as it sets off. In WebKit an adjustment before a smooth scroll's first step ends that
     * scroll on the spot. While the component's own smooth scroll is under way it keeps
     * that scroll on course itself (reaimSmoothScroll()), so anchoring is off for the page
     * meanwhile and back as the page had it once the scroll is over.
     */
    suspendScrollAnchoring(suspend) {
        const style = document.documentElement.style;

        if (suspend && this.overflowAnchorBefore === null) {
            this.overflowAnchorBefore = style.overflowAnchor;
            style.overflowAnchor = 'none';
        } else if (!suspend && this.overflowAnchorBefore !== null) {
            style.overflowAnchor = this.overflowAnchorBefore;
            this.overflowAnchorBefore = null;
        }
    },
    /**
     * Whether the page was scrolled on since the held element was last seen: it moved,
     * while the element kept its place in the document. When something above changes
     * height, the element moves within the document, and the scroll that goes with that —
     * the browser's scroll anchoring, a drift correction — is not anyone scrolling on.
     * Right after the visitor's own input, any scroll is theirs, whatever moved with it.
     */
    scrolledOn() {
        if (!this.heldElement || this.lastScrollY === null) {
            return false;
        }

        if (Math.abs(window.scrollY - this.lastScrollY) < 1) {
            return false;
        }

        if (performance.now() - this.visitorInputAt < VISITOR_INPUT_WINDOW_MS) {
            return true;
        }

        return Math.abs(documentTop(this.heldElement) - this.lastHeldOffset) < 1;
    },
    sectionNavigationContext(path) {
        return this.sectionNavigationContexts.get(path) ?? null;
    },
    currentNavigationContext() {
        return this.sectionNavigationContext(this.activePath);
    },
    showBreadcrumbs() {
        return this.activePath !== '/';
    },
    currentBreadcrumbItems() {
        return [];
    },
    currentSectionLabel() {
        const section = this.sectionMap.get(this.activePath);

        return section?.dataset.label || '';
    },
    currentIndicatorLabel() {
        return resolveIndicatorLabel(
            this.currentNavigationContext(),
            null,
            this.currentSectionLabel(),
        );
    },
    currentNavigationRootPath() {
        return resolveNavigationRootPath(this.currentNavigationContext(), this.activePath || '/');
    },
    currentNavigationPath() {
        return resolveNavigationCurrentPath(this.currentNavigationContext(), this.activePath || '/');
    },
    homePath() {
        return resolveNavigationHomePath(this.currentNavigationContext());
    },
    /** Extension hook: default header logo always visible. Apps override this
     *  for content-driven fades (e.g. while a `.hero-logo` is in view). */
    showLogo() {
        return true;
    },
    toggleMenu() {
        this.menuOpen = !this.menuOpen;
    },
    closeMenu() {
        this.menuOpen = false;
    },
    pathForLocation(pathname, hash = '') {
        if (pathname === '/') {
            return this.sectionPathFromHash(hash) || pathname;
        }

        return pathname;
    },
    sectionPathFromHash(hash) {
        const anchorId = anchorIdFromHash(hash);

        if (!anchorId) {
            return null;
        }

        return this.sectionAnchorPathMap.get(anchorId) ?? null;
    },
    sectionAnchorForPath(path) {
        return this.sectionAnchorMap.get(path) ?? null;
    },
    hrefForPath(path) {
        const anchor = this.sectionAnchorMap.get(path);

        return anchor ? `/#${anchor}` : path;
    },
    handlesSectionPath(path) {
        return this.sectionMap.has(path) && this.hrefForPath(path) === path;
    },
    titleForPath(path) {
        const section = this.sectionMap.get(path);

        return section?.dataset.title || document.title;
    },
    updateDocumentTitle(title) {
        if (!title) {
            return;
        }

        document.title = title;
    },
    prefetchAdjacent(path) {
        const index = this.sections.findIndex((s) => s.dataset.path === path);

        if (index === -1) {
            return;
        }

        [this.sections[index - 1], this.sections[index + 1]]
            .filter(Boolean)
            .forEach((section) => {
                void this.loadSection(section.dataset.path);
            });
    },
    /**
     * Load the section at `path` into its placeholder. A section already on its way is
     * waited for, not passed by: a navigation into it needs its content — a link to an
     * anchor in it found no anchor in the placeholder and stopped at the section's top.
     */
    loadSection(path) {
        const section = this.sectionMap.get(path);

        if (!section || section.dataset.loaded === 'true') {
            return Promise.resolve();
        }

        if (!this.sectionLoads.has(path)) {
            this.sectionLoads.set(path, this.fetchSection(path, section));
        }

        return this.sectionLoads.get(path);
    },
    async fetchSection(path, section) {
        section.dataset.loading = 'true';

        try {
            const url = `${this.contentEndpoint}?path=${encodeURIComponent(path)}&presentation=section`;
            const response = await fetch(url, {
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });

            if (!response.ok) {
                throw new Error(`Failed to load section ${path}`);
            }

            const html = await response.text();

            // A visitor tabbing down the page reaches the placeholder's link before the
            // section has arrived. Replacing the link drops that focus to <body>: the focus
            // ring vanishes, and the next Tab starts over wherever the browser keeps its
            // starting point. The section takes the focus over instead (below).
            const heldFocus = section.contains(document.activeElement);

            section.innerHTML = html;

            // Initialize Alpine (and Livewire components) inside the freshly injected HTML.
            if (window.Alpine) {
                window.Alpine.initTree(section);
            }

            const layoutPreset = response.headers.get('X-Fragment-Layout-Preset');
            if (layoutPreset) {
                layoutPreset.split(/\s+/).filter(Boolean).forEach(cls => section.classList.add(cls));
            }

            const navigation = parseJsonDataset(response.headers.get('X-Fragment-Navigation'), null);

            if (navigation) {
                section.dataset.navigation = JSON.stringify(navigation);
                this.sectionNavigationContexts.set(path, navigation);
            }

            section.dataset.loaded = 'true';

            if (heldFocus && !section.contains(document.activeElement)) {
                // Focusable for this once, so the next Tab goes on into the section.
                section.tabIndex = -1;
                section.addEventListener('blur', () => section.removeAttribute('tabindex'), { once: true });
                section.focus({ preventScroll: true });
            }

            // Extension hook for freshly injected section HTML (e.g. re-binding
            // third-party link handlers that only scan on page load).
            section.dispatchEvent(new CustomEvent('cms:section-loaded', {
                bubbles: true,
                detail: { path },
            }));

            this.updateViewportState();
        } catch (error) {
            console.error(error);
        } finally {
            this.sectionLoads.delete(path);
            delete section.dataset.loading;
        }
    },
    /**
     * Scroll to the section at `path` and make it the active one — at once for a jump, on
     * arrival for a smooth scroll (holdWhileScrolling()). Resolves false where a later
     * navigation set off while this one waited for its section: that one wins.
     */
    async goToSection(path, pushState = false, behavior = 'smooth', forceScroll = false) {
        const section = this.sectionMap.get(path);

        if (!section) {
            return false;
        }

        const navigation = ++this.navigations;

        await this.loadSection(path);

        if (navigation !== this.navigations) {
            return false;
        }

        // Where the section already is where the scroll would put it — the first one of a
        // page opened at its top — nothing scrolls: Chromium moves the starting point of
        // sequential focus navigation to whatever scrollIntoView() scrolled to, and the
        // visitor's first Tab skipped the header, its skip link and its menu. The
        // navigation still lands there and holds the section like any other.
        const landed = Math.abs(remainingScroll(sectionLandingDelta(section))) <= 1;
        const navigates = forceScroll || path !== this.activePath;
        const scrolls = navigates && !landed;
        const scroll = (scrollBehavior) => section.scrollIntoView({
            behavior: scrollBehavior,
            block: 'start',
        });

        if (scrolls) {
            scroll(behavior);
        }

        if (scrolls && scrollsSmoothly(behavior)) {
            this.holdWhileScrolling({
                path,
                element: section,
                scroll,
                delta: () => sectionLandingDelta(section),
            });
            this.prefetchAdjacent(path);
        } else {
            this.activePath = path;

            // Already the active one (the visitor scrolled into it while it loaded): nothing
            // to hold. A section the page opened on is held even where nothing scrolled:
            // without a held element, no scroll of the visitor ends the hold, and the page
            // kept naming the first section however far it was scrolled.
            if (navigates) {
                this.holdLanded(section);
            }

            this.prefetchAdjacent(this.activePath);
            this.updateDocumentTitle(this.titleForPath(this.activePath));
        }

        if (pushState) {
            this.pushHistory(path);
        }

        window.requestAnimationFrame(() => {
            this.updateViewportState();
        });

        return true;
    },
    async navigateToSection(path, pushState = true, behavior = 'smooth', hash = '') {
        this.closeMenu();

        if (path !== this.activePath && !(await this.goToSection(path, false, hash ? 'auto' : behavior))) {
            return;
        }

        const sectionAnchor = this.sectionAnchorForPath(path);
        const normalizedTargetHash = normalizedHash(hash);
        const isSectionAliasHash = sectionAnchor !== null && normalizedTargetHash === `#${sectionAnchor}`;

        await this.handleHashNavigation(isSectionAliasHash ? '' : hash, path, behavior);

        if (pushState) {
            this.pushHistory(path, hash);
        }
    },
    shouldHandleLink(link, event) {
        if (!link || event.defaultPrevented) {
            return false;
        }

        if (link.hasAttribute('download') || link.dataset.noLazy !== undefined) {
            return false;
        }

        if (link.target && link.target !== '_self') {
            return false;
        }

        return isUnmodifiedPrimaryClick(event);
    },
    async handleLinkClick(event) {
        const link = event.target.closest('a[href]');

        // Bare "#" links (e.g. the spam-protected contact links) are handled by
        // their own scripts — never treat them as navigation, and suppress the
        // default jump to the document top.
        if (link?.getAttribute('href') === '#') {
            event.preventDefault();

            return;
        }

        if (!this.shouldHandleLink(link, event)) {
            return;
        }

        const url = new URL(link.href, window.location.origin);

        if (url.origin !== window.location.origin) {
            return;
        }

        event.preventDefault();

        const handled = await this.tryLazyNavigate(url);

        if (!handled) {
            window.location.assign(url.href);
        }
    },
    async tryLazyNavigate(url) {
        const hash = url.hash || '';
        const aliasedSectionPath = this.sectionPathFromHash(hash);

        if (
            aliasedSectionPath !== null
            && (url.pathname === '/' || url.pathname === window.location.pathname)
        ) {
            await this.navigateToSection(aliasedSectionPath, true, 'smooth', hash);

            return true;
        }

        if (this.handlesSectionPath(url.pathname)) {
            await this.navigateToSection(url.pathname, true, 'smooth', hash);

            return true;
        }

        return false;
    },
    trackSectionTop() {
        const section = this.sectionMap.get(this.activePath);

        if (section) {
            this.lastSectionTop = section.getBoundingClientRect().top;
        }

        this.trackScrollPosition();
    },
    /** Where the page and the held element in it were last seen, for scrolledOn(). */
    trackScrollPosition() {
        this.lastScrollY = window.scrollY;
        this.lastHeldOffset = this.heldElement ? documentTop(this.heldElement) : null;
    },
    /** Extension hook: core resize handling is the rAF'd drift correction only.
     *  Overrides that cache viewport geometry reset their caches here, then
     *  MUST call `this.resizeFrame()` to keep the drift correction alive. */
    onResize() {
        this.resizeFrame();
    },
    handleResizeFrame() {
        const section = this.sectionMap.get(this.activePath);

        if (this.hold === 'scrolling') {
            this.reaimSmoothScroll();
        } else if (section && this.lastSectionTop !== null) {
            const drift = section.getBoundingClientRect().top - this.lastSectionTop;

            if (Math.abs(drift) > 1) {
                window.scrollBy({ top: drift, behavior: 'instant' });
            }

            this.trackSectionTop();
        }

        this.updateViewportState();
    },
    onScroll() {
        this.scrollFrame();
    },
    handleScrollFrame() {
        if (this.hold === 'landed') {
            if (this.scrolledOn()) {
                this.releaseHold();
            } else {
                // The page moved with the held element, not on from it: go on from here.
                this.trackScrollPosition();
            }
        } else if (this.hold === 'scrolling') {
            this.followSmoothScroll();
        }

        this.lastFrameScrollY = window.scrollY;

        // A landed navigation holds its section; otherwise the page names the one read.
        if (this.hold !== 'landed') {
            this.determineActivePath();
        }

        this.updateViewportState();

        // The reading position the drift correction holds: where a navigation landed,
        // or wherever the page has got to.
        if (this.hold !== 'landed') {
            this.trackSectionTop();
        }
    },
    /**
     * Extension hook: recompute everything derived from the current viewport
     * position. The core computes nothing here — it only guarantees the call
     * sites: init(), after loadSection() injection, in the goToSection() rAF,
     * every scroll frame and every resize frame. Apps layer their visual
     * behavior (scroll hints, hero fades, …) on top via override factories.
     */
    updateViewportState() {},
    adjacentSection(direction) {
        const index = this.sections.findIndex((section) => section.dataset.path === this.activePath);

        if (index === -1) {
            return null;
        }

        return this.sections[direction === 'up' ? index - 1 : index + 1] ?? null;
    },
    /**
     * Where on the screen the visitor reads (px from the top): halfway down. Through the
     * first and the last half screen of scrolling it moves on to the top and the bottom
     * edge, so that a first or last section shorter than half a screen is read too — at
     * the very top and at the very end of the page. A page with less than half a screen
     * to scroll moves the line across the whole screen on the way.
     */
    readingLine() {
        const halfScreen = window.innerHeight / 2;
        const scrollRange = document.documentElement.scrollHeight - window.innerHeight;

        if (scrollRange < halfScreen) {
            return scrollRange > 0 ? window.scrollY / scrollRange * window.innerHeight : halfScreen;
        }

        const scrollToEnd = scrollRange - window.scrollY;

        return Math.min(window.scrollY, halfScreen) + Math.max(0, halfScreen - scrollToEnd);
    },
    /**
     * The section being read is the one covering the reading line — or, where the line
     * falls between sections (a gap, the header, the footer), the one nearest to it.
     *
     * Covering, not the nearest centre: a section taller than the screen stays active as
     * long as the visitor reads it. Measured by its centre it lost to a small neighbour
     * long before its end — to the placeholder above it, right after a deep link to it.
     * Sections one screen tall, as the package shell renders them, switch where they did
     * by either measure: halfway between them.
     */
    determineActivePath() {
        const readingLine = this.readingLine();
        let nextActivePath = this.activePath;
        let bestDistance = Number.POSITIVE_INFINITY;

        this.sections.forEach((section) => {
            const rect = section.getBoundingClientRect();

            // Not rendered (display: none): there is nothing of it to read.
            if (rect.width === 0 && rect.height === 0) {
                return;
            }

            const distance = Math.max(rect.top - readingLine, readingLine - rect.bottom, 0);

            if (distance < bestDistance) {
                bestDistance = distance;
                nextActivePath = section.dataset.path || nextActivePath;
            }
        });

        if (nextActivePath !== this.activePath) {
            this.activePath = nextActivePath;
            this.prefetchAdjacent(this.activePath);
            this.updateDocumentTitle(this.titleForPath(this.activePath));

            // Defer the history update until scrolling settles (HISTORY_SETTLE_MS).
            this.settleHistory();
        }
    },
    async handlePopstate() {
        // History traversal between hash URLs fires popstate AND hashchange —
        // handle the burst once (the timeout clears after both listeners ran).
        if (this.popstateHandled) {
            return;
        }

        this.popstateHandled = true;
        setTimeout(() => {
            this.popstateHandled = false;
        }, 0);

        this.closeMenu();

        const path = window.location.pathname || '/';
        const hash = window.location.hash || '';
        const aliasedSectionPath = this.sectionPathFromHash(hash);

        if (path === '/' && aliasedSectionPath !== null) {
            await this.goToSection(aliasedSectionPath, false, 'auto', true);

            return;
        }

        if (!this.handlesSectionPath(path)) {
            return;
        }

        await this.goToSection(path, false, 'auto', true);
        await this.handleHashNavigation(hash, path, 'auto');
    },
    pushHistory(path, hash = '') {
        window.history.pushState({ path, hash }, '', this.historyUrl(path, hash));
    },
    replaceHistory(path, hash = '') {
        window.history.replaceState({ path, hash }, '', this.historyUrl(path, hash));
    },
    historyUrl(path, hash = '') {
        const sectionAnchor = this.sectionAnchorForPath(path);
        const currentHash = normalizedHash(hash);

        if (sectionAnchor !== null && (!currentHash || currentHash === `#${sectionAnchor}`)) {
            return this.hrefForPath(path);
        }

        return `${path}${currentHash}`;
    },
    sectionTargetElement(path, hash) {
        const anchorId = anchorIdFromHash(hash);
        const section = this.sectionMap.get(path);

        if (!anchorId || !section) {
            return null;
        }

        return section.querySelector(`#${selectorEscape(anchorId)}`);
    },
    async handleHashNavigation(hash, path, behavior = 'smooth') {
        const currentHash = normalizedHash(hash);

        if (!currentHash || !this.sectionMap.has(path)) {
            return false;
        }

        await this.loadSection(path);

        const target = this.sectionTargetElement(path, currentHash);

        if (!target) {
            return false;
        }

        scrollWindowTo(target, behavior);

        if (scrollsSmoothly(behavior)) {
            this.holdWhileScrolling({
                path,
                element: target,
                scroll: (scrollBehavior) => scrollWindowTo(target, scrollBehavior),
                delta: () => target.getBoundingClientRect().top - HEADER_OFFSET,
            });
        } else {
            this.holdLanded(target);
        }

        return true;
    },
});
