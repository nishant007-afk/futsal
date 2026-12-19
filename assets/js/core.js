/* GoalSpace core.js
   Shared runtime loaded on every page: app loader, panels, modals,
   toasts, top bar, cookie consent, scroll helpers. Page-specific modules
   live in assets/js/modules/ and are loaded only where needed. */
/* Redirects land with #mainContent so the browser jumps to <main> on load
   (see redirect() in url_flash.php); that jump has already happened by the
   time this deferred script runs, so strip the hash back off the URL
   instead of leaving it appended for the whole session. Runs immediately
   (not just on DOMContentLoaded) and again on pageshow, so back/forward
   cache restores cannot resurrect it either. */
function stripMainContentHash() {
    if (window.location.hash === '#mainContent') {
        history.replaceState(null, '', window.location.pathname + window.location.search);
    }
}
stripMainContentHash();
window.addEventListener('pageshow', stripMainContentHash);
document.addEventListener('DOMContentLoaded', function () {
    stripMainContentHash();

    document.querySelectorAll('.has-error input, .has-error textarea, .has-error select').forEach(function (el) {
        el.setAttribute('aria-invalid', 'true');
    });

    const appLoader = document.getElementById('appLoader');
    function showLoader() {
        if (appLoader && !appLoader.classList.contains('active')) {
            appLoader.classList.add('active');
        }
    }
    function hideLoader() {
        if (appLoader) appLoader.classList.remove('active');
    }
    window.showLoader = showLoader;
    window.hideLoader = hideLoader;

    // Viewport-based lazy loading: only load images when the user scrolls near them
    function initLazyImages() {
        const lazyImgs = document.querySelectorAll('img.lazy-load[data-src]');
        if (!lazyImgs.length) return;
        if ('IntersectionObserver' in window) {
            const imgObserver = new IntersectionObserver(function (entries, observer) {
                entries.forEach(function (entry) {
                    if (entry.isIntersecting) {
                        const img = entry.target;
                        if (img.dataset.src) {
                            img.src = img.dataset.src;
                            img.removeAttribute('data-src');
                            img.classList.add('loaded');
                        }
                        observer.unobserve(img);
                    }
                });
            }, { rootMargin: '200px 0px' });
            lazyImgs.forEach(function (img) { imgObserver.observe(img); });
        } else {
            lazyImgs.forEach(function (img) {
                if (img.dataset.src) {
                    img.src = img.dataset.src;
                    img.removeAttribute('data-src');
                    img.classList.add('loaded');
                }
            });
        }
    }
    initLazyImages();
    window.initLazyImages = initLazyImages;

    const greetingEl = document.getElementById('greeting');
    function updateGreeting() {
        if (!greetingEl) return;
        const h = new Date().getHours();
        const g = h < 12 ? 'Good morning' : (h < 18 ? 'Good afternoon' : 'Good evening');
        if (greetingEl.textContent !== g) greetingEl.textContent = g;
    }
    updateGreeting();
    setInterval(updateGreeting, 60000);

    const navToggle = document.getElementById('navToggle');
    const mainNav = document.getElementById('mainNav');
    let setNavOpen = null;
    if (navToggle && mainNav) {
        let navLockY = 0;
        setNavOpen = function (open) {
            mainNav.classList.toggle('open', open);
            document.body.classList.toggle('nav-open', open);
            document.documentElement.classList.toggle('nav-open', open);
            document.body.classList.toggle('nav-locked', open);
            document.documentElement.classList.toggle('nav-locked', open);
            if (typeof syncPopupScrollLock === 'function') syncPopupScrollLock();
            navToggle.innerHTML = open ? '<i class="fa-solid fa-xmark"></i>' : '<i class="fa-solid fa-bars-staggered"></i>';
            if (open) {
                navLockY = window.scrollY;
                document.body.style.top = '-' + navLockY + 'px';
            } else {
                document.body.style.top = '';
                window.scrollTo(0, navLockY);
            }
        }
        navToggle.addEventListener('click', function (e) {
            e.stopPropagation();
            if (bellWrap && bellWrap.classList.contains('open')) bellWrap.classList.remove('open');
            if (profileWrap && profileWrap.classList.contains('open')) {
                profileWrap.classList.remove('open');
                if (profileBtn) profileBtn.setAttribute('aria-expanded', 'false');
            }
            if (typeof refreshPanelBackdrop === 'function') refreshPanelBackdrop();
            setNavOpen(!mainNav.classList.contains('open'));
        });
        document.addEventListener('click', function (e) {
            if (mainNav.classList.contains('open') && !mainNav.contains(e.target) && e.target !== navToggle) {
                setNavOpen(false);
            }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && mainNav.classList.contains('open')) setNavOpen(false);
        });
    }

    /* ---- Desktop sidebar collapse (icon rail when collapsed) ---- */
    const sidebarToggle = document.getElementById('sidebarToggle');
    const SIDEBAR_KEY = 'goalspace-sidebar-collapsed';
    function sidebarIsDesktop() {
        return window.matchMedia ? matchMedia('(min-width: 821px)').matches : window.innerWidth >= 821;
    }
    function applySidebarCollapsed(collapsed) {
        document.documentElement.classList.toggle('sidebar-collapsed', collapsed);
        if (sidebarToggle) {
            sidebarToggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
            sidebarToggle.setAttribute('aria-label', collapsed ? 'Expand sidebar' : 'Collapse sidebar');
            const icon = sidebarToggle.querySelector('i');
            if (icon) {
                icon.className = collapsed ? 'fa-solid fa-bars-staggered' : 'fa-solid fa-angles-left';
            }
        }
        const navLinks = mainNav ? mainNav.querySelectorAll('a[href]') : [];
        navLinks.forEach(function (a) {
            const label = (a.getAttribute('data-label') || '').trim() || a.textContent.trim();
            a.setAttribute('data-label', label);
            if (collapsed) { a.setAttribute('title', label); } else { a.removeAttribute('title'); }
        });
        try { localStorage.setItem(SIDEBAR_KEY, collapsed ? '1' : '0'); } catch (e) { /* ignore */ }
    }
    if (sidebarToggle) {
        let savedCollapsed = false;
        try { savedCollapsed = localStorage.getItem(SIDEBAR_KEY) === '1'; } catch (e) { /* ignore */ }
        if (sidebarIsDesktop()) { applySidebarCollapsed(savedCollapsed); }
        sidebarToggle.addEventListener('click', function (e) {
            e.stopPropagation();
            applySidebarCollapsed(!document.documentElement.classList.contains('sidebar-collapsed'));
        });
    }

    function refreshPanelBackdrop() {
        const anyOpen = !!(bellWrap && bellWrap.classList.contains('open')) || !!(profileWrap && profileWrap.classList.contains('open'));
        document.body.classList.toggle('panel-open', anyOpen);
        document.documentElement.classList.toggle('panel-open', anyOpen);
        if (typeof syncPopupScrollLock === 'function') syncPopupScrollLock();
    }

    const bellBtn = document.getElementById('bellBtn');
    const bellWrap = document.getElementById('bellWrap');
    if (bellBtn && bellWrap) {
        bellBtn.addEventListener('click', function (e) {
            e.stopPropagation();
            if (setNavOpen && mainNav && mainNav.classList.contains('open')) setNavOpen(false);
            if (profileWrap && profileWrap.classList.contains('open')) {
                profileWrap.classList.remove('open');
                if (profileBtn) profileBtn.setAttribute('aria-expanded', 'false');
            }
            document.querySelectorAll('[data-adm-toggle]').forEach(function (b) {
                b.setAttribute('aria-expanded', 'false');
                const m = document.getElementById(b.getAttribute('aria-controls'));
                if (m) m.classList.remove('is-open');
            });
            document.querySelectorAll('.dmn-drop.open').forEach(function (d) {
                d.classList.remove('open');
                const b = d.querySelector('.dmn-drop-btn');
                if (b) b.setAttribute('aria-expanded', 'false');
            });
            bellWrap.classList.toggle('open');
            refreshPanelBackdrop();
        });
        document.addEventListener('click', function (e) {
            if (!bellWrap.contains(e.target)) { bellWrap.classList.remove('open'); refreshPanelBackdrop(); }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && bellWrap.classList.contains('open')) { bellWrap.classList.remove('open'); refreshPanelBackdrop(); }
        });
    }

    const profileBtn = document.getElementById('profileBtn');
    const profileWrap = document.getElementById('profileWrap');
    if (profileBtn && profileWrap) {
        profileBtn.addEventListener('click', function (e) {
            e.stopPropagation();
            if (setNavOpen && mainNav && mainNav.classList.contains('open')) setNavOpen(false);
            if (bellWrap && bellWrap.classList.contains('open')) bellWrap.classList.remove('open');
            document.querySelectorAll('[data-adm-toggle]').forEach(function (b) {
                b.setAttribute('aria-expanded', 'false');
                const m = document.getElementById(b.getAttribute('aria-controls'));
                if (m) m.classList.remove('is-open');
            });
            document.querySelectorAll('.dmn-drop.open').forEach(function (d) {
                d.classList.remove('open');
                const b = d.querySelector('.dmn-drop-btn');
                if (b) b.setAttribute('aria-expanded', 'false');
            });
            profileWrap.classList.toggle('open');
            profileBtn.setAttribute('aria-expanded', profileWrap.classList.contains('open') ? 'true' : 'false');
            refreshPanelBackdrop();
        });
        document.addEventListener('click', function (e) {
            if (!profileWrap.contains(e.target)) {
                profileWrap.classList.remove('open');
                profileBtn.setAttribute('aria-expanded', 'false');
                refreshPanelBackdrop();
            }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                profileWrap.classList.remove('open');
                profileBtn.setAttribute('aria-expanded', 'false');
                refreshPanelBackdrop();
            }
        });
    }

    /* ---- Desktop navbar dropdown (.dmn-drop) ---- */
    document.querySelectorAll('.dmn-drop').forEach(function (drop) {
        const btn = drop.querySelector('.dmn-drop-btn');
        if (!btn) return;
        btn.addEventListener('click', function (e) {
            e.stopPropagation();
            const wasOpen = drop.classList.contains('open');
            document.querySelectorAll('.dmn-drop.open').forEach(function (d) {
                d.classList.remove('open');
                const b = d.querySelector('.dmn-drop-btn');
                if (b) b.setAttribute('aria-expanded', 'false');
            });
            document.querySelectorAll('[data-adm-toggle]').forEach(function (b) {
                b.setAttribute('aria-expanded', 'false');
                const m = document.getElementById(b.getAttribute('aria-controls'));
                if (m) m.classList.remove('is-open');
            });
            if (bellWrap && bellWrap.classList.contains('open')) { bellWrap.classList.remove('open'); refreshPanelBackdrop(); }
            if (profileWrap && profileWrap.classList.contains('open')) { profileWrap.classList.remove('open'); if (profileBtn) profileBtn.setAttribute('aria-expanded', 'false'); refreshPanelBackdrop(); }
            if (!wasOpen) {
                drop.classList.add('open');
                btn.setAttribute('aria-expanded', 'true');
            }
        });
    });
    document.addEventListener('click', function (e) {
        if (!e.target.closest('.dmn-drop')) {
            document.querySelectorAll('.dmn-drop.open').forEach(function (d) {
                d.classList.remove('open');
                const b = d.querySelector('.dmn-drop-btn');
                if (b) b.setAttribute('aria-expanded', 'false');
            });
        }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            document.querySelectorAll('.dmn-drop.open').forEach(function (d) {
                d.classList.remove('open');
                const b = d.querySelector('.dmn-drop-btn');
                if (b) b.setAttribute('aria-expanded', 'false');
            });
        }
    });

    /* ---- Admin top navigation dropdowns (data-adm-toggle) ---- */
    const admButtons = Array.prototype.slice.call(document.querySelectorAll('[data-adm-toggle]'));
    if (admButtons.length) {
        const menuFor = function (btn) { return document.getElementById(btn.getAttribute('aria-controls')); };
        const isOpen = function (btn) { return btn.getAttribute('aria-expanded') === 'true'; };
        const setOpen = function (btn, open) {
            const menu = menuFor(btn);
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
            if (menu) menu.classList.toggle('is-open', open);
            const item = btn.closest('.adm-nav-item');
            if (item) item.classList.toggle('is-open', open);
        };
        const closeAll = function (except) {
            admButtons.forEach(function (b) { if (b !== except) setOpen(b, false); });
        };
        admButtons.forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                e.stopPropagation();
                const open = !isOpen(btn);
                closeAll(btn);
                setOpen(btn, open);
                if (open) {
                    if (bellWrap && bellWrap.classList.contains('open')) { bellWrap.classList.remove('open'); refreshPanelBackdrop(); }
                    if (profileWrap && profileWrap.classList.contains('open')) { profileWrap.classList.remove('open'); if (profileBtn) profileBtn.setAttribute('aria-expanded', 'false'); refreshPanelBackdrop(); }
                    document.querySelectorAll('.dmn-drop.open').forEach(function (d) {
                        d.classList.remove('open');
                        const b = d.querySelector('.dmn-drop-btn');
                        if (b) b.setAttribute('aria-expanded', 'false');
                    });
                }
            });
            btn.addEventListener('keydown', function (e) {
                if (e.key === 'Escape') { setOpen(btn, false); return; }
                if (e.key !== 'ArrowDown') return;
                e.preventDefault();
                closeAll(btn);
                setOpen(btn, true);
                const menu = menuFor(btn);
                const first = menu && menu.querySelector('.adm-nav-link');
                if (first) first.focus();
            });
        });
        document.addEventListener('click', function (e) {
            if (e.target.closest && e.target.closest('.adm-nav-link')) {
                closeAll(null);
                return;
            }
            if (e.target.closest && e.target.closest('.adm-nav')) return;
            closeAll(null);
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                closeAll(null);
            }
        });
    }

    /* ---- Bottom-nav "More" overflow menu & bottom sheet (manager & admin) ---- */
    const bnMoreBtn = document.getElementById('bnMoreBtn');
    const bnMoreOverlay = document.getElementById('bnMoreOverlay');
    const bnMorePanel = document.getElementById('bnMorePanel');
    const bnMoreClose = document.getElementById('bnMoreClose');
    const bnMoreScrim = document.getElementById('bnMoreScrim');

    if (bnMoreBtn && (bnMoreOverlay || bnMorePanel)) {
        const overlay = bnMoreOverlay || bnMorePanel;
        let isClosing = false;

        function openMoreMenu() {
            if (isClosing) return;
            overlay.hidden = false;
            if (bnMorePanel && bnMorePanel !== overlay) bnMorePanel.hidden = false;
            // Force reflow for smooth slide-up CSS transition
            void overlay.offsetHeight;
            overlay.classList.add('is-open');
            bnMoreBtn.setAttribute('aria-expanded', 'true');
            bnMoreBtn.classList.add('is-open');
            document.body.classList.add('bn-more-open');
        }

        function closeMoreMenu(focusBtn) {
            if (isClosing || overlay.hidden) return;
            isClosing = true;
            overlay.classList.remove('is-open');
            bnMoreBtn.setAttribute('aria-expanded', 'false');
            bnMoreBtn.classList.remove('is-open');
            document.body.classList.remove('bn-more-open');
            setTimeout(function () {
                overlay.hidden = true;
                if (bnMorePanel && bnMorePanel !== overlay) bnMorePanel.hidden = true;
                isClosing = false;
                if (focusBtn) {
                    try { bnMoreBtn.focus(); } catch (e) {}
                }
            }, 260);
        }

        bnMoreBtn.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (overlay.hidden || !overlay.classList.contains('is-open')) {
                openMoreMenu();
            } else {
                closeMoreMenu(false);
            }
        });

        if (bnMoreClose) {
            bnMoreClose.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                closeMoreMenu(true);
            });
        }

        if (bnMoreScrim) {
            bnMoreScrim.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                closeMoreMenu(false);
            });
        }

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && !overlay.hidden && overlay.classList.contains('is-open')) {
                closeMoreMenu(true);
            }
        });

        overlay.querySelectorAll('.bn-more-item, a').forEach(function (link) {
            link.addEventListener('click', function () {
                closeMoreMenu(false);
            });
        });
    }

    const navDrop = document.querySelector('.nav-drop');
    if (navDrop) {
        const navDropLink = navDrop.querySelector('.nav-link');
        if (navDropLink) {
            navDropLink.addEventListener('click', function (e) {
                e.preventDefault();
                const wasOpen = navDrop.classList.contains('open');
                navDrop.classList.remove('open');
                if (!wasOpen) navDrop.classList.add('open');
            });
        }
        document.addEventListener('click', function (e) {
            if (!navDrop.contains(e.target)) navDrop.classList.remove('open');
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') navDrop.classList.remove('open');
        });
    }

    const siteHeader = document.querySelector('.site-header');
    const bottomNav = document.getElementById('bottomNav');
    if (siteHeader) {
        let lastY = window.scrollY;

        // Only treat scrolls that follow a real user gesture (wheel/touch/keyboard)
        // as "user is scrolling". Programmatic scrolls (in-page anchor links like
        // index.php#how, scroll restoration) must never hide the navigation.
        let lastUserScroll = 0;
        function markUserScroll() { lastUserScroll = Date.now(); }
        const scrollKeys = [' ', 'ArrowUp', 'ArrowDown', 'PageUp', 'PageDown', 'Home', 'End'];
        window.addEventListener('wheel', markUserScroll, { passive: true });
        window.addEventListener('touchmove', markUserScroll, { passive: true });
        window.addEventListener('keydown', function (e) {
            if (scrollKeys.indexOf(e.key) !== -1) markUserScroll();
        }, { passive: true });

        function isUserScrolling() {
            return Date.now() - lastUserScroll < 500;
        }
        function isCompactHeader() {
            return !window.matchMedia('(min-width: 821px)').matches;
        }
        function onScroll() {
            const y = Math.max(0, window.scrollY);
            const delta = y - lastY;
            if (y <= 80) {
                // At or near the top of the page (<= 80px), navbar must always stay revealed
                siteHeader.classList.remove('collapsed');
            } else if (delta > 6 && isUserScrolling()) {
                // scrolling down and past header -> hide top navbar only; keep bottom nav visible on mobile
                siteHeader.classList.add('collapsed');
                // mobile only: dismiss the slide-in nav drawer if open
                if (isCompactHeader() && mainNav && mainNav.classList.contains('open') && typeof setNavOpen === 'function') {
                    setNavOpen(false);
                    document.body.classList.remove('nav-open');
                }
            } else if (delta < -6 && isUserScrolling()) {
                // scrolling up -> reveal top navbar
                siteHeader.classList.remove('collapsed');
            }
            siteHeader.classList.toggle('scrolled', y > 12);
            lastY = y;
        }
        window.addEventListener('scroll', onScroll, { passive: true });

        /* Mobile: tap/click on a blank area toggles the top nav.
           If it is hidden, one tap reveals it; if revealed, one tap hides it. */
        document.addEventListener('click', function (e) {
            if (!window.matchMedia('(max-width: 820px)').matches) return;
            if (!bottomNav) return;
            if (Date.now() - lastUserScroll < 500) return;
            const t = e.target;
            if (!(t instanceof Element)) return;
            if (t.closest('.site-header') || t.closest('.bottom-nav') || t.closest('.card')) return;
            if (t.closest('a, button, input, textarea, select, label, [data-confirm], .otp-box')) return;
            if (t.closest('.toast, .modal, .popup-backdrop, .msg-backdrop, .msg-card, .cookie-banner, .drawer')) return;
            const hidden = siteHeader.classList.contains('collapsed');
            if (hidden) {
                hideTopBar();
                siteHeader.classList.remove('collapsed');
            } else {
                siteHeader.classList.add('collapsed');
            }
        });
    }

    /* ---- Mobile: hide the bottom nav while the keyboard is up ----
       The viewport uses interactive-widget=resizes-content, so when the keyboard
       opens the layout viewport shrinks and this position:fixed bottom bar rides up
       to sit on top of the keyboard. Rather than guess from input focus (which is
       unreliable: on Android you can dismiss the keyboard while the input keeps
       focus, so a focus-based approach leaves the bar stuck hidden), track the real
       keyboard via the visualViewport API. When the keyboard is up the visual
       viewport is shorter than the layout viewport; when it closes they equalize
       again and the bar returns. Desktop never shows this bar, and the height
       delta there is ~0, so it's a no-op off mobile. */
    /* Keyboard-open detection: while the virtual keyboard is ACTUALLY open
       on mobile, hide the fixed bottom navbar so it doesn't ride up over the
       keyboard. If the user merely points/focuses into an input but the virtual
       keyboard is NOT active, keep the bottom navbar visible. */
    (function () {
        function getBottomBars() {
            return document.querySelectorAll('.bottom-nav, .bp-sticky-bar');
        }

        function isTextFieldFocused() {
            const active = document.activeElement;
            if (!active) return false;
            const tag = (active.tagName || '').toLowerCase();
            if (tag === 'textarea' || active.isContentEditable) return true;
            if (tag === 'input') {
                const type = (active.type || 'text').toLowerCase();
                return !['checkbox', 'radio', 'button', 'submit', 'reset', 'file', 'color', 'image', 'range'].includes(type);
            }
            return false;
        }

        let maxSeenH = Math.max(
            window.innerHeight || 0,
            window.visualViewport ? window.visualViewport.height : 0,
            window.screen ? window.screen.height * 0.8 : 0
        );

        function updateBaseline() {
            if (!isTextFieldFocused()) {
                const cur = window.visualViewport ? window.visualViewport.height : window.innerHeight;
                if (cur > 300) {
                    maxSeenH = Math.max(maxSeenH, cur);
                }
            }
        }

        window.addEventListener('resize', function () {
            if (!isTextFieldFocused()) {
                updateBaseline();
            }
            checkKeyboard();
        });

        window.addEventListener('orientationchange', function () {
            setTimeout(function () {
                maxSeenH = Math.max(
                    window.innerHeight || 0,
                    window.visualViewport ? window.visualViewport.height : 0,
                    window.screen ? window.screen.height * 0.8 : 0
                );
                checkKeyboard();
            }, 350);
        });

        function hideNav() {
            document.body.classList.add('keyboard-open');
            getBottomBars().forEach(function (bar) {
                bar.classList.add('kb-open');
            });
        }

        function showNav() {
            document.body.classList.remove('keyboard-open');
            getBottomBars().forEach(function (bar) {
                bar.classList.remove('kb-open');
            });
        }

        function checkKeyboard() {
            // If no text field is focused, virtual keyboard is definitely NOT open
            if (!isTextFieldFocused()) {
                showNav();
                updateBaseline();
                return;
            }

            // 1. Explicit VirtualKeyboard API check (if supported and reporting open height)
            if (navigator.virtualKeyboard && navigator.virtualKeyboard.boundingRect) {
                if (navigator.virtualKeyboard.boundingRect.height > 50) {
                    hideNav();
                    return;
                }
            }

            const curH = window.visualViewport ? window.visualViewport.height : window.innerHeight;
            const screenH = window.screen ? window.screen.height : 0;
            const deltaMax = maxSeenH - curH;
            const deltaInner = window.innerHeight - curH;

            // Check if viewport height has shrunk due to on-screen keyboard:
            // a) Viewport is 130px+ smaller than the full uncompressed height
            // b) visualViewport is 100px+ smaller than innerHeight (iOS Safari)
            // c) On mobile phones (screen height >= 480), visible height is < 72% of screen height
            const isKeyboardActive = deltaMax >= 130 || deltaInner >= 100 || (screenH >= 480 && curH < screenH * 0.72);

            if (isKeyboardActive) {
                hideNav();
            } else {
                showNav();
                if (curH > maxSeenH) {
                    maxSeenH = curH;
                }
            }
        }

        if (window.visualViewport) {
            window.visualViewport.addEventListener('resize', checkKeyboard);
            window.visualViewport.addEventListener('scroll', checkKeyboard);
        }

        if (navigator.virtualKeyboard) {
            try {
                navigator.virtualKeyboard.addEventListener('geometrychange', checkKeyboard);
            } catch (err) {}
        }

        // When blurring / moving away from inputs
        document.addEventListener('focusout', function () {
            setTimeout(function () {
                checkKeyboard();
                updateBaseline();
            }, 80);
        }, true);

        // When tapping/focusing into an input: check as the keyboard slides up
        document.addEventListener('focusin', function () {
            [80, 200, 350, 500].forEach(function (delay) {
                setTimeout(checkKeyboard, delay);
            });
        }, true);
    })();

    /* ---- Pagination: reload from beginning properly (no scroll animation) ---- */
    if ('scrollRestoration' in history) {
        history.scrollRestoration = 'manual';
    }

    if (/[?&]page=\d+/.test(window.location.search)) {
        window.scrollTo(0, 0);
        document.documentElement.scrollTop = 0;
    }

    window.addEventListener('pageshow', function () {
        if (/[?&]page=\d+/.test(window.location.search)) {
            window.scrollTo(0, 0);
            document.documentElement.scrollTop = 0;
        }
    });

    document.addEventListener('click', function (e) {
        var a = e.target && e.target.closest && e.target.closest('a');
        if (!a || !a.href) return;
        var isPageLink = a.classList.contains('page-link') ||
            (a.closest && a.closest('.pagination')) ||
            (/[?&]page=\d+/.test(a.href) && a.origin === window.location.origin);
        if (isPageLink) {
            if ('scrollRestoration' in history) {
                history.scrollRestoration = 'manual';
            }
        }
    }, false);

    /* ---- Court card gallery: cover carousel with arrows & swipe ---- */
    function getCardGallery(card) {
        const gal = card.querySelector('.card-gallery');
        if (!gal) return null;
        const raw = gal.getAttribute('data-images') || '[]';
        if (!gal._imgs || gal._rawImages !== raw) {
            try { gal._imgs = JSON.parse(raw); } catch (err) { gal._imgs = []; }
            gal._rawImages = raw;
            if (typeof gal._idx !== 'number') gal._idx = 0;
        }
        return (gal._imgs && gal._imgs.length > 1) ? gal : null;
    }

    function preloadGallery(gal) {
        if (!gal || !gal._imgs || gal._preloaded) return;
        gal._preloaded = true;
        for (let i = 0; i < gal._imgs.length; i++) {
            const url = gal._imgs[i];
            if (url) {
                const im = new Image();
                im.src = url;
            }
        }
    }

    function setCardPhoto(card, i) {
        const gal = getCardGallery(card);
        if (!gal) return;
        const imgs = gal._imgs;
        const n = imgs.length;
        const idx = Math.min(Math.max(i, 0), n - 1);
        const cover = card.querySelector('.card-cover');
        if (cover && imgs[idx]) {
            cover.loading = 'eager';
            cover.src = imgs[idx];
        }
        gal._idx = idx;
        const cur = gal.querySelector('.gallery-counter-current');
        if (cur) cur.textContent = String(idx + 1);
        const prev = gal.querySelector('.card-gprev');
        const next = gal.querySelector('.card-gnext');
        if (prev) prev.hidden = (idx <= 0 || n <= 1);
        if (next) next.hidden = (idx >= n - 1 || n <= 1);
    }

    function stepCardPhoto(card, dir) {
        const gal = getCardGallery(card);
        if (!gal) return;
        setCardPhoto(card, (gal._idx || 0) + dir);
    }

    function finishCardSlide(card) {
        const gal = card.querySelector('.card-gallery');
        if (!gal) return;
        if (gal._tid) {
            clearTimeout(gal._tid);
            gal._tid = null;
        }
        const cover = card.querySelector('.card-cover');
        const comp = gal._companion;
        gal._companion = null;

        if (typeof gal._targetIdx === 'number' && gal._imgs && gal._imgs[gal._targetIdx]) {
            gal._idx = gal._targetIdx;
            delete gal._targetIdx;
            if (cover) {
                cover.src = gal._imgs[gal._idx];
            }
        }
        if (cover) {
            cover.style.setProperty('transition', 'none', 'important');
            cover.style.setProperty('transform', 'none', 'important');
            void cover.offsetWidth;
            cover.style.removeProperty('transition');
            cover.style.removeProperty('transform');
            cover.style.removeProperty('z-index');
            cover.style.removeProperty('will-change');
            cover.style.removeProperty('position');
        }
        if (comp && comp.parentNode) {
            comp.parentNode.removeChild(comp);
        }
        const n = gal._imgs ? gal._imgs.length : 1;
        const curIdx = gal._idx || 0;
        const cur = gal.querySelector('.gallery-counter-current');
        if (cur) cur.textContent = String(curIdx + 1);
        const prev = gal.querySelector('.card-gprev');
        const next = gal.querySelector('.card-gnext');
        if (prev) prev.hidden = (curIdx <= 0 || n <= 1);
        if (next) next.hidden = (curIdx >= n - 1 || n <= 1);
        gal._anim = false;
    }

    /* Arrow click slide: active photo slides out while companion photo slides in
       alongside it, bounded at first and last image. */
    function cardSlideSwap(card, dir) {
        const gal = getCardGallery(card);
        const cover = card.querySelector('.card-cover');
        if (!gal || !cover) return;

        const imgs = gal._imgs;
        const n = imgs.length;
        const curIdx = typeof gal._idx === 'number' ? gal._idx : 0;

        // Block past start and end
        if (dir < 0 && curIdx <= 0) return;
        if (dir > 0 && curIdx >= n - 1) return;

        if (gal._anim) finishCardSlide(card);
        gal._anim = true;

        const host = cover.parentNode;
        const W = cover.offsetWidth || host.offsetWidth || 300;
        const targetIdx = curIdx + dir;
        const targetSrc = imgs[targetIdx];

        const companion = document.createElement('img');
        companion.className = 'card-cover card-cover-companion';
        companion.alt = '';
        companion.loading = 'eager';
        companion.decoding = 'async';
        companion.draggable = false;
        companion.src = targetSrc;
        companion.style.position = 'absolute';
        companion.style.top = '0';
        companion.style.left = '0';
        companion.style.width = '100%';
        companion.style.height = '100%';
        companion.style.objectFit = 'cover';
        companion.style.zIndex = '1';
        companion.style.pointerEvents = 'none';
        companion.style.willChange = 'transform';

        const enterX = dir > 0 ? W : -W;
        const exitX = dir > 0 ? -W : W;

        companion.style.transform = 'translate3d(' + enterX + 'px, 0, 0)';
        companion.style.transition = 'none';

        cover.style.position = 'relative';
        cover.style.zIndex = '1';
        cover.style.willChange = 'transform';
        cover.style.transition = 'none';
        cover.style.transform = 'translate3d(0, 0, 0)';

        host.appendChild(companion);
        gal._companion = companion;
        gal._targetIdx = targetIdx;

        void companion.offsetWidth; // Force layout

        const ease = 'transform 0.28s cubic-bezier(0.16, 1, 0.3, 1)';
        cover.style.transition = ease;
        companion.style.transition = ease;

        cover.style.transform = 'translate3d(' + exitX + 'px, 0, 0)';
        companion.style.transform = 'translate3d(0, 0, 0)';

        gal._tid = setTimeout(function () {
            finishCardSlide(card);
        }, 300);
    }

    /* Whole-card click: tapping a venue card anywhere opens it, except on the
       real controls inside (links, buttons, inputs, labels, gallery controls). */
    document.addEventListener('click', function (e) {
        const t = e.target;
        if (!(t instanceof Element)) return;
        const card = t.closest('.card[data-href]');
        if (!card) return;
        if (card._swiped && Date.now() - card._swiped < 600) return;
        if (t.closest('a, button, input, textarea, select, label, [data-confirm], .fav-toggle, .card-gallery')) return;
        const href = card.getAttribute('data-href');
        if (!href || href === '#' || href === 'javascript:void(0)') return;
        window.location.href = href;
    });

    /* Arrows: step the card cover (bounded at beginning & end). */
    document.addEventListener('click', function (e) {
        const t = e.target;
        if (!(t instanceof Element)) return;
        const btn = t.closest('.card-gprev, .card-gnext');
        if (!btn) return;
        const card = btn.closest('.card');
        if (!card) return;
        if (card._swiped && Date.now() - card._swiped < 600) {
            e.preventDefault();
            e.stopPropagation();
            return;
        }
        e.preventDefault();
        e.stopPropagation();
        const gal = getCardGallery(card);
        if (!gal) return;
        if (gal._anim) return;
        const dir = btn.classList.contains('card-gprev') ? -1 : 1;
        const curIdx = typeof gal._idx === 'number' ? gal._idx : 0;
        if (dir < 0 && curIdx <= 0) return;
        if (dir > 0 && curIdx >= gal._imgs.length - 1) return;
        preloadGallery(gal);
        cardSlideSwap(card, dir);
    });

    /* Pointer swipe on card covers: real-time adjacent image tracking during
       swipe. Bounded at start and end: does not allow swiping past 1st or last image.
       Vertical movement scrolls the page smoothly (touch-action: pan-y). */
    (function () {
        let drag = null;

        document.addEventListener('pointerenter', function (e) {
            if (!(e.target instanceof Element)) return;
            const card = e.target.closest('.card');
            if (!card) return;
            const gal = getCardGallery(card);
            if (gal) preloadGallery(gal);
        }, true);

        document.addEventListener('pointerdown', function (e) {
            if (!(e.target instanceof Element)) return;
            const card = e.target.closest('.card');
            if (!card) return;
            const gal = getCardGallery(card);
            if (!gal) return;
            if (e.target.closest('button, a, input, label, select, textarea, .fav-toggle, .card-gnav')) return;
            if (e.button > 0) return;

            if (gal._anim) {
                finishCardSlide(card);
            }
            preloadGallery(gal);

            drag = {
                card: card,
                gal: gal,
                id: e.pointerId,
                targetEl: e.target,
                x: e.clientX,
                y: e.clientY,
                dx: 0,
                on: false,
                t: Date.now(),
                companion: null,
                targetIdx: -1
            };
        });

        document.addEventListener('pointermove', function (e) {
            if (!drag || e.pointerId !== drag.id) return;
            const dx = e.clientX - drag.x;
            const dy = e.clientY - drag.y;

            if (!drag.on) {
                if (Math.abs(dy) > 10 && Math.abs(dy) >= Math.abs(dx)) {
                    drag = null;
                    return;
                }
                if (Math.abs(dx) <= 8) return;
                drag.on = true;
                try {
                    if (drag.targetEl && drag.targetEl.setPointerCapture) {
                        drag.targetEl.setPointerCapture(e.pointerId);
                    }
                } catch (err) {}
            }

            drag.dx = dx;
            const card = drag.card;
            const gal = drag.gal;
            const cover = card.querySelector('.card-cover');
            if (!cover) return;

            const host = cover.parentNode;
            const W = cover.offsetWidth || host.offsetWidth || 300;
            const imgs = gal._imgs;
            const n = imgs.length;
            const curIdx = typeof gal._idx === 'number' ? gal._idx : 0;

            // AT BEGINNING OR END: DO NOT LET SWIPE PAST BOUNDARY
            const atStart = (curIdx <= 0 && dx > 0);
            const atEnd = (curIdx >= n - 1 && dx < 0);

            if (atStart || atEnd) {
                // Clamped firmly at edge: image stays in place, no void exposed, no companion
                cover.style.transform = 'translate3d(0, 0, 0)';
                if (drag.companion) {
                    drag.companion.style.display = 'none';
                }
                drag.targetIdx = -1;
                return;
            }

            // Valid direction within [0, n - 1]
            const targetIdx = dx < 0 ? curIdx + 1 : curIdx - 1;
            if (targetIdx < 0 || targetIdx >= n) {
                cover.style.transform = 'translate3d(0, 0, 0)';
                if (drag.companion) drag.companion.style.display = 'none';
                drag.targetIdx = -1;
                return;
            }
            drag.targetIdx = targetIdx;

            if (!drag.companion) {
                const comp = document.createElement('img');
                comp.className = 'card-cover card-cover-companion';
                comp.alt = '';
                comp.loading = 'eager';
                comp.decoding = 'async';
                comp.draggable = false;
                comp.style.position = 'absolute';
                comp.style.top = '0';
                comp.style.left = '0';
                comp.style.width = '100%';
                comp.style.height = '100%';
                comp.style.objectFit = 'cover';
                comp.style.zIndex = '1';
                comp.style.pointerEvents = 'none';
                comp.style.transition = 'none';
                comp.style.willChange = 'transform';
                comp.src = imgs[targetIdx];
                host.appendChild(comp);
                drag.companion = comp;

                cover.style.position = 'relative';
                cover.style.zIndex = '1';
                cover.style.transition = 'none';
                cover.style.willChange = 'transform';
            } else {
                drag.companion.style.display = 'block';
                const targetSrc = imgs[targetIdx];
                if (drag.companion.src !== targetSrc) {
                    drag.companion.src = targetSrc;
                }
            }

            const companionBaseX = dx < 0 ? W : -W;
            cover.style.transform = 'translate3d(' + dx + 'px, 0, 0)';
            drag.companion.style.transform = 'translate3d(' + (companionBaseX + dx) + 'px, 0, 0)';
        });

        function endDrag(e) {
            if (!drag) return;
            if (e && e.pointerId !== undefined && e.pointerId !== drag.id) return;
            const d = drag;
            drag = null;

            try {
                if (d.targetEl && d.targetEl.releasePointerCapture && d.targetEl.hasPointerCapture && d.targetEl.hasPointerCapture(d.id)) {
                    d.targetEl.releasePointerCapture(d.id);
                }
            } catch (err) {}

            if (!d.on) {
                if (d.companion && d.companion.parentNode) {
                    d.companion.parentNode.removeChild(d.companion);
                }
                return;
            }

            d.card._swiped = Date.now();
            const cover = d.card.querySelector('.card-cover');
            const gal = d.gal;
            if (!cover || !gal) return;

            const host = cover.parentNode;
            const W = cover.offsetWidth || host.offsetWidth || 300;
            const dt = Math.max(1, Date.now() - d.t);
            const v = Math.abs(d.dx) / dt;
            const isSwipe = (Math.abs(d.dx) >= 45) || (v > 0.45 && Math.abs(d.dx) >= 25);

            const curIdx = typeof gal._idx === 'number' ? gal._idx : 0;
            const n = gal._imgs.length;
            const isBlockedEdge = (curIdx <= 0 && d.dx > 0) || (curIdx >= n - 1 && d.dx < 0);

            if (isSwipe && d.companion && d.targetIdx >= 0 && !isBlockedEdge) {
                gal._anim = true;
                const dir = d.dx < 0 ? 1 : -1;
                const exitX = dir > 0 ? -W : W;

                const ease = 'transform 0.26s cubic-bezier(0.16, 1, 0.3, 1)';
                cover.style.transition = ease;
                d.companion.style.transition = ease;

                cover.style.transform = 'translate3d(' + exitX + 'px, 0, 0)';
                d.companion.style.transform = 'translate3d(0, 0, 0)';

                gal._companion = d.companion;
                gal._targetIdx = d.targetIdx;

                gal._tid = setTimeout(function () {
                    finishCardSlide(d.card);
                }, 280);
            } else {
                // Snap back to 0
                gal._anim = true;
                const companionBaseX = d.dx < 0 ? W : -W;
                const ease = 'transform 0.2s ease-out';
                cover.style.transition = ease;
                cover.style.transform = 'translate3d(0, 0, 0)';
                if (d.companion) {
                    d.companion.style.transition = ease;
                    d.companion.style.transform = 'translate3d(' + companionBaseX + 'px, 0, 0)';
                }
                gal._companion = d.companion;
                gal._targetIdx = gal._idx;

                gal._tid = setTimeout(function () {
                    finishCardSlide(d.card);
                }, 220);
            }
        }

        document.addEventListener('pointerup', endDrag);
        document.addEventListener('pointercancel', endDrag);
    })();

    /* Reveal-on-scroll: above-the-fold content appears immediately with no blank
       or unstyled flash. Only elements genuinely below the fold get smooth fade-in
       when scrolled into view. */
    const reveals = document.querySelectorAll('.reveal');
    if ('IntersectionObserver' in window) {
        const revealObserver = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    entry.target.classList.add('visible');
                    entry.target.classList.remove('reveal-pending');
                    revealObserver.unobserve(entry.target);
                }
            });
        }, { threshold: 0, rootMargin: '120px 0px 120px 0px' });
        reveals.forEach(function (el) {
            const r = el.getBoundingClientRect();
            if (r.top < window.innerHeight + 80 && r.bottom > -80) {
                el.classList.add('visible');
            } else {
                el.classList.add('reveal-pending');
                revealObserver.observe(el);
            }
        });
        window.addEventListener('load', function () {
            reveals.forEach(function (el) {
                el.classList.add('visible');
                el.classList.remove('reveal-pending');
            });
        });
    } else {
        reveals.forEach(function (el) { el.classList.add('visible'); });
    }

    /* Confirmation prompts for destructive actions (cancel booking, mark paid, logout...).

       Delegated on document rather than bound per element: the booking drawer injects a
       whole booking page after load, and a querySelectorAll pass at DOMContentLoaded would
       leave its "Cancel booking" and "Mark paid" buttons with no handler at all, so those
       forms would submit on the first click with no confirmation. Delegation covers any
       content added later, present or future. */
    document.addEventListener('click', function (e) {
        const el = e.target.closest('[data-confirm]');
        if (!el) return;
        e.preventDefault();
        openConfirmModal(el.dataset.confirm, function () {
            showLoader();
            if (el.tagName === 'A') {
                window.location.href = el.href;
            } else if (el.tagName === 'BUTTON' && el.type === 'submit') {
                const f = el.form || el.closest('form');
                if (f) {
                    // form.submit() drops the clicked button's name/value,
                    // which handlers branch on (reset_page, bulk_delete...).
                    // Pass the submitter through as a hidden field instead.
                    if (el.name && el.value) {
                        const h = document.createElement('input');
                        h.type = 'hidden';
                        h.name = el.name;
                        h.value = el.value;
                        f.appendChild(h);
                    }
                    f.submit();
                }
            } else if (el.tagName === 'FORM') {
                el.submit();
            }
        }, {
            okText: el.dataset.confirmOk || confirmOkLabel(el.dataset.confirm),
            cancelText: el.dataset.confirmCancel || undefined,
            title: el.dataset.confirmTitle || '',
            type: el.dataset.confirmType || '',
            hold: el.dataset.confirmHold === 'true' || el.dataset.confirmHold === '1',
            holdDuration: el.dataset.confirmDuration ? parseInt(el.dataset.confirmDuration, 10) : undefined,
            userName: el.dataset.userName || '',
            userEmail: el.dataset.userEmail || '',
            userRole: el.dataset.userRole || '',
            userAvatar: el.dataset.userAvatar || '',
            userInitial: el.dataset.userInitial || ''
        });
    });

    // Back buttons: return to the previous page, or the href when there's no history.
    document.addEventListener('click', function (e) {
        const target = e.target.closest('[data-back]');
        if (!target) return;
        e.preventDefault();
        if (history.length > 1) {
            history.back();
        } else {
            const href = target.getAttribute('href');
            if (href && href !== '#') {
                window.location.href = href;
            }
        }
    });

    document.querySelectorAll('form').forEach(function (form) {
        form.addEventListener('submit', function (e) {
            // An earlier listener (inline validation, ajax filter) already said no.
            // Don't mark the form busy or it would get stuck.
            if (e.defaultPrevented) return;
            // Hard double-submit block: a second submit (e.g. the walk-in page's
            // sidebar "Complete Reservation" button while the main one is in
            // flight) must never create a duplicate booking.
            if (form.dataset.busy === '1') {
                e.preventDefault();
                return;
            }
            form.dataset.busy = '1';
            const sub = e.submitter;
            const btn = sub && sub.matches('button[type="submit"]')
                ? sub
                : form.querySelector('button[type="submit"]');
            if (btn && !btn.classList.contains('btn-loading')) {
                btn.classList.add('btn-loading');
                setTimeout(function () {
                    btn.setAttribute('disabled', 'disabled');
                }, 0);
            }
        });
    });

    // ----- Bulk selection for list tables -------------------------------
    // Convention (admin/manager list pages):
    //   form.bulk-form
    //     input.bulk-all            (master checkbox, in <th>)
    //     input.bulk-check[value=ID](row checkboxes)
    //     .bulk-bar > .bulk-count   (sticky action bar, hidden until 1 selected)
    // Submitting with nothing selected is blocked with a toast.
    (function () {
        function wireBulk(form) {
            const all = form.querySelector('.bulk-all');
            const checks = function () {
                return form.querySelectorAll('.bulk-check');
            };
            const bar = form.querySelector('.bulk-bar');
            const count = form.querySelector('.bulk-count');
            function sync() {
                const n = form.querySelectorAll('.bulk-check:checked').length;
                const total = checks().length;
                if (count) count.textContent = n + ' selected';
                if (bar) bar.hidden = n === 0;
                if (all) {
                    all.checked = n > 0 && n === total;
                    all.indeterminate = n > 0 && n < total;
                }
            }
            if (all) {
                all.addEventListener('change', function () {
                    checks().forEach(function (c) { c.checked = all.checked; });
                    sync();
                });
            }
            form.addEventListener('change', function (e) {
                if (e.target.classList && e.target.classList.contains('bulk-check')) sync();
            });
            form.addEventListener('submit', function (e) {
                if (e.defaultPrevented) return;
                if (form.querySelectorAll('.bulk-check:checked').length === 0) {
                    e.preventDefault();
                    if (typeof showToast === 'function') {
                        showToast({ message: 'Select at least one row first.', type: 'error' });
                    }
                    form.dataset.busy = '';
                    return;
                }
                form.dataset.busy = '';
            });
            sync();
        }
        const seen = new WeakSet();
        document.querySelectorAll('form.bulk-form').forEach(function (f) {
            seen.add(f);
            wireBulk(f);
        });
        // Rows injected later (ajax filter swaps) get wired on mutation too.
        if (window.MutationObserver && document.body) {
            const mo = new MutationObserver(function () {
                document.querySelectorAll('form.bulk-form').forEach(function (f) {
                    if (!seen.has(f)) {
                        seen.add(f);
                        wireBulk(f);
                    }
                });
            });
            mo.observe(document.body, { childList: true, subtree: true });
        }
    })();

    // ----- Floating labels + gated CTA buttons ---------------------------
    // Both react to typing AND to browser autofill (which often fires no
    // input/change event). Central here so every page behaves the same.
    function syncFloatingLabels() {
        document.querySelectorAll('.input-group.floating input, .auth-fields .input-group.floating input').forEach(function (el) {
            if (!el.hasAttribute('placeholder')) {
                el.setAttribute('placeholder', ' ');
            }
            let isAutofilled = false;
            try {
                isAutofilled = el.matches(':-webkit-autofill') || el.matches(':autofill');
            } catch (e) {}
            const on = (el.value && el.value.trim() !== '') || el === document.activeElement || isAutofilled;
            if (el.classList.contains('has-value') !== on) {
                el.classList.toggle('has-value', on);
            }
        });
    }

    function autogateAll() {
        document.querySelectorAll('button[data-autogate]').forEach(function (btn) {
            const form = btn.closest('form');
            if (!form) return;
            let ok = true;
            form.querySelectorAll('input[required], select[required], textarea[required]').forEach(function (el) {
                if (el.disabled) return;
                if (el.type === 'checkbox' || el.type === 'radio') {
                    if (!el.checked) ok = false;
                } else if (!el.value || !el.value.trim()) {
                    ok = false;
                }
            });
            if (btn.disabled === ok) btn.disabled = !ok;
        });
    }

    function autosync() {
        syncFloatingLabels();
        autogateAll();
    }

    document.addEventListener('input', autosync, true);
    document.addEventListener('change', autosync, true);
    document.addEventListener('click', autosync, true);
    document.addEventListener('focusin', autogateAll);
    document.addEventListener('animationstart', function (e) {
        if (e.animationName === 'autofill') autosync();
    });
    window.addEventListener('load', autosync);
    window.addEventListener('pageshow', autosync);

    window.syncFloatingLabels = syncFloatingLabels;
    window.autosync = autosync;

    // Run immediate RAF frames for zero-delay instant autofill recognition
    let coreRafCount = 0;
    function coreRafLoop() {
        syncFloatingLabels();
        if (++coreRafCount < 60) requestAnimationFrame(coreRafLoop);
    }
    requestAnimationFrame(coreRafLoop);

    // Run rapid staggered checks to catch delayed password manager autofill
    [30, 80, 160, 300, 600, 1200, 2000].forEach(function (delay) {
        setTimeout(autosync, delay);
    });

    autosync();

    // ----- Inline live field validation ------------------------------
    // Debounced 500ms after the last keystroke: shows a "checking" buffer,
    // then a tick (valid) or a red mark + box highlight (invalid). Password
    // fields and OTP boxes are left untouched per design.
    function wireLiveFieldChecks() {
        const EMAIL_RE = /^[a-z0-9!#$%&'*+/=?^_`{|}~-]+(?:\.[a-z0-9!#$%&'*+/=?^_`{|}~-]+)*@[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/i;
        function valueValidEmail(t) {
            if (!EMAIL_RE.test(t)) return false;
            if (t.includes('..')) return false;
            if (t.startsWith('.') || t.endsWith('.')) return false;
            const domain = t.split('@')[1] || '';
            const labels = domain.split('.');
            const tld = labels[labels.length - 1] || '';
            return labels.length >= 2 && tld.length >= 2;
        }
        const fields = document.querySelectorAll(
            '.input-group input[type="email"], .input-group input[type="tel"], .input-group input[type="text"]'
        );
        fields.forEach(function (input) {
            if (input.disabled || input.readOnly) return;
            if (input.closest('.otp-boxes')) return;
            if (input.hasAttribute('data-no-field-status')) return;
            const group = input.closest('.input-group');
            if (!group) return;
            const formGroup = group.closest('.form-group');
            const required = input.hasAttribute('required');

            // Only fields with an actual rule get live feedback: password/skip
            // is already excluded by the selector. Email and phone always check.
            let hasRule = input.type === 'email' || input.type === 'tel';
            if (!hasRule && required) hasRule = true;
            if (!hasRule) return;

            const status = document.createElement('span');
            status.className = 'field-status';
            status.setAttribute('aria-hidden', 'true');
            group.appendChild(status);

            let timer = null;
            let checkSeq = 0;
            const ajaxBase = (document.body.getAttribute('data-base') || '').replace(/\/$/, '');
            const csrf = document.body.getAttribute('data-csrf') || (document.querySelector('input[name="csrf_token"]') || {}).value || '';
            const emailCheckMode = input.getAttribute('data-check-email'); // 'exists' | 'available'

            function runServerCheck(cb) {
                if (!emailCheckMode) { cb(null); return; }
                const seq = ++checkSeq;
                const query = new URLSearchParams({
                    email: input.value.trim(),
                    mode: emailCheckMode
                });
                const exclude = input.getAttribute('data-exclude-id');
                if (exclude) query.set('exclude', exclude);
                fetch(ajaxBase + '/ajax/check_email.php?' + query.toString(), {
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-Token': csrf
                    }
                })
                    .then(function (r) { return r.json(); })
                    .then(function (data) {
                        if (seq !== checkSeq) return;
                        cb(data && data.ok);
                    })
                    .catch(function () {
                        if (seq !== checkSeq) return;
                        cb(null);
                    });
            }

            function valueValid(v) {
                const t = v.trim();
                if (t === '') return null; // empty: unknown until blur for required
                if (input.type === 'email') return valueValidEmail(t);
                if (input.type === 'tel') {
                    const digits = t.replace(/[^0-9]/g, '');
                    return digits.length >= 7 && digits.length <= 15;
                }
                if (input.hasAttribute('pattern')) {
                    try { return new RegExp('^(?:' + input.getAttribute('pattern') + ')$').test(t); } catch (e) { return true; }
                }
                return t.length >= 2;
            }

            function setError(on) {
                if (formGroup) formGroup.classList.toggle('has-error', on);
                input.setAttribute('aria-invalid', on ? 'true' : 'false');
            }

            function show(state, valid) {
                status.className = 'field-status ' + state;
                if (state === 'checking') {
                    status.innerHTML = '<span class="spinner-thin"></span>';
                } else if (state === 'ok') {
                    status.innerHTML = '<i class="fa-solid fa-check"></i>';
                    setError(false);
                } else if (state === 'bad') {
                    status.innerHTML = '<i class="fa-solid fa-xmark"></i>';
                    setError(true);
                } else {
                    status.innerHTML = '';
                    setError(false);
                }
            }

            function finalizeCheck(res) {
                // Server check result: true => ok, false => bad, null => fall back to format-only
                if (res === true) { show('ok'); }
                else if (res === false) { show('bad'); }
                else {
                    const local = valueValid(input.value);
                    show(local === null ? '' : (local ? 'ok' : 'bad'), local);
                }
            }

            input.addEventListener('input', function () {
                clearTimeout(timer);
                checkSeq++;
                const v = input.value;
                if (v.trim() === '' && !required) { show(''); return; }
                if (v.trim() === '') { show('checking'); return; }
                show('checking');
                timer = setTimeout(function () {
                    const res = valueValid(input.value);
                    if (res === null) { show(''); return; }
                    if (res === false) { show('bad'); return; }
                    runServerCheck(finalizeCheck);
                }, 500);
            });
            input.addEventListener('blur', function () {
                clearTimeout(timer);
                checkSeq++;
                const res = valueValid(input.value);
                if (res === null) {
                    if (required) show('bad'); else show('');
                } else if (res === false) {
                    show('bad');
                } else {
                    runServerCheck(finalizeCheck);
                }
            });
            // Reflect a server-side error already present on load.
            if (formGroup && formGroup.classList.contains('has-error') && input.value.trim() !== '') {
                const res = valueValid(input.value);
                if (res === false) show('bad');
            }
        });
    }
    wireLiveFieldChecks();

    // ----- OTP boxes (one digit per box) ------------------------------
    // Single shared behaviour: auto-advance on typing, go back with
    // backspace, accept paste, keyboard arrows. Values live in a hidden
    // `.otp-source` input so server-side code keeps working unchanged.
    document.querySelectorAll('.otp-boxes').forEach(function (wrap) {
        const form = wrap.closest('form');
        const source = form && form.querySelector('.otp-source');
        if (!source) return;
        const boxes = Array.prototype.slice.call(wrap.querySelectorAll('.otp-box'));
        if (boxes.length === 0) return;

        function readBoxes() {
            source.value = boxes.map(function (b) { return b.value; }).join('');
        }
        function writeBoxes() {
            for (let i = 0; i < boxes.length; i++) {
                boxes[i].value = source.value[i] ? source.value[i] : '';
            }
        }
        function emitChange() {
            source.dispatchEvent(new Event('input', { bubbles: true }));
            source.dispatchEvent(new Event('change', { bubbles: true }));
        }

        let isFilling = false;

        // Fill every box from one pasted/autofilled code and park focus at the end.
        function fillFrom(text) {
            const digits = String(text === null || text === undefined ? '' : text).replace(/[^0-9]/g, '');
            if (!digits) return '';
            boxes.forEach(function (b) { b.value = ''; });
            digits.split('').forEach(function (ch, j) { if (j < boxes.length) boxes[j].value = ch; });
            readBoxes();
            emitChange();
            const last = Math.min(digits.length, boxes.length) - 1;
            const targetBox = boxes[last >= 0 ? last : 0];
            if (targetBox) {
                isFilling = true;
                targetBox.focus();
                if (typeof targetBox.setSelectionRange === 'function') {
                    targetBox.setSelectionRange(targetBox.value.length, targetBox.value.length);
                }
                setTimeout(function () {
                    isFilling = false;
                    if (document.activeElement === targetBox && typeof targetBox.setSelectionRange === 'function') {
                        targetBox.setSelectionRange(targetBox.value.length, targetBox.value.length);
                    }
                }, 50);
            }
            return digits;
        }

        boxes.forEach(function (box, i) {
            box.addEventListener('beforeinput', function (e) {
                // Mobile keyboards often deliver a paste as one insertion. The
                // maxlength=1 attribute would truncate it to the first digit
                // before `input` runs, so intercept the multi-character value here.
                const multi = /^(insertFromPaste|insertReplacementText|insertText)$/.test(e.inputType || '')
                    && typeof e.data === 'string' && e.data.replace(/[^0-9]/g, '').length > 1;
                if (multi) {
                    e.preventDefault();
                    fillFrom(e.data);
                }
            });
            box.addEventListener('input', function () {
                const digits = box.value.replace(/[^0-9]/g, '');
                if (digits.length > 1) {
                    fillFrom(digits);
                    return;
                }
                box.value = digits.slice(0, 1);
                readBoxes();
                emitChange();
                if (box.value && i < boxes.length - 1) boxes[i + 1].focus();
            });
            box.addEventListener('keydown', function (e) {
                if (e.key === 'Backspace') {
                    if (box.value === '') {
                        if (i > 0) {
                            e.preventDefault();
                            boxes[i - 1].value = '';
                            boxes[i - 1].focus();
                            readBoxes();
                            emitChange();
                        }
                    } else {
                        box.value = '';
                        readBoxes();
                        emitChange();
                    }
                }
                if (e.key === 'ArrowLeft' && i > 0) { e.preventDefault(); boxes[i - 1].focus(); }
                if (e.key === 'ArrowRight' && i < boxes.length - 1) { e.preventDefault(); boxes[i + 1].focus(); }
            });
            box.addEventListener('focus', function () {
                if (isFilling) return;
                box.select();
            });
            box.addEventListener('paste', function (e) {
                e.preventDefault();
                const cd = e.clipboardData || window.clipboardData;
                if (cd) fillFrom(cd.getData('text'));
            });
        });

        wrap.addEventListener('click', function () {
            let idx = boxes.findIndex(function (b) { return b.value === ''; });
            if (idx === -1) idx = boxes.length - 1;
            boxes[idx].focus();
        });

        writeBoxes();
    });

    const markAllBtn = document.getElementById('bellMarkAll');
    if (markAllBtn) {
        markAllBtn.addEventListener('click', function (e) {
            e.preventDefault();
            const form = markAllBtn.closest('form');
            if (!form) return;
            markAllBtn.disabled = true;
            const fd = new FormData(form);
            if (markAllBtn.name) fd.append(markAllBtn.name, markAllBtn.value || '1');
            fetch(form.action, { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                .then(function (r) { return r.ok ? r.text() : Promise.reject(new Error('request failed')); })
                .then(function () {
                    document.querySelectorAll('#bellPanel .bell-item.unread').forEach(function (item) {
                        item.classList.remove('unread');
                    });
                    document.querySelectorAll('#bellPanel .bell-unread-dot').forEach(function (d) { d.remove(); });
                    const dot = document.getElementById('bellDot');
                    if (dot) dot.remove();
                    const hc = document.querySelector('.bell-head-count');
                    if (hc) hc.remove();
                })
                .catch(function () { markAllBtn.disabled = false; });
        });
    }

    /* ---- Top loading bar (page navigation, ~1–2s) ---- */
    const topBar = document.getElementById('topBar');
    let topBarTimer = null;
    function showTopBar() {
        if (!topBar) return;
        if (topBarTimer) clearTimeout(topBarTimer);
        topBar.classList.add('loading');
        // Safety timeout: auto-hide after 4.5 seconds so it NEVER runs indefinitely
        // if navigation is cancelled, handled by AJAX, or takes too long.
        topBarTimer = setTimeout(function () {
            hideTopBar();
        }, 4500);
    }
    function hideTopBar() {
        if (topBarTimer) {
            clearTimeout(topBarTimer);
            topBarTimer = null;
        }
        if (topBar) topBar.classList.remove('loading');
    }
    window.showTopBar = showTopBar;
    window.hideTopBar = hideTopBar;

    // Use delegated click on document so we capture only true full-page navigations
    document.addEventListener('click', function (e) {
        // Ignore modified clicks (new tab / window) and non-left clicks
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        const a = e.target.closest('a[href]');
        if (!a) return;
        if (a.hasAttribute('download') || a.getAttribute('target') === '_blank' || a.hasAttribute('data-no-bar')) return;
        if (a.closest('[data-no-bar], [data-ajax-link], [data-confirm], [data-back], [data-modal], [data-drawer], [data-toggle], [role="tab"], .fav-toggle, .card-gallery')) return;

        const href = a.getAttribute('href') || '';
        if (!href || href.charAt(0) === '#' || /^javascript:/i.test(href) || /^mailto:/i.test(href) || /^tel:/i.test(href)) return;
        if (/^(https?:)?\/\//i.test(href)) {
            try {
                const u = new URL(a.href, window.location.href);
                if (u.origin !== window.location.origin) return;
            } catch (err) { return; }
        }

        try {
            const url = new URL(a.href, window.location.href);
            const samePage = url.origin === window.location.origin && url.pathname === window.location.pathname;
            if (samePage && url.search === window.location.search && url.hash) return;
        } catch (err) { return; }

        // Give any synchronously preventing click listeners a chance to cancel
        setTimeout(function () {
            if (e.defaultPrevented) {
                hideTopBar();
            } else {
                showTopBar();
            }
        }, 0);
    });

    window.addEventListener('hashchange', hideTopBar);
    window.addEventListener('pagehide', hideTopBar);
    window.addEventListener('pageshow', hideTopBar);
    window.addEventListener('popstate', hideTopBar);

    const alDots = document.getElementById('alDots');
    if (alDots) {
        let dotCount = 0;
        setInterval(function () {
            dotCount = dotCount % 3 + 1;
            alDots.textContent = '.'.repeat(dotCount);
        }, 500);
    }

    // Full-screen loader is reserved for startup / auth session verification.
    // Button actions use the inline spinner (btn-loading) and normal navigation uses the top bar.
    document.addEventListener('submit', function (e) {
        const form = e.target;
        if (form.hasAttribute('data-no-loader') || form.classList.contains('no-loader') || form.hasAttribute('data-ajax-results')) return;
        setTimeout(function () {
            if (e.defaultPrevented) {
                hideTopBar();
                return;
            }
            if (form.matches('.auth-form') || form.hasAttribute('data-fullscreen-loader') || document.body.classList.contains('auth-page')) {
                showLoader();
            } else {
                showTopBar();
            }
        }, 0);
    }, true);

    const cookieBanner = document.getElementById('cookieBanner');
    if (cookieBanner) {
        function consent(choice) {
            try { localStorage.setItem('futsal_cookie_consent', choice); } catch (e) {}
            if (typeof window.gtag === 'function') {
                try {
                    window.gtag('consent', 'update', {
                        analytics_storage: choice === 'accepted' ? 'granted' : 'denied'
                    });
                } catch (e) {}
            }
            cookieBanner.classList.remove('show');
            document.body.classList.remove('cookie-open');
            document.documentElement.classList.remove('cookie-open');
            if (typeof syncPopupScrollLock === 'function') syncPopupScrollLock();
        }
        const saved = (function () {
            try { return localStorage.getItem('futsal_cookie_consent'); } catch (e) { return null; }
        })();
        if (!saved) {
            setTimeout(function () {
                cookieBanner.classList.add('show');
                document.body.classList.add('cookie-open');
                document.documentElement.classList.add('cookie-open');
                if (typeof syncPopupScrollLock === 'function') syncPopupScrollLock();
                var acceptBtn = document.getElementById('cookieAccept');
                if (acceptBtn) acceptBtn.focus({ preventScroll: true });
            }, 600);
        }
        const accept = document.getElementById('cookieAccept');
        const decline = document.getElementById('cookieDecline');
        if (accept) accept.addEventListener('click', function () { consent('accepted'); });
        if (decline) decline.addEventListener('click', function () { consent('declined'); });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && cookieBanner.classList.contains('show')) consent('declined');
        });
    }

    const toasts = document.querySelectorAll('.toast');
    function dismissToast(t) {
        if (!t || t.classList.contains('hide')) return;
        t.classList.add('hide');
        setTimeout(function () {
            const wrap = t.closest('.top-flash-wrap, .toast-wrap');
            t.remove();
            if (wrap && !wrap.querySelector('.toast')) {
                wrap.remove();
            }
            removeBackdropIfEmpty();
        }, 260);
    }
    function dismissMsgCard(card) {
        if (!card || card.classList.contains('hide')) return;
        card.classList.add('hide');
        const back = card.closest('.msg-backdrop');
        setTimeout(function () {
            card.remove();
            if (back) back.remove();
        }, 220);
    }
    function removeBackdropIfEmpty() {
        if (!document.querySelector('.toast') && !document.querySelector('.modal') && !document.querySelector('.msg-card')) {
            const b = document.querySelector('.popup-backdrop');
            if (b) b.remove();
        }
    }
    function announceToScreenReader(text) {
        var region = document.getElementById('ariaLiveRegion');
        if (region) {
            region.textContent = '';
            setTimeout(function () { region.textContent = text; }, 100);
        }
    }
    function showBackdrop() {
        if (!document.querySelector('.popup-backdrop')) {
            const b = document.createElement('div');
            b.className = 'popup-backdrop';
            document.body.appendChild(b);
        }
    }
    // Default confirm button label derived from the question, so destructive
    // dialogs never fall back to a vague "Yes, continue". Call sites can still
    // override it with data-confirm-ok.
    function confirmOkLabel(message) {
        const m = String(message || '').trim().toLowerCase();
        if (m.indexOf('delete all') === 0) return 'Yes, delete all';
        if (m.indexOf('delete') === 0) return 'Yes, delete';
        if (m.indexOf('remove') === 0) return 'Yes, remove';
        if (m.indexOf('cancel') === 0) return 'Yes, cancel';
        if (m.indexOf('clear') === 0) return 'Yes, clear';
        if (m.indexOf('duplicate') === 0 || m.indexOf('create a copy') === 0) return 'Yes, duplicate';
        if (m.indexOf('unblock') === 0) return 'Yes, unblock';
        if (m.indexOf('mark') === 0) return 'Yes, mark paid';
        if (m.indexOf('log out') === 0 || m.indexOf('logout') === 0) return 'Yes, log out';
        // Question phrasing ("Are you sure you want to delete this user?") - look
        // for the destructive verb anywhere in the sentence.
        if (/\bdelete\b/.test(m)) return 'Yes, delete';
        if (/\bremove\b/.test(m)) return 'Yes, remove';
        if (/\bcancel\b/.test(m)) return 'Yes, cancel';
        return 'Yes, continue';
    }

    /**
     * Vanilla recreation of React HoldToConfirmButton.
     * Manages hold-down duration with linear clip-path fill, pointer capture,
     * bounds checking, keyboard support (Enter/Space), and spring cancel.
     */
    function initHoldToConfirm(button, options) {
        if (!button || button._holdToConfirm) return button && button._holdToConfirm;
        options = options || {};

        const duration = typeof options.duration === 'number' ? options.duration : 1600;
        const resetAfter = typeof options.resetAfter === 'number' ? options.resetAfter : 1800;
        const onConfirm = typeof options.onConfirm === 'function' ? options.onConfirm : function () {};
        const onCancel = typeof options.onCancel === 'function' ? options.onCancel : function () {};
        const onStart = typeof options.onStart === 'function' ? options.onStart : function () {};

        let confirmTimer = null;
        let resetTimer = null;
        let activePointerId = null;
        let inputMode = 'pointer';
        let isHolding = false;
        let status = 'idle';

        const initialContent = options.label !== undefined ? options.label : button.innerHTML;
        const confirmedContent = options.confirmedContent !== undefined
            ? options.confirmedContent
            : '<i class="fa-solid fa-check" aria-hidden="true"></i> Confirmed';

        button.type = 'button';
        button.classList.add('btn-hold-confirm');
        button.setAttribute('aria-busy', 'false');

        button.innerHTML =
            '<span class="btn-hold-label">' + initialContent + '</span>' +
            '<span class="btn-hold-overlay" aria-hidden="true">' + initialContent + '</span>' +
            '<span class="btn-hold-confirmed" aria-hidden="true">' + confirmedContent + '</span>';

        const overlayEl = button.querySelector('.btn-hold-overlay');

        const prefersReducedMotion = function () {
            return window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        };

        function clearConfirmTimer() {
            if (confirmTimer !== null) {
                clearTimeout(confirmTimer);
                confirmTimer = null;
            }
        }

        function clearResetTimer() {
            if (resetTimer !== null) {
                clearTimeout(resetTimer);
                resetTimer = null;
            }
        }

        function releasePointerCapture(pointerId) {
            try {
                if (button.hasPointerCapture && button.hasPointerCapture(pointerId)) {
                    button.releasePointerCapture(pointerId);
                }
            } catch (err) {}
        }

        function resetToIdle() {
            clearConfirmTimer();
            clearResetTimer();
            isHolding = false;
            activePointerId = null;
            status = 'idle';
            button.removeAttribute('data-input');
            button.classList.remove('is-holding', 'is-confirmed');
            button.setAttribute('aria-busy', 'false');
            if (overlayEl) {
                overlayEl.style.transitionDuration = '180ms';
                overlayEl.style.transitionTimingFunction = 'cubic-bezier(0.23, 1, 0.32, 1)';
                overlayEl.style.transitionProperty = 'clip-path, -webkit-clip-path';
                overlayEl.style.clipPath = 'inset(0 100% 0 0)';
                overlayEl.style.webkitClipPath = 'inset(0 100% 0 0)';
            }
        }

        function completeHold() {
            if (!isHolding) return;
            isHolding = false;
            if (activePointerId !== null) {
                releasePointerCapture(activePointerId);
                activePointerId = null;
            }
            clearConfirmTimer();
            status = 'confirmed';
            button.classList.remove('is-holding');
            button.classList.add('is-confirmed');
            button.setAttribute('aria-busy', 'false');

            if (overlayEl) {
                overlayEl.style.transitionDuration = '0ms';
                overlayEl.style.clipPath = 'inset(0 0 0 0)';
                overlayEl.style.webkitClipPath = 'inset(0 0 0 0)';
            }

            const currentInputMode = inputMode;
            onConfirm(currentInputMode);

            if (resetAfter > 0) {
                resetTimer = setTimeout(function () {
                    resetToIdle();
                }, resetAfter);
            }
        }

        function cancelHold() {
            if (!isHolding) return;
            isHolding = false;
            if (activePointerId !== null) {
                releasePointerCapture(activePointerId);
                activePointerId = null;
            }
            clearConfirmTimer();
            status = 'idle';
            button.removeAttribute('data-input');
            button.classList.remove('is-holding');
            button.setAttribute('aria-busy', 'false');

            if (overlayEl) {
                overlayEl.style.transitionDuration = '180ms';
                overlayEl.style.transitionTimingFunction = 'cubic-bezier(0.23, 1, 0.32, 1)';
                overlayEl.style.transitionProperty = 'clip-path, -webkit-clip-path';
                overlayEl.style.clipPath = 'inset(0 100% 0 0)';
                overlayEl.style.webkitClipPath = 'inset(0 100% 0 0)';
            }

            onCancel();
        }

        function startHold(input) {
            if (button.disabled || status === 'confirmed' || isHolding) {
                return;
            }
            clearResetTimer();
            inputMode = input;
            button.dataset.input = input;
            isHolding = true;
            status = 'holding';
            button.classList.add('is-holding');
            button.setAttribute('aria-busy', 'true');

            const reduce = prefersReducedMotion();
            const animDuration = (reduce || input === 'keyboard') ? 0 : duration;

            if (overlayEl) {
                overlayEl.style.transitionDuration = animDuration + 'ms';
                overlayEl.style.transitionProperty = 'clip-path, -webkit-clip-path';
                overlayEl.style.transitionTimingFunction = 'linear';
                overlayEl.style.clipPath = 'inset(0 0 0 0)';
                overlayEl.style.webkitClipPath = 'inset(0 0 0 0)';
            }

            confirmTimer = setTimeout(completeHold, duration);
            onStart(input);
        }

        function handlePointerDown(e) {
            if (!e.isPrimary || e.button !== 0 || button.disabled || status === 'confirmed') {
                return;
            }
            activePointerId = e.pointerId;
            try {
                if (button.setPointerCapture) {
                    button.setPointerCapture(e.pointerId);
                }
            } catch (err) {}
            startHold('pointer');
        }

        function handlePointerMove(e) {
            if (!isHolding || activePointerId !== e.pointerId) return;
            const rect = button.getBoundingClientRect();
            const boundaryPadding = 8;
            const isOutside =
                e.clientX < rect.left - boundaryPadding ||
                e.clientX > rect.right + boundaryPadding ||
                e.clientY < rect.top - boundaryPadding ||
                e.clientY > rect.bottom + boundaryPadding;

            if (isOutside) {
                cancelHold();
            }
        }

        function handlePointerEnd(e) {
            if (activePointerId !== e.pointerId) return;
            cancelHold();
        }

        function handleKeyDown(e) {
            if (e.repeat || (e.key !== 'Enter' && e.key !== ' ')) return;
            e.preventDefault();
            startHold('keyboard');
        }

        function handleKeyUp(e) {
            if (e.key !== 'Enter' && e.key !== ' ') return;
            e.preventDefault();
            cancelHold();
        }

        button.addEventListener('pointerdown', handlePointerDown);
        button.addEventListener('pointermove', handlePointerMove);
        button.addEventListener('pointerup', handlePointerEnd);
        button.addEventListener('pointercancel', handlePointerEnd);
        button.addEventListener('lostpointercapture', cancelHold);
        button.addEventListener('keydown', handleKeyDown);
        button.addEventListener('keyup', handleKeyUp);
        button.addEventListener('blur', cancelHold);

        // Prevent accidental form submission on regular quick click
        button.addEventListener('click', function (e) {
            if (status !== 'confirmed') {
                e.preventDefault();
                e.stopPropagation();
            }
        });

        const instance = {
            cancel: cancelHold,
            complete: completeHold,
            reset: resetToIdle,
            destroy: function () {
                clearConfirmTimer();
                clearResetTimer();
                button.removeEventListener('pointerdown', handlePointerDown);
                button.removeEventListener('pointermove', handlePointerMove);
                button.removeEventListener('pointerup', handlePointerEnd);
                button.removeEventListener('pointercancel', handlePointerEnd);
                button.removeEventListener('lostpointercapture', cancelHold);
                button.removeEventListener('keydown', handleKeyDown);
                button.removeEventListener('keyup', handleKeyUp);
                button.removeEventListener('blur', cancelHold);
                delete button._holdToConfirm;
            }
        };

        button._holdToConfirm = instance;
        return instance;
    }
    window.initHoldToConfirm = initHoldToConfirm;

    function openConfirmModal(message, onConfirm, labels) {
        labels = labels || {};
        const prevFocused = document.activeElement;
        showBackdrop();
        document.body.style.overflow = 'hidden';
        const esc = function (s) {
            return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        };
        const isLogout = labels.type === 'logout' ||
            (labels.title && labels.title.toLowerCase().indexOf('log out') !== -1) ||
            (message && (message.toLowerCase().indexOf('log out') !== -1 || message.toLowerCase().indexOf('logout') !== -1));

        const isDeleteAccount = labels.type === 'delete_account' ||
            labels.hold === true ||
            (labels.title && /delete (your )?account/i.test(labels.title)) ||
            (message && /delete (your |this )?account/i.test(message));

        const modal = document.createElement('div');
        modal.className = 'modal modal-confirm' + (isLogout ? ' modal-logout' : '') + (isDeleteAccount ? ' modal-delete-account' : '') + ' open';
        modal.setAttribute('role', 'alertdialog');
        modal.setAttribute('aria-modal', 'true');
        modal.setAttribute('aria-labelledby', 'confirmModalTitle');
        modal.setAttribute('aria-describedby', 'confirmModalMsg');

        if (isLogout) {
            modal.innerHTML =
                '<div class="modal-head">' +
                    '<span class="modal-icon modal-icon-logout"><i class="fa-solid fa-right-from-bracket"></i></span>' +
                    '<h3 id="confirmModalTitle">' + esc(labels.title || 'Log out?') + '</h3>' +
                '</div>' +
                '<p class="modal-msg" id="confirmModalMsg">' + esc(message || 'Are you sure you want to log out of your account?') + '</p>' +
                '<div class="modal-actions">' +
                    '<button type="button" class="btn btn-ghost" data-modal-cancel>' + esc(labels.cancelText || 'Cancel') + '</button>' +
                    '<button type="button" class="btn btn-danger" data-modal-ok><i class="fa-solid fa-right-from-bracket"></i> ' + esc(labels.okText || 'Log out') + '</button>' +
                '</div>';
        } else if (isDeleteAccount) {
            const okText = labels.okText || 'Hold to delete';
            modal.innerHTML =
                '<div class="modal-head">' +
                    '<span class="modal-icon modal-icon-danger"><i class="fa-solid fa-triangle-exclamation"></i></span>' +
                    '<h3 id="confirmModalTitle">' + esc(labels.title || 'Delete account?') + '</h3>' +
                '</div>' +
                '<p class="modal-msg" id="confirmModalMsg">' + esc(message || 'Delete your account permanently? This action cannot be undone.') + '</p>' +
                '<div class="modal-hold-hint"><i class="fa-solid fa-hand-pointer"></i> Press and hold the button to confirm deletion</div>' +
                '<div class="modal-actions">' +
                    '<button type="button" class="btn btn-ghost" data-modal-cancel>' + esc(labels.cancelText || 'Cancel') + '</button>' +
                    '<button type="button" class="btn btn-danger btn-hold-confirm" data-modal-ok data-modal-hold="true"><i class="fa-solid fa-trash-can"></i> ' + esc(okText) + '</button>' +
                '</div>';
        } else {
            const msgLower = String(message || '').toLowerCase();
            const isCancelAction = msgLower.indexOf('cancel') !== -1;
            // Red is reserved for destructive actions; routine confirms
            // (duplicate, mark paid, send) get the calm brand button.
            const titleLower = String(labels.title || '').toLowerCase();
            const destructiveText = msgLower + ' ' + titleLower;
            const isDestructive = /delete|cancel|remove|reset|discard|deactivate|destroy/.test(destructiveText);
            const defaultCancel = isCancelAction ? 'No, keep booking' : 'Cancel';
            const defaultOk = labels.okText || confirmOkLabel(message) || (isCancelAction ? 'Yes, cancel' : 'Yes, continue');
            modal.innerHTML =
                '<div class="modal-head">' +
                    '<span class="modal-icon"><i class="fa-solid fa-triangle-exclamation"></i></span>' +
                    '<h3 id="confirmModalTitle">' + esc(labels.title || 'Are you sure?') + '</h3>' +
                '</div>' +
                '<p class="modal-msg" id="confirmModalMsg">' + esc(message) + '</p>' +
                '<div class="modal-actions">' +
                    '<button type="button" class="btn btn-ghost" data-modal-cancel>' + esc(labels.cancelText || defaultCancel) + '</button>' +
                    '<button type="button" class="' + (isDestructive ? 'btn btn-danger' : 'btn btn-primary') + '" data-modal-ok>' + esc(defaultOk) + '</button>' +
                '</div>';
        }
        document.body.appendChild(modal);

        const onEsc = function (e) {
            if (e.key === 'Escape') close();
            if (e.key === 'Tab') {
                const focusables = modal.querySelectorAll('button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])');
                if (!focusables.length) return;
                const first = focusables[0];
                const last = focusables[focusables.length - 1];
                if (e.shiftKey && document.activeElement === first) {
                    last.focus();
                    e.preventDefault();
                } else if (!e.shiftKey && document.activeElement === last) {
                    first.focus();
                    e.preventDefault();
                }
            }
        };
        document.addEventListener('keydown', onEsc);

        function close() {
            modal.classList.add('hide');
            document.removeEventListener('keydown', onEsc);
            document.body.style.overflow = '';
            setTimeout(function () {
                modal.remove();
                removeBackdropIfEmpty();
                if (prevFocused && typeof prevFocused.focus === 'function') prevFocused.focus();
            }, 220);
        }

        const backdrop = document.querySelector('.popup-backdrop');
        if (backdrop) {
            const onBackdrop = function () {
                close();
                backdrop.removeEventListener('click', onBackdrop);
            };
            backdrop.addEventListener('click', onBackdrop);
        }

        const closeBtn = modal.querySelector('.modal-x');
        if (closeBtn) closeBtn.addEventListener('click', close);
        const cancelBtn = modal.querySelector('[data-modal-cancel]');
        if (cancelBtn) cancelBtn.addEventListener('click', close);
        const okBtn = modal.querySelector('[data-modal-ok]');
        if (okBtn) {
            if (okBtn.hasAttribute('data-modal-hold') || isDeleteAccount || labels.hold) {
                initHoldToConfirm(okBtn, {
                    duration: labels.holdDuration || 1600,
                    resetAfter: 1800,
                    confirmedContent: '<i class="fa-solid fa-check" aria-hidden="true"></i> Confirmed',
                    onConfirm: function () {
                        setTimeout(function () {
                            close();
                            if (typeof onConfirm === 'function') onConfirm();
                        }, 280);
                    }
                });
            } else {
                okBtn.addEventListener('click', function () {
                    close();
                    if (typeof onConfirm === 'function') onConfirm();
                });
            }
        }
        // Focus the safe option: a stray Enter must never confirm a destructive action.
        setTimeout(function () { if (cancelBtn) cancelBtn.focus(); }, 40);
    }
    window.openConfirmModal = openConfirmModal;
    function openErrorModal(message, title, opts) {
        opts = opts || {};
        const prevFocused = document.activeElement;
        document.body.style.overflow = 'hidden';
        const esc = function (s) {
            return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        };
        const showButton = opts.button !== false;
        const btnLabel = opts.button === true ? 'Try again' : (opts.button || 'Try again');
        const backdrop = document.createElement('div');
        backdrop.className = 'msg-backdrop';
        backdrop.setAttribute('role', 'alertdialog');
        backdrop.setAttribute('aria-modal', 'true');
        const card = document.createElement('div');
        card.className = 'msg-card msg-error';
        card.innerHTML =
            '<button type="button" class="msg-close" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>' +
            '<div class="msg-icon"><i class="fa-solid fa-xmark"></i></div>' +
            '<h3 class="msg-title">' + esc(title || 'Error') + '</h3>' +
            '<p class="msg-text">' + esc(message) + '</p>' +
            (showButton ? '<button type="button" class="msg-btn msg-btn-error">' + esc(btnLabel) + '</button>' : '');
        backdrop.appendChild(card);
        document.body.appendChild(backdrop);

        function close() {
            if (card.classList.contains('hide')) return;
            card.classList.add('hide');
            document.removeEventListener('keydown', keyHandler);
            document.body.style.overflow = '';
            setTimeout(function () {
                backdrop.remove();
                if (prevFocused && typeof prevFocused.focus === 'function') prevFocused.focus();
            }, 220);
        }
        const closeBtn = card.querySelector('.msg-close');
        if (closeBtn) closeBtn.addEventListener('click', close);
        const btn = card.querySelector('.msg-btn');
        if (btn) btn.addEventListener('click', close);
        backdrop.addEventListener('click', function (e) { if (e.target === backdrop) close(); });
        function keyHandler(e) {
            if (e.key === 'Escape') { close(); }
            if (e.key === 'Tab') {
                const focusables = card.querySelectorAll('button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])');
                if (!focusables.length) return;
                const first = focusables[0];
                const last = focusables[focusables.length - 1];
                if (e.shiftKey && document.activeElement === first) {
                    last.focus();
                    e.preventDefault();
                } else if (!e.shiftKey && document.activeElement === last) {
                    first.focus();
                    e.preventDefault();
                }
            }
        }
        document.addEventListener('keydown', keyHandler);
        setTimeout(function () { (btn || closeBtn).focus(); }, 40);
    }
    window.openErrorModal = openErrorModal;
    document.querySelectorAll('[data-error-modal-msg]').forEach(function (el) {
        const pws = document.querySelectorAll('.form-card input[type="password"]');
        if (pws.length) {
            pws.forEach(function (p) {
                const group = p.closest('.form-group');
                if (group) group.classList.add('has-error');
            });
            setTimeout(function () { if (pws[0]) pws[0].focus(); }, 150);
        }
        openErrorModal(el.getAttribute('data-error-modal-msg'), el.getAttribute('data-error-modal-title'));
    });
    const msgCards = document.querySelectorAll('.msg-card');
    msgCards.forEach(function (card) {
        const btn = card.querySelector('.msg-btn');
        if (btn) {
            btn.addEventListener('click', function () {
                const back = btn.getAttribute('data-msg-back');
                dismissMsgCard(card);
                if (back) setTimeout(function () { window.location.href = back; }, 200);
            });
        }
        const closeBtn = card.querySelector('.msg-close');
        if (closeBtn) closeBtn.addEventListener('click', function () { dismissMsgCard(card); });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && !card.classList.contains('hide')) dismissMsgCard(card);
        });
    });

    // Chrome only allows navigator.vibrate() after a real user gesture -
    // calling it earlier logs a blocked-call error in the console.
    let userGestured = false;
    document.addEventListener('pointerdown', function () { userGestured = true; }, { once: true, capture: true, passive: true });

    function initToast(t) {
        if (!t || t.__toast_init) return;
        t.__toast_init = true;

        const close = t.querySelector('.toast-close');
        if (close) close.addEventListener('click', function () { dismissToast(t); });
        const isError = t.classList.contains('toast-error');
        const isWarning = t.classList.contains('toast-warning');
        const hasRichDetail = !!t.querySelector('.toast-why, .toast-how, .toast-fix, .toast-actions');

        // Auto-dismiss window (spec: 4-5s default, errors/warnings linger a touch longer).
        // Explicit per-toast override: data-duration="8000" or showToast({duration: 8000}).
        const hasExplicitDuration = !!t.dataset.duration;
        let delay = parseInt(t.dataset.duration, 10);
        if (!delay || isNaN(delay)) {
            delay = (isError || isWarning) ? (hasRichDetail ? 6000 : 5000) : 4500;
        }

        t.style.setProperty('--toast-duration', delay + 'ms');

        // Inline toasts (render_inline / subscription banners) are statements, not
        // notifications: they stay until dismissed or the form is resubmitted.
        const isInline = t.classList.contains('toast-inline');

        let timer = null;
        const startTimer = function () {
            if (isInline && !hasExplicitDuration) return;
            // stay paused while hovered or while keyboard focus is inside the toast
            if (!timer && !t.matches(':hover') && !t.contains(document.activeElement)) {
                t.classList.remove('is-paused');
                timer = setTimeout(function () { dismissToast(t); }, delay);
            }
        };
        const stopTimer = function () {
            t.classList.add('is-paused');
            if (timer) {
                clearTimeout(timer);
                timer = null;
            }
        };

        startTimer();

        // Pause on mouse hover and while keyboard focus is inside the toast
        t.addEventListener('mouseenter', stopTimer);
        t.addEventListener('mouseleave', startTimer);
        t.addEventListener('focusin', stopTimer);
        t.addEventListener('focusout', function (e) {
            if (!t.contains(e.relatedTarget)) startTimer();
        });

        // Touch gestures: hold to pause + swipe up/flick to dismiss immediately
        let touchStartY = 0;
        let touchDeltaY = 0;
        let isTouching = false;

        t.addEventListener('touchstart', function (e) {
            if (e.touches && e.touches.length === 1) {
                touchStartY = e.touches[0].clientY;
                touchDeltaY = 0;
                isTouching = true;
                stopTimer();
            }
        }, { passive: true });

        t.addEventListener('touchmove', function (e) {
            if (!isTouching || !e.touches || e.touches.length !== 1) return;
            touchDeltaY = e.touches[0].clientY - touchStartY;
            if (touchDeltaY < 0) {
                // Swiping up towards top edge: smoothly follow finger
                t.style.transform = 'translateY(' + (touchDeltaY * 0.85) + 'px)';
                t.style.opacity = Math.max(0.15, 1 + touchDeltaY / 140);
            }
        }, { passive: true });

        t.addEventListener('touchend', function () {
            if (!isTouching) return;
            isTouching = false;
            if (touchDeltaY < -32) {
                // User swiped up with intention: dismiss immediately
                dismissToast(t);
            } else {
                // Snap back smoothly
                t.style.transform = '';
                t.style.opacity = '';
                startTimer();
            }
        }, { passive: true });

        t.addEventListener('touchcancel', function () {
            isTouching = false;
            t.style.transform = '';
            t.style.opacity = '';
            startTimer();
        }, { passive: true });

        // Tactile haptic feedback for errors - only after a real user gesture
        if (isError && userGestured && typeof navigator !== 'undefined' && navigator.vibrate) {
            try { navigator.vibrate([15, 35, 15]); } catch (_) {}
        }

        // Announce toast to screen readers (title + message when a title exists)
        var toastMsg = t.querySelector('.toast-msg');
        if (toastMsg) announceToScreenReader(t.dataset.announce || toastMsg.textContent);
        if (isError) {
            highlightPasswordError(t);
        }
    }

    toasts.forEach(initToast);

    // ---- Universal toast / notification API -------------------------------
    // showToast({ type, title, message, duration, actionText, onAction, position })
    //   type:     'success' | 'error' | 'warning' | 'info' (default 'info')
    //   duration: ms before auto-dismiss (default 4500, errors/warnings 5000-6000)
    //   position: 'top-right' (default) | 'top-center' | 'bottom-right' | 'bottom-center'
    //   actionText + onAction: inline action button with click callback
    //   actionLabel + actionUrl: legacy link action (renders .toast-fix anchor)
    const TOAST_POSITIONS = ['top-right', 'top-center', 'bottom-right', 'bottom-center'];
    const TOAST_MAX_STACK = 4;
    const TOAST_ICONS = {
        success: 'fa-circle-check',
        error: 'fa-circle-xmark',
        warning: 'fa-triangle-exclamation',
        info: 'fa-circle-info'
    };

    function toastContainer(position) {
        let wrap = document.querySelector('.toast-wrap[data-pos="' + position + '"]');
        if (!wrap) {
            wrap = document.createElement('div');
            wrap.className = 'toast-wrap';
            wrap.setAttribute('data-pos', position);
            document.body.appendChild(wrap);
        }
        return wrap;
    }

    function showToast(opts) {
        opts = opts || {};
        let type = String(opts.type || 'info').toLowerCase();
        if (type === 'danger' || type === 'fail' || type === 'failed') type = 'error';
        if (type === 'warn') type = 'warning';
        if (!TOAST_ICONS[type]) type = 'info';

        const message = opts.message || opts.text || '';
        const title = opts.title || '';
        if (!message && !title) return null;

        let position = opts.position || opts.pos || 'top-right';
        if (TOAST_POSITIONS.indexOf(position) === -1 || position === 'bottom-center' || position === 'bottom-right') {
            position = 'top-right';
        }

        const esc = function (s) {
            return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        };

        const wrap = toastContainer(position);

        // cap the visible stack: dismiss the oldest live toasts beyond the max
        let live = wrap.querySelectorAll('.toast:not(.hide)');
        while (live.length >= TOAST_MAX_STACK) {
            dismissToast(live[0]);
            live = wrap.querySelectorAll('.toast:not(.hide)');
        }

        const t = document.createElement('div');
        t.className = 'toast toast-' + type;
        if (opts.className) t.className += ' ' + opts.className;
        if (opts.duration) t.setAttribute('data-duration', String(opts.duration));

        const assertive = (type === 'error' || type === 'warning');
        t.setAttribute('role', assertive ? 'alert' : 'status');
        t.setAttribute('aria-live', assertive ? 'assertive' : 'polite');
        if (opts.id) t.id = opts.id;

        const iconClass = opts.icon || ('fa-solid ' + TOAST_ICONS[type]);
        let html = '<div class="toast-icon"><i class="' + esc(iconClass) + '" aria-hidden="true"></i></div>';
        html += '<div class="toast-content">';
        if (title) html += '<p class="toast-title">' + esc(title) + '</p>';
        html += '<div class="toast-msg"><span>' + esc(message) + '</span>';
        if (opts.why) html += '<span class="toast-why">' + esc(opts.why) + '</span>';
        if (opts.how) html += '<span class="toast-how">' + esc(opts.how) + '</span>';
        html += '</div>';

        const actionText = opts.actionText || opts.actionLabel;
        if (actionText || opts.actionUrl) {
            html += '<div class="toast-actions">';
            if (opts.actionUrl) {
                html += '<a href="' + esc(opts.actionUrl) + '" class="toast-fix">' + esc(actionText || 'View') + '</a>';
            } else {
                html += '<button type="button" class="toast-action" data-toast-action>' + esc(actionText) + '</button>';
            }
            html += '</div>';
        }
        html += '</div>';

        if (opts.dismissible !== false) {
            html += '<button type="button" class="toast-close" aria-label="Dismiss"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>';
        }
        if (opts.progress !== false) {
            html += '<div class="toast-progress" aria-hidden="true"></div>';
        }

        t.innerHTML = html;
        t.dataset.announce = (title ? title + '. ' : '') + (message || '');
        wrap.appendChild(t);

        const actionBtn = t.querySelector('[data-toast-action]');
        if (actionBtn) {
            actionBtn.addEventListener('click', function () {
                if (typeof opts.onAction === 'function') {
                    try { opts.onAction(t); } catch (_) {}
                }
                dismissToast(t);
            });
        }

        initToast(t);
        t.dismiss = function () { dismissToast(t); };
        return t;
    }

    window.showToast = showToast;
    window.GoalSpace = window.GoalSpace || {};
    window.GoalSpace.showToast = showToast;
    // legacy entry point kept for existing call sites (booking.js, etc.)
    window.GoalSpace.toast = function (opts) { return showToast(opts || {}); };

    // Escape dismisses visible toasts - but never while a dialog owns the key
    // (the confirm / error dialogs close themselves), and never the persistent
    // inline toasts, which stay until the user dismisses them.
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        if (document.querySelector('.modal.open, .msg-backdrop, .popup-backdrop')) return;
        document.querySelectorAll('.toast:not(.hide)').forEach(function (t) {
            if (t.classList.contains('toast-inline')) return;
            dismissToast(t);
        });
    });
    function highlightPasswordError(toast) {
        const card = toast.closest('.form-card');
        const scope = card || document;
        const pws = scope.querySelectorAll('input[type="password"]');
        if (!pws.length) return;
        pws.forEach(function (p) {
            const group = p.closest('.form-group');
            if (group) group.classList.add('has-error');
        });
        setTimeout(function () { pws[0].focus(); }, 120);
        pws.forEach(function (p) {
            const group = p.closest('.form-group');
            p.addEventListener('input', function () { if (group) group.classList.remove('has-error'); }, { once: true });
        });
    }

    function clearRestoredPasswords() {
        document.querySelectorAll('input[type="password"]').forEach(function (p) {
            if (p.value) p.value = '';
        });
    }
    clearRestoredPasswords();
    window.addEventListener('load', clearRestoredPasswords);
    window.addEventListener('pageshow', clearRestoredPasswords);
    setTimeout(clearRestoredPasswords, 200);

    /* Mobile: expandable table rows (≤720px) - tap summary to reveal detail cells */
    function syncTableAria() {
        var isMobile = window.matchMedia('(max-width: 720px)').matches;
        document.querySelectorAll('.table-wrap tbody tr:not(.table-empty):not(.table-total)').forEach(function (tr) {
            if (isMobile) {
                if (!tr.hasAttribute('aria-expanded')) tr.setAttribute('aria-expanded', 'false');
                tr.setAttribute('tabindex', '0');
            } else {
                tr.removeAttribute('aria-expanded');
                tr.removeAttribute('tabindex');
            }
        });
    }
    syncTableAria();
    window.addEventListener('resize', syncTableAria);

    document.addEventListener('click', function (e) {
        if (window.matchMedia('(min-width: 721px)').matches) return;
        const tr = e.target.closest('.table-wrap tbody tr');
        if (!tr) return;
        if (tr.classList.contains('table-empty') || tr.classList.contains('table-total')) return;
        if (e.target.closest('a, button, input, select, textarea, label, form, [role="button"]')) return;
        const open = !tr.classList.contains('is-open');
        tr.classList.toggle('is-open', open);
        tr.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    document.addEventListener('keydown', function (e) {
        if (window.matchMedia('(min-width: 721px)').matches) return;
        if (e.key !== 'Enter' && e.key !== ' ') return;
        const tr = e.target.closest && e.target.closest('.table-wrap tbody tr');
        if (!tr || tr.classList.contains('table-empty') || tr.classList.contains('table-total')) return;
        if (e.target !== tr) return;
        e.preventDefault();
        const open = !tr.classList.contains('is-open');
        tr.classList.toggle('is-open', open);
        tr.setAttribute('aria-expanded', open ? 'true' : 'false');
    });

    document.querySelectorAll('a[href^="#"]').forEach(function (a) {
        a.addEventListener('click', function (e) {
            const targetId = this.getAttribute('href');
            if (targetId.length < 2) { return; }
            const el = document.getElementById(targetId.slice(1));
            if (el) {
                e.preventDefault();
                const y = el.getBoundingClientRect().top + window.pageYOffset - 90;
                window.scrollTo({ top: y, behavior: 'smooth' });
            }
        });
    });

    /* Header search with debounced suggestions (desktop bar + mobile overlay) */
    const base = (document.body.getAttribute('data-base') || '').replace(/\/$/, '');

    function wireHeaderSearch(root) {
        if (!root) { return null; }
        const input = root.querySelector('input[type="search"]');
        const panel = root.querySelector('.hs-panel');
        if (!input || !panel) { return null; }
        let timer = null;
        let abort = null;
        let items = [];
        let active = -1;

        function escText(v) {
            const d = document.createElement('div');
            d.textContent = v;
            return d.innerHTML;
        }
        function show() { panel.hidden = false; input.setAttribute('aria-expanded', 'true'); panel.setAttribute('role', 'listbox'); }
        function hide() {
            panel.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            items = []; active = -1;
        }

        function itemEl(item) {
            const a = document.createElement('a');
            a.className = 'hs-item';
            a.setAttribute('role', 'option');
            a.href = base + '/courts/' + item.id;
            const thumb = document.createElement('span');
            thumb.className = 'hs-thumb';
            if (item.img) {
                const im = document.createElement('img');
                im.src = base + '/uploads/grounds/' + encodeURIComponent(item.img);
                im.alt = '';
                im.referrerPolicy = 'no-referrer';
                thumb.appendChild(im);
            } else {
                thumb.innerHTML = '<i class="fa-solid fa-futbol"></i>';
            }
            a.appendChild(thumb);
            const meta = document.createElement('span');
            meta.className = 'hs-meta';
            const b = document.createElement('b');
            b.textContent = item.name;
            const s = document.createElement('span');
            s.textContent = item.location + ' · Rs ' + (Number(item.price) || 0).toLocaleString('en-NP');
            meta.appendChild(b);
            meta.appendChild(s);
            a.appendChild(meta);
            const go = document.createElement('i');
            go.className = 'fa-solid fa-angle-right hs-go';
            a.appendChild(go);
            return a;
        }

        function render(q) {
            if (items.length === 0) {
                panel.innerHTML = '<div class="hs-empty">No courts match "<b>' + escText(q) + '</b>"</div>';
            } else {
                const frag = document.createDocumentFragment();
                const showItems = items.slice(0, 5);
                showItems.forEach(function (it) { frag.appendChild(itemEl(it)); });
                const foot = document.createElement('a');
                foot.className = 'hs-foot';
                foot.href = base + '/pages/courts.php?q=' + encodeURIComponent(q);
                foot.innerHTML = '<i class="fa-solid fa-magnifying-glass"></i> View all matches for "' + escText(q) + '"';
                panel.innerHTML = '';
                panel.appendChild(frag);
                panel.appendChild(foot);
            }
            active = -1;
            show();
        }

        function fetchSuggest(q) {
            if (abort) { abort.abort(); }
            abort = new AbortController();
            fetch(base + '/ajax/search_suggest.php?q=' + encodeURIComponent(q), {
                signal: abort.signal
            }).then(function (r) {
                if (!r.ok) { throw new Error(r.status); }
                return r.json();
            }).then(function (data) {
                if (input.value.trim() !== q) { return; }
                items = (data && data.results) ? data.results : [];
                render(q);
            }).catch(function (err) {
                if (err && err.name === 'AbortError') { return; }
                if (input.value.trim() === q) { hide(); }
            }).finally(function () { abort = null; });
        }

        function move(dir) {
            const rows = panel.querySelectorAll('.hs-item');
            if (!rows.length) { return; }
            active = (active + dir + rows.length) % rows.length;
            rows.forEach(function (r, i) { r.classList.toggle('active', i === active); });
            const el = rows[active];
            if (el) { el.scrollIntoView({ block: 'nearest' }); }
        }

        input.addEventListener('input', function () {
            const v = input.value.trim();
            clearTimeout(timer);
            if (!v) {
                if (abort) { abort.abort(); }
                panel.innerHTML = '';
                hide();
                return;
            }
            timer = setTimeout(function () { fetchSuggest(v); }, 300);
        });

        input.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { hide(); input.blur(); }
            else if (e.key === 'ArrowDown') { move(1); e.preventDefault(); }
            else if (e.key === 'ArrowUp') { move(-1); e.preventDefault(); }
            else if (e.key === 'Enter' && active >= 0 && items[active]) {
                e.preventDefault();
                window.location.href = base + '/courts/' + items[active].id;
            }
        });

        document.addEventListener('pointerdown', function (e) {
            if (!root.contains(e.target)) { hide(); }
        });

        return { show, hide, clear: function () { panel.innerHTML = ''; hide(); } };
    }

    wireHeaderSearch(document.querySelector('.header-search-wrap'));

    const hsOverlay = document.getElementById('hsOverlay');
    const hsToggle = document.getElementById('headerSearchToggle');
    const hsScrim = document.getElementById('hsScrim');
    if (hsOverlay && hsToggle) {
        const overlay = wireHeaderSearch(hsOverlay);

        function overlayOpen() {
            hsOverlay.hidden = false;
            hsOverlay.classList.remove('closing');
            void hsOverlay.offsetWidth;
            hsOverlay.classList.add('open');
            hsToggle.setAttribute('aria-expanded', 'true');
            if (hsScrim) { hsScrim.classList.add('show'); hsScrim.classList.remove('closing'); }
            document.body.classList.add('search-open');
            document.documentElement.classList.add('search-open');
            if (typeof syncPopupScrollLock === 'function') syncPopupScrollLock();
            const inp = hsOverlay.querySelector('input[type="search"]');
            if (inp) { setTimeout(function () { inp.focus(); }, 30); }
        }
        function overlayClose() {
            if (!hsOverlay.classList.contains('open')) return;
            hsOverlay.classList.remove('open');
            hsOverlay.classList.add('closing');
            if (hsScrim) { hsScrim.classList.add('closing'); }
            hsToggle.setAttribute('aria-expanded', 'false');
            document.body.classList.remove('search-open');
            document.documentElement.classList.remove('search-open');
            if (typeof syncPopupScrollLock === 'function') syncPopupScrollLock();
            setTimeout(function () {
                hsOverlay.hidden = true;
                hsOverlay.classList.remove('closing');
                if (hsScrim) { hsScrim.classList.remove('show', 'closing'); }
                if (overlay) { overlay.clear(); }
            }, 270);
        }

        hsToggle.addEventListener('click', overlayOpen);
        const overlayCloseBtn = hsOverlay.querySelector('.hs-overlay-close');
        if (overlayCloseBtn) { overlayCloseBtn.addEventListener('click', overlayClose); }
        if (hsScrim) { hsScrim.addEventListener('click', overlayClose); }
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && !hsOverlay.hidden) { overlayClose(); }
        });
    }


    /* ---- Dark/light theme toggle ---- */
    const themeToggle = document.getElementById('themeToggle');
    const themeIcon = document.getElementById('themeIcon');
    const THEME_KEY = 'goalspace-theme';
    function themeSystemPrefersDark() {
        return window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
    }
    function themeFromStorage() {
        try { return localStorage.getItem(THEME_KEY); } catch (e) { return null; }
    }
    function currentTheme() {
        const saved = themeFromStorage();
        if (saved === 'dark') return 'dark';
        if (saved === 'light') return 'light';
        if (saved === 'system') return themeSystemPrefersDark() ? 'dark' : 'light';
        return 'light'; // default theme when nothing is saved
    }
    function syncThemeUI(theme) {
        const isDark = theme === 'dark';
        themeToggle.setAttribute('aria-pressed', isDark ? 'true' : 'false');
        themeToggle.setAttribute('aria-label', (isDark ? 'Disable' : 'Enable') + ' dark mode');
        if (themeIcon) {
            themeIcon.className = 'fa-solid ' + (isDark ? 'fa-sun' : 'fa-moon');
        }
    }
    function applyTheme(theme) {
        // Instant switch: mark transitions off and flip data-theme in the
        // same frame so both land in a single recalculation/paint. (The
        // old always-injected <style> plus a forced getComputedStyle
        // caused extra synchronous recalcs that blocked the paint.)
        const root = document.documentElement;
        root.classList.add('theme-switching');
        root.setAttribute('data-theme', theme);
        const colorSchemeMeta = document.querySelector('meta[name="color-scheme"]');
        if (colorSchemeMeta) {
            colorSchemeMeta.content = theme === 'dark' ? 'dark' : (theme === 'light' ? 'light' : 'light dark');
        }
        const themeColorMeta = document.querySelector('meta[name="theme-color"]');
        if (themeColorMeta) {
            themeColorMeta.content = theme === 'dark' ? '#0a0f0c' : '#ffffff';
        }
        if (themeToggle) { syncThemeUI(theme); }

        // Sync settings options if present on page
        const themeOptions = document.getElementById('themeOptions');
        if (themeOptions) {
            const opts = themeOptions.querySelectorAll('.theme-option');
            for (let i = 0; i < opts.length; i++) {
                const active = opts[i].getAttribute('data-theme') === theme;
                opts[i].classList.toggle('active', active);
                opts[i].setAttribute('aria-checked', active ? 'true' : 'false');
            }
        }

        // Restore transitions two frames later (after the new theme has
        // painted), without forcing a synchronous reflow in between.
        requestAnimationFrame(function () {
            requestAnimationFrame(function () {
                root.classList.remove('theme-switching');
            });
        });
    }
    window.applyTheme = applyTheme;

    if (window.matchMedia) {
        window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', function () {
            const stored = themeFromStorage();
            if (!stored || stored === 'system') {
                applyTheme(currentTheme());
            }
        });
    }

    window.addEventListener('storage', function (e) {
        if (e.key === THEME_KEY) {
            applyTheme(currentTheme());
        }
    });

    if (themeToggle) {
        applyTheme(currentTheme());
        themeToggle.addEventListener('click', function () {
            const next = document.documentElement.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
            applyTheme(next);
            try { localStorage.setItem(THEME_KEY, next); } catch (e) { /* storage unavailable */ }
        });
    }

    /* ---- Favorites (saved courts) toggle (optimistic UI) ---- */
    document.addEventListener('click', function (e) {
        const btn = e.target.closest('.fav-toggle');
        if (!btn) return;
        e.preventDefault();
        e.stopPropagation();
        if (btn.disabled) return;
        const id = btn.getAttribute('data-ground-id');
        const url = btn.getAttribute('data-url') || (document.body.getAttribute('data-base') || '') + 'ajax/favorite.php';
        const csrf = btn.getAttribute('data-csrf') || document.body.getAttribute('data-csrf') || (document.querySelector('input[name="csrf_token"]') || {}).value;
        const prevSaved = btn.getAttribute('data-saved') === '1' ? 1 : 0;
        const nextSaved = prevSaved ? 0 : 1;
        const icon = btn.querySelector('i');
        btn.disabled = true;
        btn.setAttribute('data-saved', String(nextSaved));
        btn.classList.toggle('saved', nextSaved === 1);
        const favText = btn.querySelector('.fav-text');
        btn.setAttribute('aria-pressed', nextSaved === 1 ? 'true' : 'false');
        btn.setAttribute('aria-label', nextSaved === 1 ? 'Remove from saved courts' : 'Save this court');
        btn.title = nextSaved === 1 ? 'Remove from saved courts' : 'Save this court';
        if (favText) favText.textContent = nextSaved === 1 ? 'Saved' : 'Save';
        if (icon) {
            icon.classList.toggle('fa-solid', nextSaved === 1);
            icon.classList.toggle('fa-regular', nextSaved !== 1);
        }
        const fd = new URLSearchParams();
        fd.append('id', id);
        fd.append('csrf_token', csrf || '');
        fetch(url, { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.json(); })
            .then(function (json) {
                btn.disabled = false;
                if (json && json.ok) {
                    const saved = json.saved === 1 ? 1 : 0;
                    btn.setAttribute('data-saved', String(saved));
                    btn.classList.toggle('saved', saved === 1);
                    btn.setAttribute('aria-pressed', saved === 1 ? 'true' : 'false');
                    btn.setAttribute('aria-label', saved === 1 ? 'Remove from saved courts' : 'Save this court');
                    btn.title = saved === 1 ? 'Remove from saved courts' : 'Save this court';
                    if (favText) favText.textContent = saved === 1 ? 'Saved' : 'Save';
                    if (icon) {
                        icon.classList.toggle('fa-solid', saved === 1);
                        icon.classList.toggle('fa-regular', saved !== 1);
                    }
                    const cardEl = btn.closest('.card, .ground-hero, .detail-box, .ground-title-row') || document;
                    const courtTitleEl = cardEl.querySelector('.card-title, .ground-title, h1');
                    const rawName = btn.getAttribute('data-ground-name') || (json && json.name) || (courtTitleEl ? courtTitleEl.textContent : '') || 'Court';
                    const courtName = rawName.trim();

                    const msgText = courtName + (saved === 1 ? ' added to favorites' : ' removed from favorites');
                    const textLen = msgText.length;
                    const duration = Math.min(4800, Math.max(2600, textLen * 50 + 1200));

                    if (window.GoalSpace && window.GoalSpace.showToast) {
                        window.GoalSpace.showToast({
                            type: saved === 1 ? 'success' : 'info',
                            message: msgText,
                            position: 'top-right',
                            className: 'toast-fav',
                            icon: saved === 1 ? 'fa-solid fa-heart' : 'fa-regular fa-heart',
                            dismissible: true,
                            progress: true,
                            duration: duration
                        });
                    }
                } else {
                    btn.setAttribute('data-saved', String(prevSaved));
                    btn.classList.toggle('saved', prevSaved === 1);
                    if (icon) {
                        icon.classList.toggle('fa-solid', prevSaved === 1);
                        icon.classList.toggle('fa-regular', prevSaved !== 1);
                    }
                    const errMsg = (json && json.error) ? json.error : 'Could not update saved courts.';
                    if (window.GoalSpace && window.GoalSpace.toast) {
                        window.GoalSpace.toast({ type: 'error', message: errMsg });
                    } else if (typeof openErrorModal === 'function') {
                        openErrorModal('Could not save', errMsg);
                    }
                }
            })
            .catch(function () {
                btn.disabled = false;
                btn.setAttribute('data-saved', String(prevSaved));
                btn.classList.toggle('saved', prevSaved === 1);
                if (icon) {
                    icon.classList.toggle('fa-solid', prevSaved === 1);
                    icon.classList.toggle('fa-regular', prevSaved !== 1);
                }
                const netMsg = 'Network connection issue. Please try again.';
                if (window.GoalSpace && window.GoalSpace.toast) {
                    window.GoalSpace.toast({ type: 'error', message: netMsg });
                } else if (typeof openErrorModal === 'function') {
                    openErrorModal('Could not save', netMsg);
                }
            });
    });

    /* ======================================================================
       GoalSpace Custom Select Enhancer
       Replaces native OS dropdowns with custom styled GoalSpace dropdowns
       ====================================================================== */
    function initCustomSelect(select) {
        if (!select || select.dataset.gsEnhanced || select.hasAttribute('data-native') || select.multiple) return;
        select.dataset.gsEnhanced = 'true';

        // Check if inside specific containers
        const parentSearchField = select.closest('.search-field');
        const parentHqsField = select.closest('.hqs-field');
        const parentRoleSwitch = select.closest('.role-switch');
        const parentFormGroup = select.closest('.form-group');
        const parentHeroSearch = select.closest('.hero-quick-search');
        const parentHeroSection = select.closest('.hero--tubik');

        // Wrapper
        const wrapper = document.createElement('div');
        wrapper.className = 'gs-select';
        if (select.disabled) wrapper.classList.add('is-disabled');
        if (select.classList.contains('hqs-select')) wrapper.classList.add('gs-select-hqs');
        if (parentSearchField) wrapper.classList.add('gs-select-search');
        if (parentRoleSwitch) wrapper.classList.add('gs-select-compact');

        // Trigger button
        const trigger = document.createElement('button');
        trigger.type = 'button';
        trigger.className = 'gs-select-trigger';
        trigger.setAttribute('aria-haspopup', 'listbox');
        trigger.setAttribute('aria-expanded', 'false');
        if (select.disabled) trigger.disabled = true;
        if (select.id) trigger.setAttribute('id', select.id + '-trigger');
        if (select.getAttribute('aria-label')) trigger.setAttribute('aria-label', select.getAttribute('aria-label'));

        // Label
        const labelSpan = document.createElement('span');
        labelSpan.className = 'gs-select-label';

        // Arrow
        const arrowSpan = document.createElement('span');
        arrowSpan.className = 'gs-select-arrow';
        arrowSpan.setAttribute('aria-hidden', 'true');
        arrowSpan.innerHTML = '<svg width="10" height="6" viewBox="0 0 10 6" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M1 1L5 5L9 1" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>';

        trigger.appendChild(labelSpan);
        trigger.appendChild(arrowSpan);

        // Dropdown menu
        const dropdown = document.createElement('div');
        dropdown.className = 'gs-select-dropdown';
        dropdown.setAttribute('role', 'listbox');
        if (select.id) dropdown.setAttribute('aria-labelledby', select.id + '-trigger');

        // Reorganize DOM: place wrapper where select was, put select inside wrapper
        select.parentNode.insertBefore(wrapper, select);
        wrapper.appendChild(select);
        wrapper.appendChild(trigger);
        wrapper.appendChild(dropdown);

        // Hide native select visually
        select.classList.add('gs-native-select-hidden');
        select.setAttribute('tabindex', '-1');
        select.setAttribute('aria-hidden', 'true');

        let typeaheadBuffer = '';
        let typeaheadTimer = null;

        function updateTriggerLabel() {
            const selectedOpt = select.selectedOptions && select.selectedOptions[0];
            const text = selectedOpt ? selectedOpt.textContent.trim() : (select.options[0] ? select.options[0].textContent.trim() : '');
            // Hero time slot: split "Morning (06:00 - 12:00)" into period + range
            // so the phone layout can hide the period and still show the times.
            const slotMatch = select.id === 'hqsSlot'
                ? text.match(/^(.*?)\s*\((\d{1,2}:\d{2})\s*[-–]\s*(\d{1,2}:\d{2})\)$/)
                : null;
            if (slotMatch) {
                labelSpan.textContent = '';
                const periodSpan = document.createElement('span');
                periodSpan.className = 'gs-label-period';
                periodSpan.textContent = slotMatch[1].trim();
                const timeSpan = document.createElement('span');
                timeSpan.className = 'gs-label-time';
                timeSpan.textContent = slotMatch[2] + '–' + slotMatch[3];
                const shortSpan = document.createElement('span');
                shortSpan.className = 'gs-label-time-short';
                const to12 = function (hm) {
                    const parts = hm.split(':');
                    let h = Number(parts[0]);
                    const suffix = h >= 12 ? 'pm' : 'am';
                    h = h % 12;
                    if (h === 0) h = 12;
                    return h + suffix;
                };
                shortSpan.textContent = to12(slotMatch[2]) + '–' + to12(slotMatch[3]);
                labelSpan.appendChild(periodSpan);
                labelSpan.appendChild(timeSpan);
                labelSpan.appendChild(shortSpan);
            } else {
                labelSpan.textContent = text;
            }
            labelSpan.title = text;
            trigger.title = text;
        }

        let gsOptSeq = 0;
        function setActiveDescendant(optEl) {
            if (!optEl) {
                trigger.removeAttribute('aria-activedescendant');
                return;
            }
            if (!optEl.id) {
                optEl.id = 'gso-' + (++gsOptSeq) + '-' + Math.random().toString(36).slice(2, 8);
            }
            trigger.setAttribute('aria-activedescendant', optEl.id);
        }

        function createOptionElement(opt) {
            const optEl = document.createElement('div');
            optEl.className = 'gs-select-option';
            optEl.setAttribute('role', 'option');
            optEl.dataset.value = opt.value;
            const isSel = opt.selected;
            if (isSel) {
                optEl.classList.add('is-selected');
                optEl.setAttribute('aria-selected', 'true');
            } else {
                optEl.setAttribute('aria-selected', 'false');
            }
            if (opt.disabled) {
                optEl.classList.add('is-disabled');
                optEl.setAttribute('aria-disabled', 'true');
            }

            const textEl = document.createElement('span');
            textEl.className = 'gs-select-option-text';
            const rawText = opt.textContent.trim();
            optEl.title = rawText;

            const timeMatch = rawText.match(/^(.*?)\s*(\([0-9]{1,2}:[0-9]{2}\s*[-–]\s*[0-9]{1,2}:[0-9]{2}\))$/);
            if (timeMatch) {
                const titleSpan = document.createElement('span');
                titleSpan.className = 'gs-opt-title';
                titleSpan.textContent = timeMatch[1].trim();

                const timeSpan = document.createElement('span');
                timeSpan.className = 'gs-opt-time';
                timeSpan.textContent = timeMatch[2].trim();

                textEl.appendChild(titleSpan);
                textEl.appendChild(timeSpan);
            } else {
                textEl.textContent = rawText;
            }

            const checkEl = document.createElement('span');
            checkEl.className = 'gs-select-check';
            checkEl.setAttribute('aria-hidden', 'true');
            checkEl.innerHTML = '<svg width="13" height="13" viewBox="0 0 14 14" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M2.75 7.25L5.5 10L11.25 4.25" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';

            optEl.appendChild(textEl);
            optEl.appendChild(checkEl);

            optEl.addEventListener('click', function (e) {
                e.stopPropagation();
                if (opt.disabled) return;
                chooseValue(opt.value);
            });

            return optEl;
        }

        function buildOptions() {
            dropdown.innerHTML = '';
            const children = select.children;
            for (let i = 0; i < children.length; i++) {
                const child = children[i];
                if (child.tagName === 'OPTGROUP') {
                    const groupEl = document.createElement('div');
                    groupEl.className = 'gs-select-group';
                    const groupLabel = document.createElement('div');
                    groupLabel.className = 'gs-select-group-label';
                    groupLabel.textContent = child.label;
                    groupEl.appendChild(groupLabel);

                    const subOpts = child.children;
                    for (let j = 0; j < subOpts.length; j++) {
                        if (subOpts[j].tagName === 'OPTION') {
                            groupEl.appendChild(createOptionElement(subOpts[j]));
                        }
                    }
                    dropdown.appendChild(groupEl);
                } else if (child.tagName === 'OPTION') {
                    dropdown.appendChild(createOptionElement(child));
                }
            }
            updateTriggerLabel();
        }

        function chooseValue(val) {
            if (select.value !== val) {
                select.value = val;
                select.dispatchEvent(new Event('input', { bubbles: true }));
                select.dispatchEvent(new Event('change', { bubbles: true }));
            }
            syncFromNative();
            closeDropdown();
            trigger.focus();
        }

        function syncFromNative() {
            updateTriggerLabel();
            const curVal = select.value;
            dropdown.querySelectorAll('.gs-select-option').forEach(function (optEl) {
                const match = optEl.dataset.value === curVal;
                optEl.classList.toggle('is-selected', match);
                optEl.setAttribute('aria-selected', match ? 'true' : 'false');
            });
            if (select.checkValidity && select.checkValidity()) {
                trigger.classList.remove('is-invalid');
            }
        }
        select._gsSync = syncFromNative;

        function setParentZIndex(active) {
            const parent = parentSearchField || parentHqsField || parentFormGroup;
            if (parent) {
                parent.classList.toggle('has-select-open', active);
            }
            if (parentHeroSearch) {
                parentHeroSearch.classList.toggle('has-select-open', active);
            }
            if (parentHeroSection) {
                parentHeroSection.classList.toggle('has-select-open', active);
            }
            const parentTr = select.closest('tr');
            if (parentTr) {
                parentTr.classList.toggle('has-select-open', active);
            }
            const parentWrap = select.closest('.table-wrap');
            if (parentWrap) {
                parentWrap.classList.toggle('has-select-open', active);
            }
        }

        function scrollOptIntoView(optEl) {
            if (!optEl) return;
            const optTop = optEl.offsetTop;
            const optBottom = optTop + optEl.offsetHeight;
            if (optTop < dropdown.scrollTop) {
                dropdown.scrollTop = optTop;
            } else if (optBottom > dropdown.scrollTop + dropdown.clientHeight) {
                dropdown.scrollTop = optBottom - dropdown.clientHeight;
            }
        }

        function openDropdown() {
            // Close any other open dropdowns
            document.querySelectorAll('.gs-select.is-open').forEach(function (el) {
                if (el !== wrapper && el._gsClose) el._gsClose();
            });

            wrapper.classList.add('is-open');
            trigger.setAttribute('aria-expanded', 'true');
            setParentZIndex(true);

            // Always open downwards, like a native select. When the viewport
            // bottom is closer than the menu's full height, cap the menu to
            // the space available (it scrolls internally) instead of flipping
            // above the trigger: an upward menu covers the field it belongs
            // to and reads as broken.
            wrapper.classList.remove('is-dropup');
            const rect = wrapper.getBoundingClientRect();
            const spaceBelow = window.innerHeight - rect.bottom;
            dropdown.style.maxHeight = spaceBelow < 288 ? Math.max(120, spaceBelow - 12) + 'px' : '';

            // Right boundary check
            const menuWidth = Math.min(Math.max(rect.width, 220), 320);
            if (rect.left + menuWidth > window.innerWidth - 16) {
                wrapper.classList.add('is-align-right');
            } else {
                wrapper.classList.remove('is-align-right');
            }

            // Scroll selected option into view inside dropdown container only (never scroll document/window)
            const selectedOpt = dropdown.querySelector('.gs-select-option.is-selected');
            if (selectedOpt) {
                dropdown.querySelectorAll('.gs-select-option').forEach(function (el) { el.classList.remove('is-focused'); });
                selectedOpt.classList.add('is-focused');
                setActiveDescendant(selectedOpt);
                scrollOptIntoView(selectedOpt);
            }
        }

        function closeDropdown() {
            if (!wrapper.classList.contains('is-open')) return;
            wrapper.classList.remove('is-open', 'is-dropup', 'is-align-right');
            trigger.setAttribute('aria-expanded', 'false');
            trigger.removeAttribute('aria-activedescendant');
            setParentZIndex(false);
            dropdown.querySelectorAll('.gs-select-option.is-focused').forEach(function (el) {
                el.classList.remove('is-focused');
            });
        }
        wrapper._gsClose = closeDropdown;

        trigger.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (wrapper.classList.contains('is-open')) {
                closeDropdown();
            } else {
                openDropdown();
            }
        });

        // Keyboard navigation
        trigger.addEventListener('keydown', function (e) {
            const isOpen = wrapper.classList.contains('is-open');
            const options = Array.from(dropdown.querySelectorAll('.gs-select-option:not(.is-disabled)'));
            if (!options.length) return;

            let curIdx = options.findIndex(function (el) { return el.classList.contains('is-focused'); });
            if (curIdx === -1) {
                curIdx = options.findIndex(function (el) { return el.classList.contains('is-selected'); });
            }

            if (e.key === 'ArrowDown') {
                e.preventDefault();
                if (!isOpen) {
                    openDropdown();
                } else {
                    const nextIdx = curIdx < options.length - 1 ? curIdx + 1 : 0;
                    options.forEach(function (el) { el.classList.remove('is-focused'); });
                    options[nextIdx].classList.add('is-focused');
                    setActiveDescendant(options[nextIdx]);
                    scrollOptIntoView(options[nextIdx]);
                }
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                if (!isOpen) {
                    openDropdown();
                } else {
                    const prevIdx = curIdx > 0 ? curIdx - 1 : options.length - 1;
                    options.forEach(function (el) { el.classList.remove('is-focused'); });
                    options[prevIdx].classList.add('is-focused');
                    setActiveDescendant(options[prevIdx]);
                    scrollOptIntoView(options[prevIdx]);
                }
            } else if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                if (isOpen) {
                    const focused = options[curIdx];
                    if (focused) chooseValue(focused.dataset.value);
                } else {
                    openDropdown();
                }
            } else if (e.key === 'Escape') {
                if (isOpen) {
                    e.preventDefault();
                    closeDropdown();
                    trigger.focus();
                }
            } else if (e.key === 'Tab') {
                if (isOpen) {
                    closeDropdown();
                }
            } else if (e.key.length === 1 && !e.ctrlKey && !e.altKey && !e.metaKey) {
                typeaheadBuffer += e.key.toLowerCase();
                clearTimeout(typeaheadTimer);
                typeaheadTimer = setTimeout(function () { typeaheadBuffer = ''; }, 600);

                const match = options.find(function (opt) {
                    const text = (opt.textContent || '').trim().toLowerCase();
                    return text.startsWith(typeaheadBuffer);
                });
                if (match) {
                    options.forEach(function (el) { el.classList.remove('is-focused'); });
                    match.classList.add('is-focused');
                    setActiveDescendant(match);
                    scrollOptIntoView(match);
                    if (!isOpen) {
                        chooseValue(match.dataset.value);
                    }
                }
            }
        });

        // Sync when native select changes (programmatic or via other event)
        select.addEventListener('change', syncFromNative);

        // Sync when parent form is reset
        const form = select.closest('form');
        if (form) {
            form.addEventListener('reset', function () {
                setTimeout(syncFromNative, 20);
            });
        }

        // Forward label clicks to trigger
        if (select.id) {
            try {
                const label = document.querySelector('label[for="' + CSS.escape(select.id) + '"]');
                if (label) {
                    label.addEventListener('click', function (e) {
                        e.preventDefault();
                        trigger.focus();
                        openDropdown();
                    });
                }
            } catch (err) {}
        }

        // Native validation invalid hook
        select.addEventListener('invalid', function () {
            trigger.classList.add('is-invalid');
        });

        // Watch for dynamic changes in select options
        if ('MutationObserver' in window) {
            const observer = new MutationObserver(function () {
                buildOptions();
            });
            observer.observe(select, { childList: true, subtree: true, characterData: true });
        }

        buildOptions();
    }

    function initCustomSelects(root) {
        const scope = root || document;
        scope.querySelectorAll('select:not([data-native]):not([multiple]):not([data-gs-enhanced])').forEach(function (sel) {
            initCustomSelect(sel);
        });
    }

    // Global click listener to close open custom selects when clicking outside
    document.addEventListener('click', function (e) {
        if (!e.target.closest('.gs-select')) {
            document.querySelectorAll('.gs-select.is-open').forEach(function (el) {
                if (el._gsClose) el._gsClose();
            });
        }
    });

    // Global escape listener
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            document.querySelectorAll('.gs-select.is-open').forEach(function (el) {
                if (el._gsClose) el._gsClose();
            });
        }
    });

    // Page bfcache restore sync
    window.addEventListener('pageshow', function (e) {
        document.querySelectorAll('select[data-gs-enhanced]').forEach(function (sel) {
            if (sel._gsSync) sel._gsSync();
        });
        // Back-nav can restore a clicked/focused state (e.g. an outline button)
        // that looks stuck; clear focus when returning from bfcache.
        if (e && e.persisted && document.activeElement && document.activeElement !== document.body) {
            try { document.activeElement.blur(); } catch (err) {}
        }
    });

    initCustomSelects();
    window.initCustomSelects = initCustomSelects;
    window.initCustomSelect = initCustomSelect;

    // Global dialog & popup scroll lock manager
    function isAnyPopupOpen() {
        if (document.querySelector('dialog[open]')) return true;
        if (document.querySelector('.modal.open')) return true;
        if (document.querySelector('.msg-backdrop')) return true;
        if (document.querySelector('.popup-backdrop')) return true;
        if (document.querySelector('.bell-wrap.open')) return true;
        if (document.querySelector('.profile-wrap.open')) return true;
        if (document.querySelector('.cookie-banner.show')) return true;
        if (document.querySelector('#hsOverlay.open')) return true;
        if (document.querySelector('#hsScrim.show')) return true;
        if (document.querySelector('.bdrawer.is-open')) return true;
        const bn = document.getElementById('bnMorePanel');
        if (bn && !bn.hidden) return true;
        if (document.body.classList.contains('nav-open') || document.body.classList.contains('panel-open') || document.body.classList.contains('cookie-open') || document.body.classList.contains('modal-open') || document.body.classList.contains('search-open')) return true;
        return false;
    }

    function syncPopupScrollLock() {
        const locked = isAnyPopupOpen();
        document.documentElement.classList.toggle('scroll-locked', locked);
        document.body.classList.toggle('scroll-locked', locked);
    }
    window.syncPopupScrollLock = syncPopupScrollLock;
    window.isAnyPopupOpen = isAnyPopupOpen;

    // Intercept native showModal and close if supported
    if (window.HTMLDialogElement) {
        var origShowModal = HTMLDialogElement.prototype.showModal;
        HTMLDialogElement.prototype.showModal = function () {
            origShowModal.apply(this, arguments);
            syncPopupScrollLock();
        };
        var origClose = HTMLDialogElement.prototype.close;
        HTMLDialogElement.prototype.close = function () {
            origClose.apply(this, arguments);
            syncPopupScrollLock();
        };
    }

    document.querySelectorAll('dialog').forEach(function (dlg) {
        dlg.addEventListener('close', syncPopupScrollLock);
        dlg.addEventListener('cancel', syncPopupScrollLock);
    });

    var popupObserver = new MutationObserver(function () {
        syncPopupScrollLock();
    });
    try {
        popupObserver.observe(document.body, {
            attributes: true,
            attributeFilter: ['class', 'open', 'hidden'],
            subtree: true,
            childList: true
        });
    } catch (e) {}

    // Prevent touch-drag background scrolling on mobile while any popup is open
    document.addEventListener('touchmove', function (e) {
        if (!isAnyPopupOpen()) return;
        var scrollable = e.target.closest('.bell-list, .cookie-banner, .modal, .msg-card, .gs-dialog, dialog, .bdrawer-panel, .bn-more-panel, .hs-results, #mainNav');
        if (!scrollable) {
            e.preventDefault();
        }
    }, { passive: false });
    // Auto-init any standalone buttons with data-hold-to-confirm
    document.querySelectorAll('[data-hold-to-confirm]').forEach(function (btn) {
        initHoldToConfirm(btn, {
            duration: btn.dataset.holdDuration ? parseInt(btn.dataset.holdDuration, 10) : 1600,
            resetAfter: btn.dataset.resetAfter ? parseInt(btn.dataset.resetAfter, 10) : 1800,
            onConfirm: function () {
                if (btn.type === 'submit') {
                    const f = btn.form || btn.closest('form');
                    if (f) f.submit();
                }
            }
        });
    });

    // Clear persistent/sticky focus from buttons and interactive chips after mouse/touch click
    document.addEventListener('pointerup', function (e) {
        var el = e.target.closest('button, .btn, a.btn, .loc-pill, .date-chip, .slot, .view-tab');
        if (el) {
            setTimeout(function () {
                if (document.activeElement === el) {
                    el.blur();
                }
            }, 60);
        }
    });

    // ===== Shared pill glider: location pills, view tabs, notif tabs, slot tabs, subtabs =====
    function initPillGliders() {
        var containers = document.querySelectorAll('.court-location-pills, .view-tabs, .notif-tabs, .slot-tabs, .subtabs');
        containers.forEach(function(container) {
            // The homepage location pills run their own glider script.
            if (container.querySelector('.loc-pill-glider')) return;
            if (container.dataset.pillGlider === '1') return;
            if (container.dataset.noGlider === '1') return;

            var items = container.querySelectorAll('.loc-pill, .view-tab, .notif-tab, .slot-tab, .subtab');
            if (items.length < 2) return;

            var glider = container.querySelector('.tab-glider');
            if (!glider) {
                glider = document.createElement('span');
                glider.className = 'tab-glider';
                glider.setAttribute('aria-hidden', 'true');
                container.insertBefore(glider, container.firstChild);
            }
            container.dataset.pillGlider = '1';
            container.classList.add('has-pill-glider');

            function activeItem() {
                return container.querySelector('.loc-pill.active, .loc-pill.is-active, .view-tab.active, .notif-tab.active, .slot-tab.active, .subtab.is-active');
            }

            function move(el, immediate) {
                if (!el || !el.offsetWidth) return;
                if (immediate) glider.style.transition = 'none';
                glider.style.transform = 'translate3d(' + el.offsetLeft + 'px, ' + el.offsetTop + 'px, 0)';
                glider.style.width = el.offsetWidth + 'px';
                glider.style.height = el.offsetHeight + 'px';
                glider.style.opacity = '1';
                try {
                    var radius = window.getComputedStyle(el).borderRadius;
                    if (radius) glider.style.borderRadius = radius;
                } catch (e) {}
                if (immediate) {
                    // Flush the instant position before re-enabling the transition.
                    void glider.offsetWidth;
                    glider.style.transition = '';
                }
                container.classList.add('glider-ready');
            }

            function refresh() {
                move(activeItem(), true);
            }

            refresh();
            if (document.fonts && document.fonts.ready) {
                document.fonts.ready.then(refresh);
            }
            window.addEventListener('load', refresh);
            window.addEventListener('resize', refresh);

            container.addEventListener('click', function(e) {
                var item = e.target.closest('.loc-pill, .view-tab, .notif-tab, .slot-tab, .subtab');
                if (!item || !container.contains(item)) return;

                var href = item.getAttribute('href');
                var isLink = item.tagName === 'A' && href && href.charAt(0) !== '#';
                var plainClick = !(e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) && e.button === 0;
                var newTab = item.target && item.target !== '_self';
                var downloadable = item.hasAttribute('download');

                if (isLink) {
                    // Modified / new-tab / download clicks keep native behaviour.
                    if (!plainClick || newTab || downloadable) return;
                    // AJAX-handled links (data-ajax-link) swap the results in
                    // place via the footer live-filter handler; forcing a
                    // navigation here would reload the whole page over it.
                    // Just slide the glider and let that handler work.
                    if (item.hasAttribute('data-ajax-link')) {
                        setTimeout(function() { move(item, false); }, 0);
                        return;
                    }
                    if (item.classList.contains('active')) return;

                    // Server-rendered tab: slide the glider to the clicked pill,
                    // then follow the link so the motion is actually visible.
                    e.preventDefault();
                    items.forEach(function(p) {
                        p.classList.remove('active', 'is-active');
                        if (p.hasAttribute('aria-selected')) p.setAttribute('aria-selected', 'false');
                    });
                    item.classList.add('active', 'is-active');
                    if (item.hasAttribute('aria-selected')) item.setAttribute('aria-selected', 'true');
                    move(item, false);
                    setTimeout(function() { window.location.href = href; }, 240);
                    return;
                }

                // Buttons / client-side groups: let their own handler switch the
                // active class, then slide the glider to the clicked pill.
                setTimeout(function() { move(item, false); }, 0);
            });
        });
    }

    // Client-side filter for notifications (no reload)
    function applyNotifFilter(filter) {
        var container = document.getElementById('notifFilterTabs');
        var list = document.getElementById('notifListContainer');
        if (container) {
            container.querySelectorAll('.notif-tab').forEach(function(t){ t.classList.toggle('active', t.getAttribute('data-filter') === filter); });
        }
        if (list) {
            list.querySelectorAll('.notif-item').forEach(function(item){
                var status = item.getAttribute('data-status') || '';
                var show = filter === 'all' || status === filter;
                item.style.display = show ? '' : 'none';
            });
        }
    }
    var notifTabs = document.getElementById('notifFilterTabs');
    if (notifTabs) {
        notifTabs.querySelectorAll('.notif-tab').forEach(function(tab){
            tab.addEventListener('click', function(e){
                e.preventDefault();
                applyNotifFilter(tab.getAttribute('data-filter') || 'all');
            });
        });
    }
    // CSP-safe fallback for images that previously used inline onerror handlers.
    document.querySelectorAll('img[data-fallback-src]').forEach(function (img) {
        img.addEventListener('error', function () {
            var fallback = img.getAttribute('data-fallback-src');
            if (!fallback || img.getAttribute('data-fallback-applied') === '1') return;
            img.setAttribute('data-fallback-applied', '1');
            img.src = fallback;
        }, { once: true });
    });

    initPillGliders();

});

