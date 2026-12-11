/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * The places map (directory-map D7, ADR-0038). `/places` is the component (ADR-0028 d.6): the
 * server renders the full answer for any URL, so every change here requests exactly the URL the
 * JS-free form or link would have navigated to, swaps the response's <main> and writes the
 * response's own `data-places-url` (the surviving query) to the address bar.
 *
 * - The map and the status line live outside <main>, so Leaflet's instance survives every swap.
 *   Pins are drawn from the cards' own coordinates — one pin per card, nothing else.
 * - **Programmatic moves never fetch.** `quiet` is set before every `fitBounds`/`panTo` and cleared
 *   by the `moveend` it causes; only a visitor's pan or zoom schedules a request (400 ms trailing,
 *   a newer one aborts the one in flight). A selection must never change the list under a swipe.
 * - A viewport change `replaceState`s (Back leaves /places); a kind change or a pager click
 *   `pushState`s. A 429 stays and says so; anything else navigates (ADR-0028 d.5).
 * - Pins are `L.divIcon`s, never Leaflet's default image icon: its image URLs are resolved from the
 *   stylesheet's location and 404 under AssetMapper. Tiles come from our own `/tiles/` cache, never
 *   from the tile server directly (no visitor data to a third party, ADR-0038).
 * - Nothing listens to keystrokes. If Leaflet fails to load, the map stays hidden and the page is
 *   the JS-free list.
 */
const DEBOUNCE_MS = 400;
const NARROW = '(max-width: 40rem)';
const TILES = '/tiles/{z}/{x}/{y}.png';
const ATTRIBUTION = '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors';

export default class extends Controller {
    static targets = ['status', 'map'];
    static values = { default: Object };

    async connect() {
        // Marks the entry this page was loaded into as ours, so Back to it re-renders it.
        history.replaceState({ places: true }, '');
        this.shown = this.searchOf(location.href);
        this.pins = new Map();
        this.quiet = false;

        let L;
        try {
            const [leaflet] = await Promise.all([import('leaflet'), import('leaflet/dist/leaflet.min.css')]);
            L = leaflet.default ?? leaflet;
        } catch {
            return; // The map stays hidden: the list is the page.
        }
        if (!this.element.isConnected) {
            return;
        }

        this.L = L;
        this.mapTarget.hidden = false;
        const world = L.latLngBounds([-90, -180], [90, 180]);
        this.map = L.map(this.mapTarget, { maxBounds: world, maxBoundsViscosity: 1, maxZoom: 19 });
        L.tileLayer(TILES, { noWrap: true, bounds: world, maxZoom: 19, attribution: ATTRIBUTION }).addTo(this.map);
        this.map.on('moveend', () => this.moved());

        this.drawPins();
        this.initialView();
    }

    disconnect() {
        clearTimeout(this.timer);
        this.request?.abort();
        this.observer?.disconnect();
        this.map?.remove();
        this.map = null;
    }

    /** The first view: the URL's viewport, else the page's pins, else the default centre. */
    initialView() {
        // The server's canonical URL, not the address bar: a dropped or clamped bbox must not move
        // the map somewhere the list is not.
        const bbox = new URL(this.main()?.dataset.placesUrl ?? location.href, location.href).searchParams.get('bbox');
        const parts = (bbox ?? '').split(',').map(Number);
        if (4 === parts.length && parts.every(Number.isFinite)) {
            const [west, south, east, north] = parts;
            this.move(() => this.map.fitBounds([[south, west], [north, east]]));
        } else if (this.pins.size > 0) {
            this.move(() => this.map.fitBounds(this.L.featureGroup([...this.pins.values()]).getBounds(), { maxZoom: 14 }));
        } else {
            const { lat, lng, zoom } = this.defaultValue;
            this.move(() => this.map.setView([lat, lng], zoom));
        }
    }

    /**
     * A programmatic move: `quiet` swallows the one `moveend` it causes. Leaflet fires `moveend` for
     * every `setView`/`fitBounds`/`panTo`, a no-op pan included, so the flag cannot stick.
     */
    move(action) {
        this.quiet = true;
        action();
    }

    moved() {
        if (this.quiet) {
            this.quiet = false;

            return;
        }

        this.supersede();
        this.timer = setTimeout(() => this.update(this.urlOf(this.form(), true), 'viewport'), DEBOUNCE_MS);
    }

    /** One pin per card on the current page, redrawn after every swap. */
    drawPins() {
        if (!this.map) {
            return;
        }

        this.pins.forEach((pin) => pin.remove());
        this.pins.clear();
        for (const card of this.element.querySelectorAll('li.place-card[data-lat][data-lng]')) {
            const lat = Number.parseFloat(card.dataset.lat);
            const lng = Number.parseFloat(card.dataset.lng);
            if (!Number.isFinite(lat) || !Number.isFinite(lng)) {
                continue;
            }

            const pin = this.L.marker([lat, lng], {
                icon: this.L.divIcon({ className: 'place-pin', iconSize: [18, 18] }),
                keyboard: true,
                title: card.querySelector('h2')?.textContent.trim() ?? '',
            });
            pin.on('click', () => this.choose(card.dataset.placeId, true));
            pin.addTo(this.map);
            this.pins.set(card.dataset.placeId, pin);
            card.querySelector('button[data-action~="places-map#select"]')?.removeAttribute('hidden');
        }

        this.observe();
    }

    /** "Show on map" on a card. */
    select(event) {
        const card = event.target.closest('li.place-card');
        if (card) {
            this.choose(card.dataset.placeId, false);
        }
    }

    /** Marks one card and its pin selected and pans to it — without a request. */
    choose(id, fromPin) {
        const pin = this.pins.get(id);
        const card = document.getElementById(`place-card-${id}`);
        if (!pin || !card) {
            return;
        }

        for (const other of this.element.querySelectorAll('li.place-card[aria-current]')) {
            other.removeAttribute('aria-current');
        }
        this.pins.forEach((other) => other.getElement()?.removeAttribute('aria-current'));
        card.setAttribute('aria-current', 'true');
        pin.getElement()?.setAttribute('aria-current', 'true');

        this.move(() => this.map.panTo(pin.getLatLng()));
        if (fromPin) {
            // Instant, not smooth: a smooth scroll passes other cards through the strip's observer.
            card.scrollIntoView({ block: 'nearest', inline: 'center' });
        }
    }

    /** On a narrow screen the cards are a swipeable strip: the card snapped to the centre is selected. */
    observe() {
        this.observer?.disconnect();
        this.observer = null;
        const strip = this.element.querySelector('ol.places-cards');
        if (!strip || !window.matchMedia(NARROW).matches || !('IntersectionObserver' in window)) {
            return;
        }

        // The first callback reports what is visible right after a render, which nobody chose: skip it,
        // or every swap would pan the map away from where the visitor just moved it.
        let first = true;
        this.observer = new IntersectionObserver((entries) => {
            if (first) {
                first = false;

                return;
            }
            const seen = entries.find((entry) => entry.isIntersecting);
            if (seen && seen.target.getAttribute('aria-current') !== 'true') {
                this.choose(seen.target.dataset.placeId, false);
            }
        }, { root: strip, threshold: 0.6 });
        strip.querySelectorAll('li.place-card').forEach((card) => this.observer.observe(card));
    }

    form() {
        return this.element.querySelector('main.places-index form.places-filter');
    }

    /** The kind form's URL — with the map's viewport when the map moved, never a page. */
    urlOf(form, viewport) {
        const url = new URL(form.action);
        const data = new FormData(form);
        data.delete('page');
        if (viewport) {
            // Fixed-point, never toBBoxString(): JS prints |x| < 1e-6 as `5e-7`, which the server's
            // grammar refuses, dropping the whole bbox.
            const b = this.map.getBounds();
            data.set('bbox', [b.getWest(), b.getSouth(), b.getEast(), b.getNorth()].map((n) => n.toFixed(6)).join(','));
        }
        url.search = new URLSearchParams(data).toString();

        return url.href;
    }

    /** The kind <select> committed a value: update now (it is one click, not typing). */
    change(event) {
        if (event.target.form?.matches('form.places-filter')) {
            this.update(this.urlOf(event.target.form, false), 'push');
        }
    }

    /** "Show". */
    submit(event) {
        if (!event.target.matches('form.places-filter')) {
            return;
        }

        event.preventDefault();
        this.update(this.urlOf(event.target, false), 'push');
    }

    /** A plain left click on a /places link inside <main> (pager, "Show all places"): update in place. */
    follow(event) {
        const link = event.target instanceof Element ? event.target.closest('main.places-index a[href]') : null;
        if (null === link || event.defaultPrevented || 0 !== event.button
            || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
            return;
        }

        const url = new URL(link.href);
        if (url.origin !== location.origin || '/places' !== url.pathname || '' !== url.hash) {
            return;
        }

        event.preventDefault();
        this.update(url.href, 'push');
    }

    /** Back/Forward to an entry this controller wrote, showing another list. */
    restore(event) {
        if (!event.state?.places || this.searchOf(location.href) === this.shown) {
            return;
        }

        this.update(location.href, 'history');
    }

    searchOf(href) {
        const url = new URL(href);
        url.hash = '';

        return url.href;
    }

    supersede() {
        clearTimeout(this.timer);
        this.request?.abort();
    }

    main() {
        return this.element.querySelector('main.places-index');
    }

    /** @param {'viewport'|'push'|'history'} cause */
    async update(url, cause) {
        this.supersede();
        const request = new AbortController();
        this.request = request;
        this.main()?.setAttribute('aria-busy', 'true');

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
            this.main()?.removeAttribute('aria-busy');
            const seconds = Math.max(1, Number.parseInt(response.headers.get('Retry-After') ?? '', 10) || 1);
            this.statusTarget.textContent = `Too many requests. Try again in ${seconds} seconds.`;

            return;
        }

        const next = page?.querySelector('main.places-index');
        if (!next) {
            // Back/Forward already moved the address bar to `url`: replace, or Forward is lost.
            'history' === cause ? location.replace(url) : location.assign(url);

            return;
        }

        // Swapping <main> re-creates its controls: focus goes back to the one with the same id (the kind
        // <select>), or to the heading after a link; a viewport change leaves focus where it is.
        const focused = this.main()?.contains(document.activeElement) ? document.activeElement.id : '';
        this.main().replaceWith(next);
        document.title = page.title;
        if ('viewport' === cause) {
            history.replaceState({ places: true }, '', next.dataset.placesUrl);
        } else if ('push' === cause) {
            history.pushState({ places: true }, '', next.dataset.placesUrl);
        }
        this.shown = this.searchOf(location.href);
        this.statusTarget.textContent = (next.querySelector('.places-count, .places-empty')?.textContent ?? '').replace(/\s+/g, ' ').trim();

        this.drawPins();
        // The map follows the list only when the list was not chosen by the map: a history entry
        // with a viewport moves it there; a viewport change already is the map's position.
        if ('history' === cause && this.map && new URL(next.dataset.placesUrl, location.href).searchParams.has('bbox')) {
            this.initialView();
        }
        const refocus = ('' !== focused ? document.getElementById(focused) : null)
            ?? ('viewport' === cause ? null : document.getElementById('places-heading'));
        refocus?.focus({ preventScroll: true });
    }
}
