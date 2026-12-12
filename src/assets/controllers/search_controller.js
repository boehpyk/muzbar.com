/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * The search page, enhanced by re-requesting itself (search-ui, ADR-0028).
 *
 * The whole state of a search is its URL, and the server already renders the full answer for any
 * URL. So an applied change requests exactly the URL the JS-free form or link would have navigated
 * to, swaps the response's `<main>` into the page and pushes the response's own `data-search-url`
 * (the surviving query, never what was typed). One route, one handler, one limiter token: the
 * server cannot tell the two paths apart and must never be taught to.
 *
 * Request policy (the client half of ADR-0026's rate contract): checkbox/select/number changes are
 * debounced; the text box and the two near coordinates search on submit only; nothing ever listens
 * to keystrokes; a newer change aborts the request in flight, whose response is then never applied.
 *
 * "Use my location" (search-near, ADR-0040): one position per click, **snapped to the listings'
 * 0.05° grid before it is written** — the precise fix never leaves the browser, so it never reaches
 * the URL, a log or an alert. Nothing is stored; the request is the ordinary `update()`.
 *
 * Failure (the overlay's rule, ADR-0015 — a click never does nothing): a 429 stays and says so,
 * because navigating would be a 429 too and lose the visitor's selection; anything else navigates
 * to the same URL, so the visitor sees what the JS-free path shows.
 */
const DEBOUNCE_MS = 400;
/** `Near::GRID_DEGREES` — the server snaps again; this one is privacy. */
const GRID_DEGREES = 0.05;
/** Fields that search on submit only: a lone coordinate would drop the near filter and fetch for nothing. */
const SUBMIT_ONLY = ['search-q', 'search-near-lat', 'search-near-lng'];

export default class extends Controller {
    static targets = ['status', 'locate'];

    /** Marks the entry this page was loaded into as ours, so Back to it re-renders it (D5). */
    connect() {
        history.replaceState({ search: true }, '');
        this.shown = this.searchOf(location.href);
    }

    /** A URL without its hash: what decides which page <main> shows. */
    searchOf(href) {
        const url = new URL(href);
        url.hash = '';

        return url.href;
    }

    /** Stimulus calls this for the first page and for every swapped-in <main>: no post-swap code needed. */
    locateTargetConnected(button) {
        button.hidden = !('geolocation' in navigator);
    }

    disconnect() {
        clearTimeout(this.timer);
        this.request?.abort();
    }

    /** A checkbox, select or number field committed a value: update after a quiet 400 ms. */
    change(event) {
        const form = event.target.form;
        // The text box and the coordinates search on submit only (Enter, "Apply filters"), never when they lose focus.
        if (!form?.matches('form.search-facets') || SUBMIT_ONLY.includes(event.target.id)) {
            return;
        }

        this.supersede();
        this.timer = setTimeout(() => this.update(this.urlOf(form), 'form'), DEBOUNCE_MS);
    }

    /** Enter in a field or "Apply filters": update now. */
    submit(event) {
        if (!event.target.matches('form.search-facets')) {
            return;
        }

        event.preventDefault();
        this.update(this.urlOf(event.target), 'form');
    }

    /** "Use my location": one position, snapped, written into both inputs, then the ordinary update. */
    locate(event) {
        const form = event.target.form;
        this.statusTarget.textContent = 'Finding your location…';
        navigator.geolocation.getCurrentPosition(
            (position) => {
                form.querySelector('#search-near-lat').value = this.snapped(position.coords.latitude);
                form.querySelector('#search-near-lng').value = this.snapped(position.coords.longitude);
                this.update(this.urlOf(form), 'form');
            },
            () => {
                this.statusTarget.textContent = 'Your location is not available. Enter coordinates instead.';
            },
            { enableHighAccuracy: false, maximumAge: 600000, timeout: 10000 },
        );
    }

    /**
     * The grid point, as `Near` prints it. `(-0).toFixed(2)` is "0.00". At an exact negative half
     * cell `Math.round` goes up where PHP's `round()` goes away from zero — both are grid points and
     * the server re-snaps, so leave it (AC-15 names `Math.round`).
     */
    snapped(degrees) {
        return (Math.round(degrees / GRID_DEGREES) * GRID_DEGREES).toFixed(2);
    }

    /** A plain left click on a /browse link inside <main>: update in place (the overlay's guard list). */
    follow(event) {
        const link = event.target instanceof Element ? event.target.closest('main.search-browse a[href]') : null;
        if (null === link || event.defaultPrevented || 0 !== event.button
            || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
            return;
        }

        const url = new URL(link.href);
        // A hash link ("Skip to results") is the browser's; so is anything that is not this page.
        if (url.origin !== location.origin || '/browse' !== url.pathname || '' !== url.hash) {
            return;
        }

        event.preventDefault();
        this.update(url.href, 'link');
    }

    /**
     * Back/Forward to an entry this controller wrote, showing another search. Any other entry is the
     * browser's — including Back out of "Skip to results": that lands on our entry, but only the hash
     * differs from what <main> already shows, so a request would re-render the same page (AC-17).
     */
    restore(event) {
        if (!event.state?.search || this.searchOf(location.href) === this.shown) {
            return;
        }

        this.update(location.href, 'history');
    }

    urlOf(form) {
        const url = new URL(form.action);
        url.search = new URLSearchParams(new FormData(form)).toString();

        return url.href;
    }

    /** Cancels a pending debounce and the request in flight: their answer is already stale. */
    supersede() {
        clearTimeout(this.timer);
        this.request?.abort();
        this.main()?.setAttribute('aria-busy', 'true');
    }

    main() {
        return this.element.querySelector('main.search-browse');
    }

    /** @param {'form'|'link'|'history'} cause */
    async update(url, cause) {
        this.supersede();
        const request = new AbortController();
        this.request = request;
        const typedFrom = this.fieldValues();

        let response = null;
        let page = null;
        try {
            response = await fetch(url, {
                credentials: 'same-origin',
                headers: { Accept: 'text/html' },
                signal: request.signal,
            });
            if (200 === response.status) {
                page = new DOMParser().parseFromString(await response.text(), 'text/html');
            }
        } catch (error) {
            if ('AbortError' === error.name) {
                return;
            }
        }

        if (request.signal.aborted) {
            return;
        }

        if (429 === response?.status) {
            this.main().removeAttribute('aria-busy');
            const seconds = Math.max(1, Number.parseInt(response.headers.get('Retry-After') ?? '', 10) || 1);
            this.statusTarget.textContent = `Too many searches from this address. Try again in ${seconds} seconds.`;

            return;
        }

        const next = page?.querySelector('main.search-browse');
        if (!next) {
            // Back/Forward already moved the address bar to `url`: replace, or Forward is lost.
            'history' === cause ? location.replace(url) : location.assign(url);

            return;
        }

        const focused = this.focused();
        this.main().replaceWith(next);
        document.title = page.title;
        if ('history' !== cause) {
            history.pushState({ search: true }, '', next.dataset.searchUrl);
        }
        this.shown = this.searchOf(location.href);
        this.announce(next);

        if ('form' === cause) {
            this.refocus(focused, typedFrom);
        } else {
            this.heading()?.focus({ preventScroll: true });
            if ('link' === cause) {
                next.scrollIntoView({ block: 'start' });
            }
        }
    }

    heading() {
        return document.getElementById('search-heading');
    }

    /** The values of the fields a visitor can type into, keyed by id, when the request started. */
    fieldValues() {
        const fields = this.main()?.querySelectorAll('input[type="search"], input[type="number"], #search-near-lat, #search-near-lng') ?? [];

        return new Map([...fields].map((field) => [field.id, field.value]));
    }

    /** The control inside <main> that has focus, as it is right before the swap. */
    focused() {
        const element = document.activeElement;
        if (!element || !this.main()?.contains(element)) {
            return null;
        }

        // An id-less control ("Apply filters") cannot be found again: `id: null` sends focus to the heading.
        return { id: element.id || null, value: element.value, start: element.selectionStart ?? null, end: element.selectionEnd ?? null };
    }

    /**
     * Swapping <main> re-creates every control, so focus goes back to the control with the same id
     * (ids are built from meaning, AC-5) — or to the heading when that control left with its facet.
     * Text typed while the request was in flight is carried over, caret and all.
     */
    refocus(focused, typedFrom) {
        if (null === focused) {
            return;
        }

        const target = null === focused.id ? null : document.getElementById(focused.id);
        if (null === target) {
            this.heading()?.focus({ preventScroll: true });

            return;
        }

        if (typedFrom.has(focused.id) && typedFrom.get(focused.id) !== focused.value) {
            target.value = focused.value;
            if (null !== focused.start) {
                target.setSelectionRange(focused.start, focused.end);
            }
        }
        target.focus({ preventScroll: true });
    }

    /** The status line sits outside <main>, so it survives the swap and screen readers hear it change. */
    announce(main) {
        this.statusTarget.textContent = [main.querySelector('.search-total'), main.querySelector('.search-similar')]
            .filter((element) => null !== element)
            .map((element) => element.textContent.trim())
            .join('. ');
    }
}
