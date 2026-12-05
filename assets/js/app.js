/* Elaka front-end helpers: geolocation, maps, dynamic forms. Maps use Google Maps when a key is configured, otherwise Leaflet + OpenStreetMap. */
(function () {
    'use strict';

    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';

    /* ---------- light / dark mode ---------- */

    document.querySelectorAll('[data-theme-toggle]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const next = document.documentElement.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
            document.documentElement.setAttribute('data-theme', next);
            try { localStorage.setItem('theme', next); } catch (e) { /* private mode: choice lasts this page only */ }
        });
    });

    /* ---------- geolocation ---------- */

    function getPosition() {
        return new Promise((resolve, reject) => {
            if (!navigator.geolocation) {
                reject(new Error('Your browser does not support location access.'));
                return;
            }
            navigator.geolocation.getCurrentPosition(
                (pos) => resolve(pos.coords),
                (err) => reject(new Error(
                    err.code === 1 ? 'Location permission was denied. Allow it in your browser settings, or pick a place on the map.'
                        : err.code === 3 ? 'Getting your location timed out. Please try again.'
                            : 'Could not determine your location.')),
                { enableHighAccuracy: true, timeout: 15000, maximumAge: 60000 }
            );
        });
    }

    document.querySelectorAll('[data-locate]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const status = btn.parentElement.querySelector('[data-locate-status]') || document.querySelector('[data-locate-status]');
            const label = btn.textContent;
            btn.disabled = true;
            btn.textContent = 'Locating…';
            try {
                const c = await getPosition();
                const body = new URLSearchParams({ lat: c.latitude, lng: c.longitude, source: 'gps', csrf });
                const res = await fetch('set_location.php', {
                    method: 'POST', body, headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin',
                });
                const data = await res.json();
                if (!data.ok) throw new Error(data.error || 'Could not save location.');
                const target = btn.dataset.return;
                if (target) window.location.href = target; else window.location.reload();
            } catch (e) {
                if (status) status.textContent = e.message; else alert(e.message);
                btn.disabled = false;
                btn.textContent = label;
            }
        });
    });

    // Installer helper: fill lat/lng inputs from GPS.
    document.querySelectorAll('[data-fill-coords]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const [latSel, lngSel] = btn.dataset.fillCoords.split(',');
            try {
                const c = await getPosition();
                document.querySelector(latSel).value = c.latitude.toFixed(6);
                document.querySelector(lngSel).value = c.longitude.toFixed(6);
                document.querySelector(latSel).dispatchEvent(new Event('change', { bubbles: true }));
            } catch (e) { alert(e.message); }
        });
    });

    /* ---------- maps ---------- */

    function emojiIcon(emoji, cls) {
        return L.divIcon({ className: 'emoji-marker ' + (cls || ''), html: '<span>' + emoji + '</span>', iconSize: [32, 32], iconAnchor: [16, 16] });
    }

    function initMap(el) {
        if (typeof L === 'undefined') { el.textContent = 'Map unavailable (offline?)'; return; }
        const cfg = JSON.parse(el.dataset.map);
        const map = L.map(el, { scrollWheelZoom: false }).setView(cfg.center, cfg.zoom || 14);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19, attribution: '&copy; OpenStreetMap contributors',
        }).addTo(map);

        let circle = null;
        if (cfg.circle) {
            circle = L.circle(cfg.circle.center, {
                radius: cfg.circle.radius, color: cfg.circle.color || '#1877f2', weight: 1.5, fillOpacity: 0.08,
            }).addTo(map);
            map.fitBounds(circle.getBounds(), { padding: [10, 10] });
            if (cfg.circle.bind) {
                const sel = el.closest('form')?.querySelector(cfg.circle.bind) || document.querySelector(cfg.circle.bind);
                sel?.addEventListener('change', () => {
                    circle.setRadius(parseInt(sel.value, 10));
                    map.fitBounds(circle.getBounds(), { padding: [10, 10] });
                });
            }
        }

        if (cfg.me) {
            L.marker(cfg.me, { icon: emojiIcon('🧍', 'me'), title: 'You', zIndexOffset: 1000 }).addTo(map);
        }

        (cfg.markers || []).forEach((m) => {
            const mk = L.marker([m.lat, m.lng], { icon: emojiIcon(m.icon, m.cls), title: m.title }).addTo(map);
            const div = document.createElement('div');
            if (m.url) {
                const a = document.createElement('a');
                a.href = m.url; a.textContent = m.title;
                div.appendChild(a);
            } else {
                div.textContent = m.title;
            }
            mk.bindPopup(div);
        });

        // Extra shaded areas (e.g. estimated outage areas), each with an optional link popup.
        const areaLayers = (cfg.areas || []).map((a) => {
            const c = L.circle(a.center, {
                radius: a.radius, color: a.color || '#e41e3f', weight: 1.5,
                fillOpacity: a.fill || 0.18, dashArray: a.dashed ? '5 5' : null,
            }).addTo(map);
            if (a.title) {
                const div = document.createElement('div');
                const node = document.createElement(a.url ? 'a' : 'span');
                if (a.url) node.href = a.url;
                node.textContent = a.title;
                div.appendChild(node);
                c.bindPopup(div);
            }
            return c;
        });
        if (cfg.fitAreas && areaLayers.length) {
            map.fitBounds(L.featureGroup(areaLayers).getBounds(), { padding: [16, 16], maxZoom: 16 });
        }

        if (cfg.picker) {
            const latIn = document.querySelector(cfg.picker.lat);
            const lngIn = document.querySelector(cfg.picker.lng);
            let pin = cfg.picker.marker ? L.marker(cfg.picker.marker, { icon: emojiIcon('📍', 'pick') }).addTo(map) : null;
            map.on('click', (ev) => {
                const { lat, lng } = ev.latlng;
                latIn.value = lat.toFixed(7);
                lngIn.value = lng.toFixed(7);
                if (pin) pin.setLatLng(ev.latlng); else pin = L.marker(ev.latlng, { icon: emojiIcon('📍', 'pick') }).addTo(map);
                if (circle && cfg.circle.follow) circle.setLatLng(ev.latlng);
            });
            // Coordinates filled from elsewhere (e.g. a GPS button) move the pin too.
            latIn.addEventListener('change', () => {
                const lat = parseFloat(latIn.value), lng = parseFloat(lngIn.value);
                if (isNaN(lat) || isNaN(lng)) return;
                if (pin) pin.setLatLng([lat, lng]); else pin = L.marker([lat, lng], { icon: emojiIcon('📍', 'pick') }).addTo(map);
                if (circle && cfg.circle.follow) circle.setLatLng([lat, lng]);
                map.setView([lat, lng], Math.max(map.getZoom(), 16));
            });
        }
        setTimeout(() => map.invalidateSize(), 200);
    }

    /* Google Maps version of initMap (used when a Google Maps API key is configured). */

    const toLL = (p) => (Array.isArray(p) ? { lat: +p[0], lng: +p[1] } : { lat: +p.lat, lng: +p.lng });

    function initGoogleMap(el) {
        const g = google.maps;
        const cfg = JSON.parse(el.dataset.map);
        const map = new g.Map(el, {
            center: toLL(cfg.center), zoom: cfg.zoom || 14, gestureHandling: 'cooperative',
            mapTypeControl: false, streetViewControl: false, fullscreenControl: true,
            clickableIcons: false,
        });
        const info = new g.InfoWindow();

        // Emoji markers drawn as HTML so the existing .emoji-marker styles keep working.
        class HtmlMarker extends g.OverlayView {
            constructor(pos, emoji, cls, title, z) {
                super();
                this.pos = new g.LatLng(pos);
                this.div = document.createElement('div');
                this.div.className = 'emoji-marker ' + (cls || '');
                this.div.title = title || '';
                Object.assign(this.div.style, { position: 'absolute', width: '32px', height: '32px', cursor: 'pointer', zIndex: z || 1 });
                const span = document.createElement('span');
                span.textContent = emoji;
                this.div.appendChild(span);
                this.setMap(map);
            }
            onAdd() {
                g.OverlayView.preventMapHitsAndGesturesFrom(this.div);
                this.getPanes().overlayMouseTarget.appendChild(this.div);
            }
            draw() {
                const p = this.getProjection()?.fromLatLngToDivPixel(this.pos);
                if (!p) return;
                this.div.style.left = (p.x - 16) + 'px';
                this.div.style.top = (p.y - 16) + 'px';
            }
            onRemove() { this.div.remove(); }
            setPosition(pos) { this.pos = new g.LatLng(pos); this.draw(); }
            onClick(fn) { this.div.addEventListener('click', fn); }
        }

        function popup(title, url, pos, offsetY) {
            const div = document.createElement('div');
            const node = document.createElement(url ? 'a' : 'span');
            if (url) node.href = url;
            node.textContent = title;
            div.appendChild(node);
            info.setOptions({ content: div, position: pos, pixelOffset: new g.Size(0, offsetY) });
            info.open({ map });
        }

        const fit = (bounds, pad, maxZoom) => {
            map.fitBounds(bounds, pad);
            if (maxZoom) g.event.addListenerOnce(map, 'idle', () => { if (map.getZoom() > maxZoom) map.setZoom(maxZoom); });
        };

        let circle = null;
        if (cfg.circle) {
            const color = cfg.circle.color || '#1877f2';
            circle = new g.Circle({
                map, center: toLL(cfg.circle.center), radius: +cfg.circle.radius, clickable: false,
                strokeColor: color, strokeWeight: 1.5, fillColor: color, fillOpacity: 0.08,
            });
            fit(circle.getBounds(), 10);
            if (cfg.circle.bind) {
                const sel = el.closest('form')?.querySelector(cfg.circle.bind) || document.querySelector(cfg.circle.bind);
                sel?.addEventListener('change', () => {
                    circle.setRadius(parseInt(sel.value, 10));
                    fit(circle.getBounds(), 10);
                });
            }
        }

        if (cfg.me) new HtmlMarker(toLL(cfg.me), '🧍', 'me', 'You', 1000);

        (cfg.markers || []).forEach((m) => {
            const pos = toLL(m);
            new HtmlMarker(pos, m.icon, m.cls, m.title, 10).onClick(() => popup(m.title, m.url, pos, -16));
        });

        // Extra shaded areas (e.g. estimated outage areas), each with an optional link popup.
        const areaBounds = new g.LatLngBounds();
        (cfg.areas || []).forEach((a) => {
            const color = a.color || '#e41e3f';
            const c = new g.Circle({
                map, center: toLL(a.center), radius: +a.radius, clickable: !!a.title,
                strokeColor: color, strokeWeight: 1.5, strokeOpacity: a.dashed ? 0.5 : 0.9,
                fillColor: color, fillOpacity: a.fill || 0.18,
            });
            areaBounds.union(c.getBounds());
            if (a.title) c.addListener('click', (ev) => popup(a.title, a.url, ev.latLng, 0));
        });
        if (cfg.fitAreas && (cfg.areas || []).length) fit(areaBounds, 16, 16);

        if (cfg.picker) {
            const latIn = document.querySelector(cfg.picker.lat);
            const lngIn = document.querySelector(cfg.picker.lng);
            let pin = cfg.picker.marker ? new HtmlMarker(toLL(cfg.picker.marker), '📍', 'pick', '', 500) : null;
            const place = (pos) => {
                if (pin) pin.setPosition(pos); else pin = new HtmlMarker(pos, '📍', 'pick', '', 500);
                if (circle && cfg.circle.follow) circle.setCenter(pos);
            };
            map.addListener('click', (ev) => {
                const pos = ev.latLng.toJSON();
                latIn.value = pos.lat.toFixed(7);
                lngIn.value = pos.lng.toFixed(7);
                place(pos);
            });
            // Coordinates filled from elsewhere (e.g. a GPS button) move the pin too.
            latIn.addEventListener('change', () => {
                const lat = parseFloat(latIn.value), lng = parseFloat(lngIn.value);
                if (isNaN(lat) || isNaN(lng)) return;
                place({ lat, lng });
                map.setCenter({ lat, lng });
                map.setZoom(Math.max(map.getZoom(), 16));
            });
        }
    }

    function initAllMaps() {
        document.querySelectorAll('[data-map]').forEach((el) => (window.google?.maps ? initGoogleMap(el) : initMap(el)));
    }
    // With a Google key, the Maps script loads after this file and calls elakaMapsReady when ready.
    window.elakaMapsReady = initAllMaps;
    window.gm_authFailure = () => console.error('Google Maps rejected the API key (check key restrictions and billing).');
    if (!document.querySelector('script[data-gmaps]')) initAllMaps();

    /* ---------- post form: show fields for the chosen category ---------- */

    const postForm = document.getElementById('postForm');
    if (postForm) {
        const update = () => {
            const cat = postForm.querySelector('input[name="category"]:checked')?.value || '';
            postForm.querySelectorAll('[data-show-for]').forEach((node) => {
                node.hidden = !node.dataset.showFor.split(' ').includes(cat);
            });
            postForm.querySelectorAll('[data-hide-for]').forEach((node) => {
                node.hidden = node.dataset.hideFor.split(' ').includes(cat);
            });
            const start = postForm.querySelector('[name="event_start"]');
            if (start) start.required = cat === 'event';
            const body = postForm.querySelector('[name="body"]');
            if (body) body.required = cat !== 'poll';
        };
        postForm.querySelectorAll('input[name="category"]').forEach((r) => r.addEventListener('change', update));
        update();

        const addBtn = postForm.querySelector('[data-add-option]');
        addBtn?.addEventListener('click', () => {
            const wrap = document.getElementById('pollOptions');
            const n = wrap.querySelectorAll('input').length;
            if (n >= 6) { addBtn.disabled = true; return; }
            const input = document.createElement('input');
            input.type = 'text'; input.name = 'poll_options[]'; input.maxLength = 120;
            input.placeholder = 'Option ' + (n + 1);
            wrap.appendChild(input);
            input.focus();
            if (n + 1 >= 6) addBtn.disabled = true;
        });
    }

    /* ---------- misc ---------- */

    document.querySelectorAll('form[data-confirm]').forEach((f) => {
        f.addEventListener('submit', (ev) => {
            if (!confirm(f.dataset.confirm)) ev.preventDefault();
        });
    });

    document.querySelectorAll('[data-toggle]').forEach((btn) => {
        btn.addEventListener('click', () => document.querySelector(btn.dataset.toggle)?.classList.toggle('open'));
    });

    // Close the account dropdown when clicking elsewhere.
    document.addEventListener('click', (ev) => {
        document.querySelectorAll('details.account-menu[open]').forEach((d) => {
            if (!d.contains(ev.target)) d.removeAttribute('open');
        });
    });

    // Auto-dismiss success flashes.
    setTimeout(() => document.querySelectorAll('.flash-success').forEach((f) => {
        f.classList.add('fade');
        setTimeout(() => f.remove(), 700);
    }), 4000);
})();
