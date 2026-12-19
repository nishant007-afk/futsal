/* GoalSpace module: small shared UI (bookings search, promo copy, review helpful).
   Loaded on every page via footer after core.js. */
document.addEventListener('DOMContentLoaded', function () {
    /* Live search on bookings lists (filters .mbooking cards via data-search) */
    function wireBookingsSearch(inputId, clearId) {
        const input = document.getElementById(inputId);
        if (!input) return;
        const clearBtn = document.getElementById(clearId);
        const grid = document.querySelector('.mbookings');
        if (!grid) return;
        const items = grid.querySelectorAll('.mbooking');
        let filterTimer = null;
        function filter() {
            const q = (input.value || '').toLowerCase().trim();
            if (!q) { items.forEach(function (c) { c.style.display = ''; }); return; }
            items.forEach(function (card) {
                const txt = (card.getAttribute('data-search') || '').toLowerCase();
                card.style.display = txt.indexOf(q) === -1 ? 'none' : '';
            });
        }
        input.addEventListener('input', function () {
            clearTimeout(filterTimer);
            filterTimer = setTimeout(filter, 300);
        });
        if (clearBtn) {
            clearBtn.addEventListener('click', function () {
                clearTimeout(filterTimer);
                input.value = '';
                filter();
                input.focus();
            });
        }
    }
    wireBookingsSearch('managerSearch', 'managerClear');
    wireBookingsSearch('adminSearch', 'adminClear');

    /* Manager Bookings inline search clear & toolbar reset */
    const mgrSearch = document.getElementById('managerSearch');
    const mgrSearchClear = document.getElementById('managerSearchClear');
    if (mgrSearch && mgrSearchClear) {
        mgrSearch.addEventListener('input', function () {
            mgrSearchClear.style.display = this.value.trim().length > 0 ? 'inline-flex' : 'none';
        });
        mgrSearchClear.addEventListener('click', function () {
            mgrSearch.value = '';
            mgrSearchClear.style.display = 'none';
            mgrSearch.dispatchEvent(new Event('input', { bubbles: true }));
            mgrSearch.focus();
        });
    }

    const mgrResetLink = document.getElementById('managerClear');
    if (mgrResetLink) {
        mgrResetLink.addEventListener('click', function () {
            const form = mgrResetLink.closest('form') || document.querySelector('.courts-search');
            if (form) {
                const s = document.getElementById('managerSearch');
                if (s) { s.value = ''; }
                const sc = document.getElementById('managerSearchClear');
                if (sc) { sc.style.display = 'none'; }
                const d = document.getElementById('fDate');
                if (d) {
                    const now = new Date();
                    const y = now.getFullYear();
                    const m = String(now.getMonth() + 1).padStart(2, '0');
                    const day = String(now.getDate()).padStart(2, '0');
                    d.value = d.getAttribute('data-today') || (y + '-' + m + '-' + day);
                }
                const g = document.getElementById('fGround');
                if (g) { g.selectedIndex = 0; }
                const st = document.getElementById('fStatus');
                if (st) { st.selectedIndex = 0; }
                const p = document.getElementById('fPayment');
                if (p) { p.selectedIndex = 0; }
                form.querySelectorAll('.gs-select').forEach(function (gs) {
                    const sel = gs.parentElement ? gs.parentElement.querySelector('select') : null;
                    const lbl = gs.querySelector('.gs-select-label');
                    if (sel && lbl && sel.options[0]) {
                        lbl.textContent = sel.options[0].text;
                    }
                });
            }
        });
    }

    /* Promo code badge copy-to-clipboard */
    document.querySelectorAll('.promo-code-badge').forEach(function (badge) {
        badge.addEventListener('click', function () {
            const code = badge.getAttribute('data-code');
            if (!code) return;
            navigator.clipboard.writeText(code).then(function () {
                const orig = badge.textContent;
                badge.textContent = 'Copied!';
                badge.style.background = 'var(--brand)';
                badge.style.color = '#fff';
                if (window.GoalSpace && window.GoalSpace.toast) {
                    window.GoalSpace.toast({ type: 'success', message: 'Promo code ' + code + ' copied to clipboard!' });
                }
                setTimeout(function () {
                    badge.textContent = orig;
                    badge.style.background = '';
                    badge.style.color = '';
                }, 1200);
            });
        });
    });
    /* end promo badges */

    /* Review helpful / not helpful voting */
    document.addEventListener('click', function (e) {
        const btn = e.target.closest('.helpful-btn');
        if (!btn) return;
        const group = btn.closest('.review-helpful-actions');
        if (!group || btn.disabled) return;

        const reviewId = group.dataset.review;
        const voteType = btn.dataset.vote || 'helpful';
        const csrfToken = document.body.dataset.csrf || '';

        const buttons = group.querySelectorAll('.helpful-btn');
        buttons.forEach(function (b) { b.disabled = true; });

        const fd = new FormData();
        fd.append('review_id', reviewId);
        fd.append('vote_type', voteType);
        fd.append('csrf_token', csrfToken);

        const baseUrl = document.body.dataset.base || '';
        const url = (baseUrl ? baseUrl + '/' : '') + 'ajax/review_helpful.php';

        fetch(url, {
            method: 'POST',
            body: fd,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (data.ok) {
                btn.classList.add('helped');
                buttons.forEach(function (b) { b.disabled = true; });

                const hCountEl = group.querySelector('[data-vote="helpful"] .helpful-count');
                if (hCountEl && typeof data.helpful_count === 'number') {
                    if (data.helpful_count > 0) {
                        hCountEl.textContent = data.helpful_count;
                        hCountEl.style.display = '';
                    } else {
                        hCountEl.textContent = '';
                        hCountEl.style.display = 'none';
                    }
                }

                const nhCountEl = group.querySelector('[data-vote="not_helpful"] .helpful-count');
                if (nhCountEl && typeof data.not_helpful_count === 'number') {
                    if (data.not_helpful_count > 0) {
                        nhCountEl.textContent = data.not_helpful_count;
                        nhCountEl.style.display = '';
                    } else {
                        nhCountEl.textContent = '';
                        nhCountEl.style.display = 'none';
                    }
                }
            } else {
                buttons.forEach(function (b) { b.disabled = false; });
                if (window.GoalSpace && window.GoalSpace.toast) {
                    window.GoalSpace.toast({ type: 'error', message: data.error || 'Could not record your vote.' });
                } else if (typeof openErrorModal === 'function') {
                    openErrorModal(data.error || 'Could not vote', 'Feedback');
                }
            }
        })
        .catch(function () {
            buttons.forEach(function (b) { b.disabled = false; });
            if (window.GoalSpace && window.GoalSpace.toast) {
                window.GoalSpace.toast({ type: 'error', message: 'Network error. Please try again.' });
            }
        });
    });
    /* end review helpful */
});
