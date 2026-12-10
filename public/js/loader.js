// Fingerprint-scan loading animation, used everywhere something is waiting.
// The markup comes from <template id="fpLoaderTpl"> (resources/views/components/loader.blade.php).
const Loader = (() => {
    const tpl = () => document.getElementById('fpLoaderTpl');

    /** A loader element with a visible label. size: xs | sm | md | lg */
    function element(label = 'Loading…', size = 'md') {
        const t = tpl();
        if (!t) {
            const s = document.createElement('span');
            s.textContent = label;
            return s;
        }
        const el = t.content.firstElementChild.cloneNode(true);
        el.className = `fp-loader fp-${size}`;
        el.querySelector('.fp-label').textContent = label;
        return el;
    }

    /** The same loader as an HTML string, for code that builds markup. */
    function markup(label, size) {
        return element(label, size).outerHTML;
    }

    /** Small fingerprint for inside a button; the button text stays the label. */
    function icon() {
        const el = element('', 'xs');
        el.removeAttribute('role');
        el.setAttribute('aria-hidden', 'true');
        el.querySelector('.fp-label').remove();
        return el;
    }

    /**
     * Shows the loader in a button. Returns a function that puts the button back.
     * disable: true for buttons that run fetch(); submit buttons stay enabled so the
     * browser still sends their name/value, and a second click is blocked instead.
     */
    function button(btn, text, { disable = false } = {}) {
        if (!btn || btn.classList.contains('is-busy')) return () => {};
        const html = btn.innerHTML;
        const wasDisabled = btn.disabled;
        const label = text || btn.dataset.busyText || btn.textContent.trim();
        btn.replaceChildren(icon(), document.createTextNode(label));
        btn.classList.add('is-busy');
        btn.setAttribute('aria-busy', 'true');
        if (disable) btn.disabled = true;
        const restore = () => {
            btn.innerHTML = html;
            btn.classList.remove('is-busy');
            btn.removeAttribute('aria-busy');
            btn.disabled = wasDisabled;
        };
        btn._loaderRestore = restore;
        return restore;
    }

    // ---------- Page loading: bar across the top, and a full overlay for long jobs ----------
    let bar, overlay;

    function page() {
        if (!bar) {
            bar = document.createElement('div');
            bar.className = 'page-loader';
            bar.setAttribute('aria-hidden', 'true');
            document.body.appendChild(bar);
        }
        bar.classList.remove('is-done');
        bar.classList.add('is-active');
    }

    function block(label = 'Working…', hint = '') {
        page();
        if (!overlay) {
            overlay = document.createElement('div');
            overlay.className = 'loader-overlay';
            document.body.appendChild(overlay);
        }
        overlay.replaceChildren(element(label, 'lg'));
        if (hint) {
            const p = document.createElement('p');
            p.className = 'loader-hint';
            p.textContent = hint;
            overlay.appendChild(p);
        }
        overlay.classList.add('is-active');
    }

    function done() {
        if (bar) {
            bar.classList.remove('is-active');
            bar.classList.add('is-done');
        }
        overlay?.classList.remove('is-active');
        document.querySelectorAll('.is-busy').forEach(b => b._loaderRestore?.());
        document.querySelectorAll('form[data-busy]').forEach(f => delete f.dataset.busy);
    }

    // ---------- Automatic: every form submit and page link ----------
    function onSubmit(e) {
        const form = e.target;
        if (!(form instanceof HTMLFormElement) || form.hasAttribute('data-no-loader')) return;
        const submitter = e.submitter;
        const method = (submitter?.getAttribute('formmethod') || form.getAttribute('method') || 'get').toLowerCase();
        if (method === 'dialog' || (submitter?.getAttribute('formtarget') || form.target) === '_blank') return;
        if (e.defaultPrevented) return;   // a confirm() was cancelled, or a script took over

        if (form.dataset.busy) {           // stop double submits
            e.preventDefault();
            return;
        }
        form.dataset.busy = '1';
        const btn = submitter || form.querySelector('button[type="submit"], button:not([type])');
        button(btn);
        if (form.dataset.loader === 'overlay') {
            block(form.dataset.loaderText || 'Working…', form.dataset.loaderHint || '');
        } else {
            page();
        }
    }

    function onClick(e) {
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        const a = e.target.closest?.('a[href]');
        if (!a || a.target && a.target !== '_self' || a.hasAttribute('download')) return;
        const url = new URL(a.href, location.href);
        if (url.origin !== location.origin || !/^https?:$/.test(url.protocol)) return;
        if (url.pathname === location.pathname && url.search === location.search && url.hash) return;

        if (a.dataset.loader === 'download') {
            // Downloads keep the page open, so show the loader briefly instead
            const restore = button(a, a.dataset.busyText || 'Preparing…');
            setTimeout(restore, 2500);
            return;
        }
        if (a.hasAttribute('data-no-loader')) return;
        page();
    }

    document.addEventListener('submit', onSubmit);
    document.addEventListener('click', onClick);

    // form.submit() from scripts skips the submit event; show the bar for those too
    const nativeSubmit = HTMLFormElement.prototype.submit;
    HTMLFormElement.prototype.submit = function () {
        if (!this.hasAttribute('data-no-loader')) page();
        return nativeSubmit.call(this);
    };

    // Coming back with the browser's Back button restores the old page as it was
    window.addEventListener('pageshow', e => { if (e.persisted) done(); });

    return { element, markup, button, page, block, done };
})();
