import { Controller } from '@hotwired/stimulus';

const DEBOUNCE_MS = 200;
const MIN_QUERY_LENGTH = 2;
const MAX_RECENT_QUERIES = 5;
const MAX_RECENT_ITEMS = 6;
const MAX_PAGE_HITS = 4;

// Same fold as App\Value\SearchTerm (1:1 per character, so match offsets in the
// folded string are valid offsets in the original — needed for highlighting).
const FOLD_FROM = 'áäčďéěëíňóöřšťúůüýžľĺŕ';
const FOLD_TO = 'aacdeeeinoorstuuuyzllr';
const FOLD_MAP = new Map([...FOLD_FROM].map((c, i) => [c, FOLD_TO[i]]));

function fold(value) {
    let out = '';
    for (const ch of value) {
        const lower = ch.toLowerCase();
        // Keep 1:1 length even for exotic case mappings.
        const single = [...lower].length === 1 ? lower : ch;
        out += FOLD_MAP.get(single) ?? single;
    }
    return out;
}

const SVG_NS = 'http://www.w3.org/2000/svg';
const ICONS = {
    order: 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01',
    customer: 'M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z',
    storage: 'M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4',
    place: 'M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0zM15 11a3 3 0 11-6 0 3 3 0 016 0z',
    page: 'M13 7l5 5m0 0l-5 5m5-5H6',
    query: 'M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z',
    bank: 'M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z',
    more: 'M4 6h16M4 12h16M4 18h7',
    enter: 'M9 10l-5 5 5 5M20 4v7a4 4 0 01-4 4H4',
};
const ICON_TONES = {
    order: 'bg-accent/10 text-accent',
    customer: 'bg-blue-50 text-blue-600',
    storage: 'bg-amber-50 text-amber-600',
    place: 'bg-emerald-50 text-emerald-600',
    page: 'bg-gray-100 text-gray-500',
    query: 'bg-gray-100 text-gray-400',
    bank: 'bg-violet-50 text-violet-600',
    more: 'bg-white text-gray-400 ring-1 ring-inset ring-gray-200',
};

// Same labels App\Value\SearchTerm ignores ("#01A0…", "VS 7800…", "Č. …").
const NOISE_TOKENS = new Set(['c.', 'c', 'cislo', 'c.j.', 'vs', 'vs.', 'vs:', 'objednavka', 'smlouva', 'jednotka', 'id', 'id:']);

function searchTokens(query) {
    return fold(query ?? '')
        .split(' ')
        .map((t) => t.replace(/^#+/, ''))
        // Single characters (e.g. the "1" of "1 234") would light up noise.
        .filter((t) => t.length >= 2 && !NOISE_TOKENS.has(t));
}

/**
 * Appends a text fragment (`#:~:text=`) so the browser highlights + scrolls
 * to `text` on the opened page (Chrome / Edge / Safari / Firefox 131+; others
 * ignore it). Keeps an existing #anchor. `-`, `&` and `,` are fragment syntax
 * and must be percent-encoded.
 */
function withTextFragment(url, text) {
    if (!url || !text) return url;
    const encoded = encodeURIComponent(text).replace(/-/g, '%2D');
    return url.includes('#') ? `${url}:~:text=${encoded}` : `${url}#:~:text=${encoded}`;
}
const BADGE_TONES = {
    green: 'bg-green-50 text-green-700 ring-green-600/20',
    amber: 'bg-amber-50 text-amber-700 ring-amber-600/20',
    red: 'bg-red-50 text-red-700 ring-red-600/20',
    blue: 'bg-blue-50 text-blue-700 ring-blue-600/20',
    gray: 'bg-gray-50 text-gray-600 ring-gray-500/20',
};

function el(tag, className = '', text = null) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== null) node.textContent = text;
    return node;
}

function icon(name, className) {
    const svg = document.createElementNS(SVG_NS, 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('class', className);
    const path = document.createElementNS(SVG_NS, 'path');
    path.setAttribute('stroke-linecap', 'round');
    path.setAttribute('stroke-linejoin', 'round');
    path.setAttribute('stroke-width', '2');
    path.setAttribute('d', ICONS[name]);
    svg.appendChild(path);
    return svg;
}

/**
 * Portal search palette (⌘K / Ctrl+K) — see templates/portal/_global_search.html.twig.
 *
 * - typeahead with a 200 ms debounce; stale requests are aborted, answers are
 *   cached per query for the life of the page (backspacing is instant);
 * - groups come from the server already scoped to the user (admin vs landlord);
 *   navigation pages are filtered client-side from the `pages` value;
 * - recent searches + recently opened results live in localStorage under a
 *   per-user key, so they are only ever shown to the user who made them;
 * - everything is rendered with textContent / createElement — customer names
 *   are user input and must never reach innerHTML.
 */
export default class extends Controller {
    static targets = ['dialog', 'input', 'results', 'body', 'spinner', 'clear', 'status'];
    static values = { url: String, storageKey: String, pages: Array };

    connect() {
        this.cache = new Map();
        this.options = [];
        this.activeIndex = -1;
        this.debounceHandle = null;
        this.abortController = null;
        this.lastQuery = '';
        // The query the on-screen options belong to. While a newer query is in
        // flight the old rows stay visible; Enter must not open one of them.
        this.renderedQuery = null;
        this.pendingEnter = null;
        this.inFlightQuery = null;
        this.returnFocus = null;

        const isMac = /mac|iphone|ipad/i.test(navigator.userAgentData?.platform ?? navigator.platform ?? '');
        this.isMac = isMac;
        if (isMac) {
            document.querySelectorAll('[data-global-search-shortcut]').forEach((node) => { node.textContent = '⌘K'; });
            document.querySelectorAll('[data-global-search-shortcut-mod]').forEach((node) => { node.textContent = '⌘'; });
        }
    }

    disconnect() {
        clearTimeout(this.debounceHandle);
        this.abortController?.abort();
    }

    // ── open / close ────────────────────────────────────────────────────

    open() {
        if (this.dialogTarget.open) {
            this.inputTarget.focus();
            return;
        }
        this.returnFocus = document.activeElement;

        this.dialogTarget.showModal();
        document.documentElement.style.overflow = 'hidden';
        this.inputTarget.focus();
        this.inputTarget.select();
        this.refresh();
    }

    close() {
        if (this.dialogTarget.open) {
            this.dialogTarget.close();
        }
    }

    onClose() {
        document.documentElement.style.overflow = '';
        clearTimeout(this.debounceHandle);
        this.abortController?.abort();
        this.setLoading(false);
        if (this.returnFocus && document.contains(this.returnFocus)) {
            this.returnFocus.focus({ preventScroll: true });
        }
    }

    backdropClick(event) {
        // Clicks on ::backdrop target the <dialog> itself.
        if (event.target === this.dialogTarget) {
            this.close();
        }
    }

    shortcut(event) {
        const key = event.key?.toLowerCase();
        if (key === 'k' && (event.metaKey || event.ctrlKey) && !event.altKey && !event.shiftKey) {
            event.preventDefault();
            this.dialogTarget.open ? this.close() : this.open();
            return;
        }
        if (key === '/' && !this.dialogTarget.open && !this.isEditable(event.target)) {
            event.preventDefault();
            this.open();
        }
    }

    isEditable(target) {
        return target instanceof HTMLElement
            && (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName));
    }

    // ── input ───────────────────────────────────────────────────────────

    onInput() {
        this.refresh();
    }

    clear() {
        this.inputTarget.value = '';
        this.refresh();
        this.inputTarget.focus();
    }

    refresh() {
        const query = this.currentQuery();
        this.clearTarget.classList.toggle('hidden', query === '');
        clearTimeout(this.debounceHandle);
        this.pendingEnter = null;

        if (query.length < MIN_QUERY_LENGTH) {
            this.abortController?.abort();
            this.setLoading(false);
            this.lastQuery = query;
            this.renderIdle(query);
            return;
        }

        if (this.cache.has(query)) {
            this.abortController?.abort();
            this.setLoading(false);
            this.lastQuery = query;
            this.renderResults(query, this.cache.get(query));
            return;
        }

        // Show matching pages instantly while the server answers.
        if (this.lastQuery.length < MIN_QUERY_LENGTH) {
            this.renderResults(query, { groups: [] }, true);
        }
        this.lastQuery = query;
        this.debounceHandle = setTimeout(() => this.fetchResults(query), DEBOUNCE_MS);
    }

    currentQuery() {
        return this.inputTarget.value.trim().replace(/\s+/g, ' ');
    }

    async fetchResults(query) {
        this.abortController?.abort();
        const controller = new AbortController();
        this.abortController = controller;
        this.inFlightQuery = query;
        this.setLoading(true);

        try {
            const url = `${this.urlValue}?q=${encodeURIComponent(query)}`;
            const response = await fetch(url, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                signal: controller.signal,
            });
            const isJson = (response.headers.get('Content-Type') ?? '').includes('application/json');
            if (!response.ok || !isJson) {
                // Session expired → the firewall answers with the login page.
                throw new Error(response.redirected || !isJson ? 'session' : `HTTP ${response.status}`);
            }
            const data = await response.json();
            this.cache.set(query, data);
            if (query === this.lastQuery) {
                this.renderResults(query, data);
            }
        } catch (error) {
            if (error.name === 'AbortError') return;
            if (query === this.lastQuery) {
                this.renderError(query, error.message === 'session');
            }
        } finally {
            if (this.abortController === controller) {
                this.inFlightQuery = null;
                this.setLoading(false);
            }
        }
    }

    setLoading(loading) {
        this.spinnerTarget.classList.toggle('hidden', !loading);
        this.clearTarget.classList.toggle('hidden', loading || this.inputTarget.value === '');
        this.resultsTarget.setAttribute('aria-busy', loading ? 'true' : 'false');
    }

    // ── keyboard navigation ─────────────────────────────────────────────

    onKeydown(event) {
        switch (event.key) {
            case 'ArrowDown':
                event.preventDefault();
                this.move(1);
                break;
            case 'ArrowUp':
                event.preventDefault();
                this.move(-1);
                break;
            case 'Home':
            case 'End':
                if (this.options.length && (event.ctrlKey || event.metaKey)) {
                    event.preventDefault();
                    this.setActive(event.key === 'Home' ? 0 : this.options.length - 1);
                }
                break;
            case 'Enter': {
                if (event.isComposing) return;
                event.preventDefault();
                const newTab = event.ctrlKey || event.metaKey;
                const query = this.currentQuery();
                if (this.renderedQuery !== query && query.length >= MIN_QUERY_LENGTH) {
                    // Results for what is typed are not on screen yet (debounce /
                    // in flight / just pasted): open the top hit once they arrive.
                    this.pendingEnter = { query, newTab };
                    clearTimeout(this.debounceHandle);
                    if (this.inFlightQuery !== query) {
                        this.fetchResults(query);
                    }
                    break;
                }
                const option = this.options[this.activeIndex] ?? this.options[0];
                if (option) {
                    this.activate(option, newTab);
                }
                break;
            }
            default:
                break;
        }
    }

    move(delta) {
        if (!this.options.length) return;
        const next = this.activeIndex < 0
            ? (delta > 0 ? 0 : this.options.length - 1)
            : (this.activeIndex + delta + this.options.length) % this.options.length;
        this.setActive(next);
    }

    setActive(index, scroll = true) {
        this.options.forEach((option, i) => {
            option.el.setAttribute('aria-selected', i === index ? 'true' : 'false');
        });
        this.activeIndex = index;
        const option = this.options[index];
        if (option) {
            this.inputTarget.setAttribute('aria-activedescendant', option.el.id);
            if (scroll) option.el.scrollIntoView({ block: 'nearest' });
        } else {
            this.inputTarget.removeAttribute('aria-activedescendant');
        }
    }

    activate(option, newTab = false) {
        if (option.kind === 'query') {
            this.inputTarget.value = option.query;
            this.refresh();
            this.inputTarget.focus();
            return;
        }
        this.remember(option);
        if (newTab) {
            // Without the 'noopener' feature so a blocked popup is detectable
            // (null); the opener link is cut by hand instead.
            const tab = window.open(option.href ?? option.hit.url, '_blank');
            if (tab) {
                tab.opener = null;
                return;
            }
        }
        const target = new URL(option.href ?? option.hit.url, window.location.href);
        window.location.assign(target.href);
        // Same page (only the #fragment differs) → no reload happens; close so
        // the page (and an anchored row) is visible.
        if (target.pathname === window.location.pathname && target.search === window.location.search) {
            this.close();
        }
    }

    // ── recents (localStorage, per user) ────────────────────────────────

    loadRecents() {
        try {
            const raw = JSON.parse(localStorage.getItem(this.storageKeyValue) ?? '{}');
            return {
                queries: Array.isArray(raw.queries) ? raw.queries.filter((q) => typeof q === 'string') : [],
                items: Array.isArray(raw.items) ? raw.items.filter((i) => i && typeof i.url === 'string' && typeof i.title === 'string') : [],
            };
        } catch {
            return { queries: [], items: [] };
        }
    }

    saveRecents(recents) {
        try {
            localStorage.setItem(this.storageKeyValue, JSON.stringify(recents));
        } catch {
            // Private mode / quota — recents are a convenience, ignore.
        }
    }

    remember(option) {
        const recents = this.loadRecents();
        const query = this.lastQuery;
        if (query.length >= MIN_QUERY_LENGTH && option.kind !== 'recent') {
            recents.queries = [query, ...recents.queries.filter((q) => fold(q) !== fold(query))].slice(0, MAX_RECENT_QUERIES);
        }
        if (option.hit.type !== 'page' && option.hit.type !== 'more') {
            const { type, title, subtitle, url } = option.hit;
            // A customer's subtitle is their e-mail / phone — keep personal data
            // out of localStorage (it outlives the session); order / unit /
            // place subtitles are just unit + branch names.
            const storedSubtitle = type === 'customer' ? null : (subtitle ?? null);
            recents.items = [{ type, title, subtitle: storedSubtitle, url }, ...recents.items.filter((i) => i.url !== url)]
                .slice(0, MAX_RECENT_ITEMS);
        }
        this.saveRecents(recents);
    }

    clearRecents() {
        try {
            localStorage.removeItem(this.storageKeyValue);
        } catch {
            // ignore
        }
        this.renderIdle(this.lastQuery);
        this.inputTarget.focus();
    }

    // ── rendering ───────────────────────────────────────────────────────

    beginRender() {
        this.resultsTarget.replaceChildren();
        this.options = [];
        this.activeIndex = -1;
        this.inputTarget.removeAttribute('aria-activedescendant');
    }

    finishRender(statusText) {
        this.inputTarget.setAttribute('aria-expanded', this.options.length ? 'true' : 'false');
        this.statusTarget.textContent = statusText;
        if (this.options.length) this.setActive(0, false);
        this.bodyTarget.scrollTop = 0;
    }

    renderIdle(query) {
        this.beginRender();
        this.renderedQuery = query;
        const recents = this.loadRecents();
        const pages = query ? this.matchPages(query) : [];

        if (pages.length) {
            this.appendGroup('Stránky', pages.map((hit) => ({ kind: 'hit', hit })), query);
        }

        if (!query && recents.queries.length) {
            const group = this.appendGroup('Poslední hledání', recents.queries.map((q) => ({ kind: 'query', query: q })), '', {
                label: 'Vymazat historii',
                handler: () => this.clearRecents(),
            });
            group.classList.add('pb-1');
        }

        if (!query && recents.items.length) {
            this.appendGroup('Naposledy otevřené', recents.items.map((hit) => ({ kind: 'recent', hit })), '',
                recents.queries.length ? null : { label: 'Vymazat historii', handler: () => this.clearRecents() });
        }

        if (!this.options.length) {
            this.resultsTarget.appendChild(this.renderTips(query.length > 0 && query.length < MIN_QUERY_LENGTH));
        }

        this.finishRender('');
    }

    renderResults(query, data, pending = false) {
        this.beginRender();
        const groups = Array.isArray(data.groups) ? data.groups : [];

        for (const group of groups) {
            const entries = group.hits.map((hit) => ({ kind: 'hit', hit }));
            if (group.moreUrl) {
                entries.push({
                    kind: 'more',
                    hit: {
                        type: 'more',
                        title: 'Otevřít v seznamu',
                        subtitle: `Všechny výsledky pro „${query}“`,
                        url: group.moreUrl,
                    },
                });
            }
            this.appendGroup(group.label, entries, query, null, { shown: group.hits.length, total: group.total ?? group.hits.length });
        }

        const pages = this.matchPages(query);
        if (pages.length) {
            this.appendGroup('Stránky', pages.map((hit) => ({ kind: 'hit', hit })), query);
        }

        if (!this.options.length && !pending) {
            this.resultsTarget.appendChild(this.renderEmpty(query));
        } else if (!this.options.length && pending) {
            this.resultsTarget.appendChild(el('p', 'px-6 py-10 text-center text-sm text-gray-400', 'Hledám…'));
        }

        const count = this.options.length;
        this.finishRender(pending ? '' : (count ? `Nalezeno ${count} výsledků.` : 'Nic nenalezeno.'));

        if (!pending) {
            this.renderedQuery = query;
            const enter = this.pendingEnter;
            if (enter && enter.query === query) {
                this.pendingEnter = null;
                if (this.options[0]) this.activate(this.options[0], enter.newTab);
            }
        }
    }

    renderError(query, sessionExpired) {
        this.beginRender();
        this.renderedQuery = null;
        this.pendingEnter = null;
        const box = el('div', 'px-6 py-10 text-center');
        box.appendChild(el('p', 'text-sm font-medium text-gray-900',
            sessionExpired ? 'Vaše přihlášení vypršelo.' : 'Hledání se nepodařilo.'));
        if (sessionExpired) {
            const link = el('a', 'mt-3 inline-flex btn btn-primary btn-sm', 'Přihlásit se znovu');
            link.href = window.location.href;
            box.appendChild(link);
        } else {
            const retry = el('button', 'mt-3 btn btn-secondary btn-sm', 'Zkusit znovu');
            retry.type = 'button';
            retry.addEventListener('click', () => {
                this.fetchResults(query);
                this.inputTarget.focus();
            });
            box.appendChild(retry);
        }
        this.resultsTarget.appendChild(box);
        this.finishRender(sessionExpired ? 'Přihlášení vypršelo.' : 'Hledání se nepodařilo.');
    }

    renderEmpty(query) {
        const box = el('div', 'px-6 py-10 text-center');
        const title = el('p', 'text-sm font-medium text-gray-900');
        title.append('Nic jsme nenašli pro „', el('span', 'break-all', query), '“');
        box.appendChild(title);
        box.appendChild(el('p', 'mt-1 text-sm text-gray-500',
            'Zkuste číslo objednávky nebo smlouvy (např. 01A090D2), VS, číslo jednotky, příjmení, e-mail, telefon — nebo vložte odkaz z adresního řádku.'));
        return box;
    }

    renderTips(tooShort) {
        const box = el('div', 'px-6 py-8 sm:py-10 text-center');
        if (tooShort) {
            box.appendChild(el('p', 'text-sm text-gray-500', 'Pište dál — hledáme od 2 znaků.'));
            return box;
        }
        box.appendChild(el('p', 'text-sm font-medium text-gray-900', 'Co hledáte?'));
        box.appendChild(el('p', 'mt-1 text-sm text-gray-500', 'Hledat můžete podle:'));
        const chips = el('div', 'mt-3 flex flex-wrap justify-center gap-1.5');
        for (const label of ['číslo objednávky', 'číslo smlouvy', 'variabilní symbol', 'číslo faktury', 'číslo jednotky', 'jméno / firma', 'e-mail', 'telefon', 'IČO', 'pobočka', 'vložené ID nebo odkaz']) {
            chips.appendChild(el('span', 'inline-flex items-center rounded-full bg-gray-100 px-2.5 py-1 text-xs text-gray-600', label));
        }
        box.appendChild(chips);
        return box;
    }

    matchPages(query) {
        const tokens = fold(query).split(' ').filter(Boolean);
        if (!tokens.length) return [];
        return this.pagesValue
            .filter((page) => {
                const haystack = fold(`${page.label} ${page.keywords ?? ''}`);
                return tokens.every((t) => haystack.includes(t));
            })
            .slice(0, MAX_PAGE_HITS)
            .map((page) => ({ type: 'page', title: page.label, subtitle: null, url: page.url }));
    }

    appendGroup(label, entries, query, action = null, counts = null) {
        const section = el('div', 'py-2');
        section.setAttribute('role', 'presentation');

        const header = el('div', 'flex items-center justify-between px-5 pt-1 pb-1.5');
        const headingId = `global-search-group-${this.resultsTarget.children.length}`;
        const heading = el('p', 'text-[0.7rem] font-semibold uppercase tracking-wider text-gray-400', label);
        heading.id = headingId;
        if (counts && counts.total > counts.shown) {
            heading.appendChild(el('span', 'ml-1.5 normal-case tracking-normal font-normal text-gray-400', `${counts.shown} z ${counts.total}`));
        }
        header.appendChild(heading);
        if (action) {
            const button = el('button', 'text-xs text-gray-400 hover:text-gray-700 hover:underline focus:outline-none focus-visible:underline', action.label);
            button.type = 'button';
            button.tabIndex = -1;
            button.addEventListener('mousedown', (e) => e.preventDefault());
            button.addEventListener('click', action.handler);
            header.appendChild(button);
        }
        section.appendChild(header);

        const list = el('div');
        list.setAttribute('role', 'group');
        list.setAttribute('aria-labelledby', headingId);
        for (const entry of entries) {
            list.appendChild(this.renderOption(entry, query));
        }
        section.appendChild(list);
        this.resultsTarget.appendChild(section);
        return section;
    }

    renderOption(entry, query) {
        const index = this.options.length;
        const isQuery = entry.kind === 'query';
        const isMore = entry.kind === 'more';
        const hit = isQuery ? { type: 'query', title: entry.query, url: null } : entry.hit;
        // Labels of the "open in list" row are ours, not data — don't mark them.
        const markQuery = isMore ? '' : query;

        const option = el(isQuery ? 'div' : 'a', 'global-search-option group');
        option.id = `global-search-option-${index}`;
        option.setAttribute('role', 'option');
        option.setAttribute('aria-selected', 'false');
        option.tabIndex = -1;

        const iconBox = el('span', `flex-shrink-0 h-9 w-9 rounded-lg flex items-center justify-center ${ICON_TONES[hit.type] ?? ICON_TONES.page}`);
        iconBox.appendChild(icon(ICONS[hit.type] ? hit.type : 'page', 'h-5 w-5'));
        option.appendChild(iconBox);

        const text = el('span', 'flex-1 min-w-0');
        const titleRow = el('span', 'flex flex-wrap items-center gap-x-2 gap-y-1 min-w-0');
        const title = el('span', 'truncate text-sm font-medium text-gray-900');
        this.highlight(title, hit.title, markQuery);
        titleRow.appendChild(title);
        const pill = (label, tone) => el('span',
            `flex-shrink-0 inline-flex items-center rounded-md px-1.5 py-0.5 text-[0.7rem] font-medium ring-1 ring-inset whitespace-nowrap ${BADGE_TONES[tone] ?? BADGE_TONES.gray}`,
            label);
        if (hit.badge) {
            const badge = pill(hit.badge, hit.tone);
            if (hit.badgeTitle) badge.title = hit.badgeTitle;
            titleRow.appendChild(badge);
        }
        // Extra flags (debt, overdue, …) — same as the order list badges.
        for (const flag of hit.flags ?? []) {
            titleRow.appendChild(pill(flag.label, flag.tone));
        }
        text.appendChild(titleRow);

        if (hit.subtitle) {
            const subtitle = el('span', 'block truncate text-xs text-gray-500 mt-0.5');
            this.highlight(subtitle, hit.subtitle, markQuery);
            text.appendChild(subtitle);
        }
        if (hit.meta) {
            const meta = el('span', 'block truncate text-xs text-gray-400 mt-0.5 tabular-nums');
            this.highlight(meta, hit.meta, markQuery);
            text.appendChild(meta);
        }
        option.appendChild(text);

        const enter = el('span', 'hidden sm:group-aria-selected:flex flex-shrink-0 items-center text-gray-400');
        enter.appendChild(icon('enter', 'h-4 w-4'));
        option.appendChild(enter);

        // Highlight the matched word on the opened page too (server hits only —
        // pages / "open in list" rows have no matched data to point at).
        let href = null;
        if (!isQuery) {
            const word = entry.kind === 'hit' && hit.type !== 'page' ? this.matchedWord(text) : null;
            href = withTextFragment(hit.url, word);
            option.href = href;
        }

        const record = isQuery ? { el: option, kind: 'query', query: entry.query } : { el: option, kind: entry.kind, hit, href };
        option.addEventListener('mousemove', () => {
            if (this.activeIndex !== index) this.setActive(index, false);
        });
        // Keep focus in the input so typing continues seamlessly.
        option.addEventListener('mousedown', (e) => e.preventDefault());
        option.addEventListener('click', (event) => {
            if (isQuery) {
                event.preventDefault();
                this.activate(record);
                return;
            }
            // Let the browser handle the navigation itself (also middle / ⌘-click).
            this.remember(record);
        });
        option.addEventListener('auxclick', () => { if (!isQuery) this.remember(record); });

        this.options.push(record);
        return option;
    }

    /**
     * The whole word around the first <mark> in `container` — text fragments
     * only match at word boundaries, so a typed "nov" must point at "Novák".
     */
    matchedWord(container) {
        const mark = container.querySelector('mark');
        if (!mark) return null;
        const line = mark.parentNode.textContent;
        let offset = 0;
        for (const node of mark.parentNode.childNodes) {
            if (node === mark) break;
            offset += node.textContent.length;
        }
        const isBoundary = (ch) => /[\s·,;:()„“"]/.test(ch);
        let start = offset;
        let end = offset + mark.textContent.length;
        while (start > 0 && !isBoundary(line[start - 1])) start--;
        while (end < line.length && !isBoundary(line[end])) end++;
        const word = line.slice(start, end).trim();
        return word.length >= 2 ? word : null;
    }

    /** Appends `value` to `node`, wrapping each search token occurrence in <mark>. */
    highlight(node, value, query) {
        const tokens = searchTokens(query).sort((a, b) => b.length - a.length);
        if (!tokens.length) {
            node.textContent = value;
            return;
        }
        const chars = [...value];
        const folded = fold(value);
        const foldedChars = [...folded];
        if (foldedChars.length !== chars.length) {
            node.textContent = value;
            return;
        }
        const marked = new Array(chars.length).fill(false);
        const foldedStr = foldedChars.join('');
        for (const token of tokens) {
            let from = 0;
            for (;;) {
                const at = foldedStr.indexOf(token, from);
                if (at === -1) break;
                // indexOf works in UTF-16 units; map back to code point index.
                const start = [...foldedStr.slice(0, at)].length;
                const len = [...token].length;
                for (let i = start; i < start + len; i++) marked[i] = true;
                from = at + token.length;
            }
        }
        let buffer = '';
        let inMark = false;
        const flush = () => {
            if (!buffer) return;
            node.appendChild(inMark ? el('mark', '', buffer) : document.createTextNode(buffer));
            buffer = '';
        };
        chars.forEach((ch, i) => {
            if (marked[i] !== inMark) {
                flush();
                inMark = marked[i];
            }
            buffer += ch;
        });
        flush();
    }
}
