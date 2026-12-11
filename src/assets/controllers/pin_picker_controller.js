/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * The pin picker (directory-pin-picker, ADR-0038 amendment). **The map suggests; the form decides.**
 * A click on the map, or a drag of the pin, types two numbers into the two coordinate inputs —
 * exactly as a person would — and nothing else: no request but tiles, no submit. The form POST stays
 * the only write path and the server's VO (`GeoPoint`, or Listing's `Location`) the only parser.
 *
 * Contract (generic — nothing here names a place, a route or a field name):
 *   <… data-controller="pin-picker" data-pin-picker-default-value='{"lat":…,"lng":…,"zoom":…}'>
 *     <input data-pin-picker-target="latitude" data-action="change->pin-picker#sync">
 *     <input data-pin-picker-target="longitude" data-action="change->pin-picker#sync">
 *     <div data-pin-picker-target="map" hidden> … <div class="pin-picker-map"></div></div>
 *
 * - **Writes are `toFixed(6)` of a `wrap()`ped point**, never `String()`: JS prints |x| < 1e-6 as
 *   `5e-7`, which `GeoPoint` refuses. `wrap()` keeps the longitude in [-180, 180].
 * - **Inputs are read on `change` only** (blur, Enter, spinner) — never per keystroke.
 * - **A map write is announced as a bubbling `change` on each input** (listing-location, ADR-0039
 *   D8), exactly what the browser fires when a person types and tabs away — so a form framework
 *   around the inputs (the listing form's Live Component) sees the value; a write by `.value =`
 *   fires nothing, and the next morph would put the stale model value back over the pin. `sync`
 *   ignores the picker's own announcement (the `writing` flag), so a click still never pans. On the
 *   place form (no Live) nothing observable changes.
 * - **"Valid pair" is `GeoPoint::parse()`'s grammar and ranges, copied for display** — it decides
 *   only whether a pin is drawn. Change both together; `PinPickerScanTest` pins them.
 * - Tiles, attribution, map options and the `divIcon` are copied from its twin,
 *   `places_map_controller.js`. ponytail: copied, not shared — extract a module when a third map
 *   controller appears (a shared module is a third compiled asset to guard, ADR-0027 d.7).
 * - ponytail: no gesture-handling plugin — one-finger drag pans the map; add one if owners report
 *   being trapped on mobile.
 * - If Leaflet fails to load, the map stays hidden and the form is the JS-free form.
 * - `keyboard: false` on the map: Leaflet's keys only pan, so a focusable map is a dead tab stop —
 *   the two inputs (before it) are the keyboard path.
 */
const TILES = '/tiles/{z}/{x}/{y}.png';
const ATTRIBUTION = '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors';
const PIN_ZOOM = 15;
const DECIMAL = /^-?[0-9]{1,3}(?:\.[0-9]+)?$/;
const MAX_INPUT_LENGTH = 32;

export default class extends Controller {
    static targets = ['latitude', 'longitude', 'map'];
    static values = { default: Object };

    async connect() {
        let L;
        try {
            const [leaflet] = await Promise.all([import('leaflet'), import('leaflet/dist/leaflet.min.css')]);
            L = leaflet.default ?? leaflet;
        } catch {
            return; // The map stays hidden: the two inputs are the form.
        }
        if (!this.element.isConnected) {
            return;
        }

        this.L = L;
        this.mapTarget.hidden = false;
        const world = L.latLngBounds([-90, -180], [90, 180]);
        this.map = L.map(this.mapTarget.querySelector('.pin-picker-map'), { maxBounds: world, maxBoundsViscosity: 1, maxZoom: 19, keyboard: false });
        L.tileLayer(TILES, { noWrap: true, bounds: world, maxZoom: 19, attribution: ATTRIBUTION }).addTo(this.map);
        this.map.on('click', (event) => this.setPin(event.latlng));

        const point = this.typedPoint();
        if (point) {
            this.map.setView(point, PIN_ZOOM);
            this.placePin(point);
        } else {
            const { lat, lng, zoom } = this.defaultValue;
            this.map.setView([lat, lng], zoom);
        }
    }

    disconnect() {
        this.map?.remove();
        this.map = null;
        this.pin = null;
    }

    /** A click or a drag: the pin goes there and both inputs get its fixed-point coordinates. No pan. */
    setPin(latlng) {
        const point = latlng.wrap();
        this.placePin(point);
        this.latitudeTarget.value = point.lat.toFixed(6);
        this.longitudeTarget.value = point.lng.toFixed(6);

        this.writing = true;
        try {
            for (const target of [this.latitudeTarget, this.longitudeTarget]) {
                target.dispatchEvent(new Event('change', { bubbles: true }));
            }
        } finally {
            this.writing = false;
        }
    }

    /** An input committed a value: a valid pair moves the pin and pans (zoom kept); else no pin. */
    sync() {
        if (this.writing) {
            return; // Our own announcement from `setPin`: the pin is already there, and no pan.
        }
        if (!this.map) {
            return;
        }

        const point = this.typedPoint();
        if (point) {
            this.placePin(point);
            this.map.panTo(point);
        } else {
            this.pin?.remove();
            this.pin = null;
        }
    }

    placePin(point) {
        if (this.pin) {
            this.pin.setLatLng(point);

            return;
        }

        this.pin = this.L.marker(point, {
            icon: this.L.divIcon({ className: 'place-pin', iconSize: [18, 18] }),
            draggable: true,
            keyboard: false,
        });
        this.pin.on('dragend', () => this.setPin(this.pin.getLatLng()));
        this.pin.addTo(this.map);
    }

    /** The inputs as a point, when both are a valid pair by `GeoPoint`'s rule; else null. */
    typedPoint() {
        const lat = this.coordinate(this.latitudeTarget.value, 90);
        const lng = this.coordinate(this.longitudeTarget.value, 180);

        return null === lat || null === lng ? null : this.L.latLng(lat, lng);
    }

    coordinate(raw, bound) {
        const trimmed = raw.replace(/^ +| +$/g, '');
        if (trimmed.length > MAX_INPUT_LENGTH || !DECIMAL.test(trimmed)) {
            return null;
        }
        const value = Number.parseFloat(trimmed);

        return value < -bound || value > bound ? null : value;
    }
}
