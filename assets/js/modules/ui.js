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
        function filter() {
            const q = (input.value || '').toLowerCase().trim();
            if (!q) { items.forEach(function (c) { c.style.display = ''; }); return; }
            items.forEach(function (card) {
                const txt = (card.getAttribute('data-search') || '').toLowerCase();
                card.style.display = txt.indexOf(q) === -1 ? 'none' : '';
            });
        }
        input.addEventListener('input', filter);
        if (clearBtn) {
            clearBtn.addEventListener('click', function () { input.value = ''; filter(); input.focus(); });
        }
    }
    wireBookingsSearch('managerSearch', 'managerClear');
    wireBookingsSearch('adminSearch', 'adminClear');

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
