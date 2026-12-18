/*
 * RecruitmentEdge public website behaviour (resources/views/website): the header's scrolled state, the menus (hover
 * with intent on a mouse, click and keyboard everywhere, Escape and outside clicks close), the phone menu, the
 * dismissible announcement, gentle reveals, campaign attribution, the cookie banner and — only after consent — the
 * tracking tools the editors entered. Everything works without it: links stay links and nothing is hidden.
 */

const root = document.documentElement;
const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
const header = document.querySelector('[data-ps-header]');
const scrim = document.querySelector('[data-ps-scrim]');
const finePointer = window.matchMedia('(hover: hover) and (pointer: fine)');

const read = (store, key) => { try { return store.getItem(key); } catch { return null; } };
const write = (store, key, value) => { try { store.setItem(key, value); } catch { /* storage is blocked */ } };

/* Header: solid once the page has scrolled */
const onScroll = () => header?.classList.toggle('is-scrolled', window.scrollY > 8);
onScroll();
window.addEventListener('scroll', onScroll, { passive: true });

/* Menus */
const items = [...document.querySelectorAll('[data-ps-menu]')];
let openItem = null;
let hoverTimer = null;
let openedAt = 0;

const panelOf = (item) => item.querySelector('[data-ps-panel]');
const triggerOf = (item) => item.querySelector('[data-ps-trigger]');

function close(item, { focus = false } = {}) {
    if (!item) return;
    triggerOf(item)?.setAttribute('aria-expanded', 'false');
    panelOf(item)?.classList.remove('is-open');
    if (openItem === item) openItem = null;
    if (!openItem) {
        header?.classList.remove('is-open');
        scrim?.classList.remove('is-on');
        document.body.classList.remove('is-menu-open');
    }
    if (focus) triggerOf(item)?.focus();
}

// The open panel fits between the header and the bottom of the window and scrolls inside itself when taller.
function fitPanel() {
    if (!openItem || !header) return;
    const room = window.innerHeight - Math.max(0, header.getBoundingClientRect().bottom) - 24;
    header.style.setProperty('--ps-mega-room', `${Math.max(200, Math.round(room))}px`);
}

function open(item) {
    if (openItem && openItem !== item) close(openItem);
    triggerOf(item)?.setAttribute('aria-expanded', 'true');
    panelOf(item)?.classList.add('is-open');
    if (openItem !== item) openedAt = Date.now();
    openItem = item;
    header?.classList.add('is-open');
    if (!item.classList.contains('has-compact')) scrim?.classList.add('is-on');
    document.body.classList.add('is-menu-open');
    fitPanel();
}

items.forEach((item) => {
    const trigger = triggerOf(item);
    const panel = panelOf(item);
    if (!trigger || !panel) return;

    trigger.addEventListener('click', () => {
        // A click that lands just after hover opened the panel keeps it open rather than toggling it shut.
        if (openItem === item && Date.now() - openedAt > 450) close(item);
        else open(item);
    });
    trigger.addEventListener('keydown', (event) => {
        if (event.key !== 'ArrowDown') return;
        event.preventDefault();
        open(item);
        panel.querySelector('a')?.focus();
    });
    panel.addEventListener('keydown', (event) => {
        if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;
        event.preventDefault();
        const links = [...panel.querySelectorAll('a')];
        const at = links.indexOf(document.activeElement);
        links[event.key === 'ArrowDown' ? Math.min(links.length - 1, at + 1) : Math.max(0, at - 1)]?.focus();
    });
    item.addEventListener('pointerenter', () => {
        if (!finePointer.matches) return;
        clearTimeout(hoverTimer);
        hoverTimer = setTimeout(() => open(item), openItem ? 0 : 90);
    });
    item.addEventListener('pointerleave', () => {
        if (!finePointer.matches) return;
        clearTimeout(hoverTimer);
        hoverTimer = setTimeout(() => close(item), 180);
    });
    item.addEventListener('focusout', (event) => {
        if (event.relatedTarget && !item.contains(event.relatedTarget) && openItem === item) close(item);
    });
});

document.addEventListener('keydown', (event) => event.key === 'Escape' && openItem && close(openItem, { focus: true }));
document.addEventListener('click', (event) => openItem && !openItem.contains(event.target) && close(openItem));
window.addEventListener('resize', fitPanel, { passive: true });
// Below 1081px the panels give way to the phone menu: one left open there would keep the page locked.
window.matchMedia('(max-width: 1080px)').addEventListener('change', (event) => event.matches && openItem && close(openItem));

/* Phone menu: a modal sheet, so everything behind it is inert while it is open */
const sheet = document.querySelector('[data-ps-sheet]');
const sheetOpener = document.querySelector('[data-ps-sheet-open]');

function setSheet(on) {
    if (!sheet) return;
    sheet.classList.toggle('is-open', on);
    sheet.setAttribute('aria-hidden', on ? 'false' : 'true');
    [...document.body.children].forEach((element) => { if (element !== sheet) element.inert = on; });
    sheet.inert = !on;
    document.body.classList.toggle('is-locked', on);
    sheetOpener?.setAttribute('aria-expanded', on ? 'true' : 'false');
    (on ? sheet.querySelector('[data-ps-sheet-close]') : sheetOpener)?.focus();
}
if (sheet) sheet.inert = true;
sheetOpener?.addEventListener('click', () => setSheet(true));
sheet?.querySelector('[data-ps-sheet-close]')?.addEventListener('click', () => setSheet(false));
sheet?.addEventListener('keydown', (event) => event.key === 'Escape' && setSheet(false));
sheet?.addEventListener('click', (event) => event.target.closest('a') && setSheet(false));
window.matchMedia('(min-width: 1081px)').addEventListener('change', (event) => event.matches && sheet?.classList.contains('is-open') && setSheet(false));

/* Announcement: dismissed per message, remembered on this device */
const announce = document.querySelector('[data-ps-announce]');
if (announce) {
    const key = `ps-announce:${announce.dataset.psAnnounce}`;
    if (read(localStorage, key) === '1') announce.hidden = true;
    announce.querySelector('[data-ps-announce-close]')?.addEventListener('click', () => {
        announce.hidden = true;
        write(localStorage, key, '1');
    });
}

/* Reveals: only what is below the fold waits; nothing is hidden before this runs (or if it never does). */
const reveals = document.querySelectorAll('.ps-reveal');
if ('IntersectionObserver' in window && !reducedMotion) {
    reveals.forEach((element) => element.getBoundingClientRect().top < window.innerHeight && element.classList.add('is-in'));
    const observer = new IntersectionObserver((entries) => entries.forEach((entry) => {
        if (!entry.isIntersecting) return;
        entry.target.classList.add('is-in');
        observer.unobserve(entry.target);
    }), { rootMargin: '0px 0px -6% 0px', threshold: 0.06 });
    reveals.forEach((element) => observer.observe(element));
} else {
    reveals.forEach((element) => element.classList.add('is-in'));
}
root.classList.add('ps-js');

/* Preview: links to site pages stay inside the draft */
const previewBase = document.body.dataset.psPreview;
if (previewBase) {
    const base = new URL(previewBase, window.location.href);
    const application = /^\/(admin|platform|studio|portal|careers|signup|storage|site-preview|feed\.xml)(\/|$)/;
    document.addEventListener('click', (event) => {
        const link = event.target.closest('a[href]');
        if (!link || event.defaultPrevented || event.metaKey || event.ctrlKey || link.target === '_blank') return;
        const url = new URL(link.href, window.location.href);
        if (url.origin !== window.location.origin || application.test(url.pathname) || (url.pathname === window.location.pathname && url.hash)) return;
        event.preventDefault();
        window.location.assign(base.pathname.replace(/\/$/, '') + (url.pathname === '/' ? '' : url.pathname) + url.search + url.hash);
    });
}

/* A refused contact form opens on its first problem */
document.querySelector('[data-ps-enquiry] [aria-invalid="true"]')?.focus();

/*
 * Where a visitor came from: campaign tags (utm_*), ad click ids and the outside referrer, kept from the first page of
 * the visit (sessionStorage; localStorage too once cookies are accepted, so a lead that converts on a later visit keeps
 * its source). Only sent with the contact form (the hidden attribution field) — never on its own.
 */
const TAGS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'gclid', 'fbclid', 'msclkid', 'li_fat_id'];
const SOURCE = 'ps-attribution';
const CONSENT = 'ps-consent';
const readSource = () => {
    try { return JSON.parse(read(sessionStorage, SOURCE) || read(localStorage, SOURCE) || 'null'); } catch { return null; }
};
const writeSource = (data, durable) => {
    write(sessionStorage, SOURCE, JSON.stringify(data));
    if (durable) write(localStorage, SOURCE, JSON.stringify(data));
};

const query = new URLSearchParams(window.location.search);
if (!readSource() || TAGS.some((tag) => query.get(tag))) {
    const data = { landing: window.location.pathname, first_seen: new Date().toISOString().slice(0, 16) };
    TAGS.forEach((tag) => { if (query.get(tag)) data[tag] = query.get(tag).slice(0, 150); });
    try {
        if (document.referrer && new URL(document.referrer).host !== window.location.host) data.referrer = document.referrer.slice(0, 300);
    } catch { /* not an address */ }
    writeSource(data, read(localStorage, CONSENT) === 'yes');
}
document.querySelectorAll('[data-ps-enquiry]').forEach((form) => form.addEventListener('submit', () => {
    const field = form.querySelector('[data-ps-attribution]');
    const data = readSource();
    if (field && data) field.value = JSON.stringify(data).slice(0, 3900);
}));

/*
 * Tracking tools (Website → Tracking and consent): only identifiers come from the page (#ps-track); the code below is
 * ours. With the banner in "ask" mode nothing loads until the visitor accepts; "notice" loads straight away and the
 * banner informs; "off" loads with no banner. A sent contact form (data-ps-lead) is reported as a lead.
 */
const tracking = (() => { try { return JSON.parse(document.getElementById('ps-track')?.textContent || 'null'); } catch { return null; } })();
const banner = document.querySelector('[data-ps-consent]');
let trackersLoaded = false;

function addScript(src) {
    const script = document.createElement('script');
    script.async = true;
    script.src = src;
    document.head.appendChild(script);
}

function loadTrackers() {
    if (trackersLoaded || !tracking) return;
    trackersLoaded = true;
    const ids = tracking.ids || {};
    window.dataLayer = window.dataLayer || [];
    window.gtag = window.gtag || function gtag() { window.dataLayer.push(arguments); };

    if (ids.gtm_id) {
        window.dataLayer.push({ 'gtm.start': Date.now(), event: 'gtm.js' });
        addScript(`https://www.googletagmanager.com/gtm.js?id=${encodeURIComponent(ids.gtm_id)}`);
    }
    if (ids.ga4_id || ids.google_ads_id) {
        addScript(`https://www.googletagmanager.com/gtag/js?id=${encodeURIComponent(ids.ga4_id || ids.google_ads_id)}`);
        window.gtag('js', new Date());
        if (ids.ga4_id) window.gtag('config', ids.ga4_id);
        if (ids.google_ads_id) window.gtag('config', ids.google_ads_id);
    }
    if (ids.meta_pixel_id && !window.fbq) {
        const fbq = function fbq() { fbq.callMethod ? fbq.callMethod.apply(fbq, arguments) : fbq.queue.push(arguments); };
        Object.assign(fbq, { push: fbq, loaded: true, version: '2.0', queue: [] });
        window.fbq = fbq;
        window._fbq = fbq;
        addScript('https://connect.facebook.net/en_US/fbevents.js');
        window.fbq('init', ids.meta_pixel_id);
        window.fbq('track', 'PageView');
    }
    if (ids.linkedin_partner_id) {
        window._linkedin_data_partner_ids = [...(window._linkedin_data_partner_ids || []), ids.linkedin_partner_id];
        addScript('https://snap.licdn.com/li.lms-analytics/insight.min.js');
    }
    if (ids.clarity_id && !window.clarity) {
        window.clarity = function clarity() { (window.clarity.q = window.clarity.q || []).push(arguments); };
        addScript(`https://www.clarity.ms/tag/${encodeURIComponent(ids.clarity_id)}`);
    }
    if (document.querySelector('[data-ps-lead]')) {
        window.dataLayer.push({ event: 'generate_lead' });
        if (ids.ga4_id || ids.google_ads_id) window.gtag('event', 'generate_lead');
        if (window.fbq) window.fbq('track', 'Lead');
    }
}

function chooseConsent(choice) {
    const before = read(localStorage, CONSENT);
    write(localStorage, CONSENT, choice);
    if (banner) banner.hidden = true;
    if (choice === 'yes') {
        const data = readSource();
        if (data) writeSource(data, true);
        loadTrackers();
    } else if (before === 'yes') {
        // Consent withdrawn: forget the stored source, and reload so the tools already running stop.
        try { localStorage.removeItem(SOURCE); } catch { /* storage is blocked */ }
        window.location.reload();
    }
}

if (tracking) {
    const mode = tracking.consent || 'ask';
    const choice = read(localStorage, CONSENT);
    if (mode === 'off' || mode === 'notice' || choice === 'yes') loadTrackers();
    if (banner && mode !== 'off' && !choice) banner.hidden = false;
    banner?.querySelectorAll('[data-ps-consent-choice]').forEach((button) => button.addEventListener('click', () => chooseConsent(button.dataset.psConsentChoice)));
    document.querySelectorAll('[data-ps-consent-open]').forEach((button) => button.addEventListener('click', () => {
        if (!banner) return;
        banner.hidden = false;
        banner.querySelector('button')?.focus();
    }));
}

/* Video sections: the player (youtube-nocookie / Vimeo with do-not-track) loads only when the visitor presses play. */
document.querySelectorAll('[data-ps-video]').forEach((link) => link.addEventListener('click', (event) => {
    const src = link.dataset.psVideo || '';
    if (!/^https:\/\/(www\.youtube-nocookie\.com\/embed\/|player\.vimeo\.com\/video\/)/.test(src)) return;
    event.preventDefault();
    const frame = document.createElement('iframe');
    Object.assign(frame, { src, title: link.dataset.title || 'Video', allow: 'autoplay; encrypted-media; picture-in-picture; fullscreen', allowFullscreen: true, referrerPolicy: 'strict-origin-when-cross-origin', className: 'ps-video-player' });
    link.replaceWith(frame);
}));
