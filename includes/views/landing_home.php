<?php
$allGrounds = $conn->query('SELECT g.*, u.name AS owner_name FROM grounds g LEFT JOIN users u ON u.id = g.manager_id WHERE g.is_active = 1 ORDER BY g.id')->fetch_all(MYSQLI_ASSOC);
if (!empty($allGrounds)) {
    preload_ground_cards(array_column($allGrounds, 'id'));
}
$gridGrounds = $allGrounds;

// Landing preview grid pagination: 12 courts per page on desktop, 6 on mobile
// (the same 768px breakpoint the rest of the landing page uses). Buttons are
// rendered for the mobile count because it needs the most pages - the desktop
// pages are a subset and JS hides the surplus. Paged in the browser rather
// than with SQL LIMIT because the city pills filter the whole set client-side
// and their counts come from every active ground.
$landingPerPage = 12;
$landingPerPageMobile = 6;
$landingPages = max(1, (int)ceil(count($gridGrounds) / $landingPerPageMobile));

// Area counts across every active ground (feeds the hero location select)
$areaCounts = ['Kathmandu' => 0, 'Lalitpur' => 0, 'Bhaktapur' => 0];
$activeRows = $conn->query('SELECT location FROM grounds WHERE is_active = 1')->fetch_all(MYSQLI_ASSOC);
foreach ($activeRows as $r) {
    $loc = (string)($r['location'] ?? '');
    if (stripos($loc, 'Lalitpur') !== false || stripos($loc, 'Patan') !== false || stripos($loc, 'Jawalakhel') !== false || stripos($loc, 'Balkumari') !== false) {
        $areaCounts['Lalitpur']++;
    } elseif (stripos($loc, 'Bhaktapur') !== false) {
        $areaCounts['Bhaktapur']++;
    } else {
        $areaCounts['Kathmandu']++;
    }
}

// How many courts still have at least one free slot today, and which slot
// periods are actually bookable (a court that closes at 22:00 has no night slots)
$periodFree = ['morning' => false, 'afternoon' => false, 'evening' => false, 'night' => false];
$periodWindows = ['morning' => [360, 720], 'afternoon' => [720, 1020], 'evening' => [1020, 1320], 'night' => [1320, 1800]];
$today = date('Y-m-d');
$todayGrounds = $conn->query('SELECT id, open_time, close_time, slot_interval FROM grounds WHERE is_active = 1')->fetch_all(MYSQLI_ASSOC);
if ($todayGrounds) {
    $tids = array_map(fn($g) => (int)$g['id'], $todayGrounds);
    $ph = implode(',', array_fill(0, count($tids), '?'));
    $taken = [];
    $bs = $conn->prepare("SELECT ground_id, start_time FROM bookings WHERE booking_date = ? AND status != 'cancelled' AND ground_id IN ($ph)");
    $bs->bind_param('s' . str_repeat('i', count($tids)), $today, ...$tids);
    $bs->execute();
    $bsRes = $bs->get_result();
    while ($bsRes && ($row = $bsRes->fetch_assoc())) {
        $taken[(int)$row['ground_id']][(string)$row['start_time']] = true;
    }
    $bs->close();
    $blocked = [];
    $bds = $conn->prepare("SELECT ground_id FROM blocked_dates WHERE block_date = ? AND ground_id IN ($ph)");
    $bds->bind_param('s' . str_repeat('i', count($tids)), $today, ...$tids);
    $bds->execute();
    $bdsRes = $bds->get_result();
    while ($bdsRes && ($row = $bdsRes->fetch_assoc())) {
        $blocked[(int)$row['ground_id']] = true;
    }
    $bds->close();
    foreach ($todayGrounds as $tg) {
        if (isset($blocked[(int)$tg['id']])) {
            continue;
        }
        $gid = (int)$tg['id'];
        $open = (int)substr($tg['open_time'], 0, 2) * 60 + (int)substr($tg['open_time'], 3, 2);
        $close = (int)substr($tg['close_time'], 0, 2) * 60 + (int)substr($tg['close_time'], 3, 2);
        $interval = max(15, (int)$tg['slot_interval']);
        for ($t = $open; $t + $interval <= $close; $t += $interval) {
            $startKey = sprintf('%02d:%02d:00', intdiv($t, 60), $t % 60);
            if (isset($taken[$gid][$startKey])) {
                continue;
            }
            foreach ($periodWindows as $pName => $win) {
                if ($t >= $win[0] && $t < $win[1]) {
                    $periodFree[$pName] = true;
                }
            }
        }
    }
}

// Default slot = the period containing the next upcoming hour, but only when
// venues can actually be booked in it; otherwise fall back to "Any time".
$nowMin = (int)date('H') * 60 + (int)date('i');
$ceilMin = (int)(ceil(($nowMin + 1) / 60) * 60);
if ($ceilMin >= 360 && $ceilMin < 720) {
    $candidateSlot = 'morning';
} elseif ($ceilMin >= 720 && $ceilMin < 1020) {
    $candidateSlot = 'afternoon';
} elseif ($ceilMin >= 1020 && $ceilMin < 1320) {
    $candidateSlot = 'evening';
} else {
    $candidateSlot = 'night';
}
$defaultSlot = $periodFree[$candidateSlot] ? $candidateSlot : '';

// Compute city counts for quick filter pills
$cityCounts = ['all' => count($gridGrounds), 'Kathmandu' => 0, 'Lalitpur' => 0, 'Bhaktapur' => 0];
foreach ($gridGrounds as $g) {
    $loc = (string)($g['location'] ?? '');
    if (stripos($loc, 'Lalitpur') !== false || stripos($loc, 'Patan') !== false || stripos($loc, 'Jawalakhel') !== false || stripos($loc, 'Balkumari') !== false) {
        $cityCounts['Lalitpur']++;
    } elseif (stripos($loc, 'Bhaktapur') !== false) {
        $cityCounts['Bhaktapur']++;
    } else {
        $cityCounts['Kathmandu']++;
    }
}
?>

<script type="application/ld+json">
{
    "@context": "https://schema.org",
    "@type": "Organization",
    "name": "GoalSpace",
    "description": "Book futsal courts online in Kathmandu, Nepal",
    "url": "<?php echo absolute_url(''); ?>",
    "logo": "<?php echo e(absolute_url('assets/img/icon-512.png')); ?>",
    "address": {
        "@type": "PostalAddress",
        "streetAddress": "Kathmandu",
        "addressLocality": "Kathmandu",
        "addressRegion": "Bagmati",
        "postalCode": "44600",
        "addressCountry": "NP"
    },
    "telephone": "+977-9800-000-000",
    "email": "hello@goalspace.com",
    "priceRange": "Rs 1500 - Rs 2500",
    "sameAs": [
        "https://www.facebook.com/goalspace",
        "https://instagram.com/goalspace"
    ]
}
</script>

<script type="application/ld+json">
{
    "@context": "https://schema.org",
    "@type": "SportsActivityLocation",
    "name": "GoalSpace",
    "description": "Book futsal courts online in Kathmandu, Nepal",
    "url": "<?php echo absolute_url(''); ?>",
    "address": {
        "@type": "PostalAddress",
        "addressLocality": "Kathmandu",
        "addressCountry": "NP"
    },
    "priceRange": "Rs 1500 - Rs 2500"
}
</script>

<section class="hero hero--tubik">
    <div class="tubik-backdrop">
        <picture>
            <source type="image/webp" srcset="<?php echo base_url('assets/img/hero-futsal-play.webp'); ?>">
            <img src="<?php echo base_url('assets/img/hero-futsal-play.jpg'); ?>" alt="Players playing futsal on indoor artificial turf court" class="tubik-backdrop-img" width="1280" height="848" fetchpriority="high">
        </picture>
    </div>
    <div class="container hero-tubik-grid">
        <div class="hero-left hero-tubik-left">
            <h1 class="tubik-title">Book verified futsal courts instantly</h1>

            <!-- Inline Quick-Search Booking Widget -->
            <form action="<?php echo grounds_list_url(); ?>" method="get" class="hero-quick-search" id="heroSearchForm" role="search" aria-label="Quick Court Search">
                <div class="hqs-field hqs-field-loc">
                    <label for="hqsLocation" class="hqs-label"><i class="fa-solid fa-location-dot"></i> Area or city</label>
                    <div class="hqs-control">
                        <select id="hqsLocation" name="location" class="hqs-select">
                            <option value="">All areas</option>
                            <?php foreach ($areaCounts as $areaName => $areaN): ?>
                                <option value="<?php echo e($areaName); ?>"><?php echo e($areaName); ?> (<?php echo (int)$areaN; ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="hqs-field hqs-field-date">
                    <label for="hqsDate" class="hqs-label"><i class="fa-regular fa-calendar"></i> Date</label>
                    <div class="hqs-control">
                        <input type="text" id="hqsDate" name="date" class="hqs-input" inputmode="numeric" autocomplete="off" placeholder="dd/mm/yyyy" maxlength="10" value="<?php echo date('d/m/Y'); ?>" data-min="<?php echo date('Y-m-d'); ?>" data-max="<?php echo date('Y-m-d', strtotime('+30 days')); ?>">
                    </div>
                </div>
                <div class="hqs-field hqs-field-slot">
                    <label for="hqsSlot" class="hqs-label"><i class="fa-regular fa-clock"></i> Time slot</label>
                    <div class="hqs-control">
                        <select id="hqsSlot" name="slot" class="hqs-select">
                            <option value="">Any time</option>
                            <option value="morning" <?php echo $defaultSlot === 'morning' ? 'selected' : ''; ?>>Morning (06:00 - 12:00)</option>
                            <option value="afternoon" <?php echo $defaultSlot === 'afternoon' ? 'selected' : ''; ?>>Afternoon (12:00 - 17:00)</option>
                            <option value="evening" <?php echo $defaultSlot === 'evening' ? 'selected' : ''; ?>>Evening (17:00 - 22:00)</option>
                            <option value="night" <?php echo $defaultSlot === 'night' ? 'selected' : ''; ?>>Late Night (22:00 - 06:00)</option>
                        </select>
                    </div>
                </div>
                <div class="hqs-submit">
                    <button type="submit" class="btn btn-primary hqs-btn">
                        <i class="fa-solid fa-magnifying-glass"></i>
                        <span class="hqs-btn-label">Find courts</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</section>

<section class="section section-courts" id="courts">
    <div class="container">
        <div class="section-head section-head-between courts-header-row">
            <div class="section-head-copy">
                <h2 class="section-title">Verified futsal courts</h2>
            </div>
            <!-- Quick Location Filter Controls -->
            <div class="court-location-pills-wrap">
                <div class="court-location-pills" role="tablist" aria-label="Filter courts by location">
                    <span class="loc-pill-glider" aria-hidden="true"></span>
                    <button type="button" class="loc-pill active" data-city="all" role="tab" aria-selected="true">
                        <span>All</span>
                        <span class="loc-pill-count"><?php echo $cityCounts['all']; ?></span>
                    </button>
                    <button type="button" class="loc-pill" data-city="Kathmandu" role="tab" aria-selected="false">
                        <span>Kathmandu</span>
                        <span class="loc-pill-count"><?php echo $cityCounts['Kathmandu']; ?></span>
                    </button>
                    <button type="button" class="loc-pill" data-city="Lalitpur" role="tab" aria-selected="false">
                        <span>Lalitpur</span>
                        <span class="loc-pill-count"><?php echo $cityCounts['Lalitpur']; ?></span>
                    </button>
                    <button type="button" class="loc-pill" data-city="Bhaktapur" role="tab" aria-selected="false">
                        <span>Bhaktapur</span>
                        <span class="loc-pill-count"><?php echo $cityCounts['Bhaktapur']; ?></span>
                    </button>
                </div>
            </div>
        </div>

        <?php if (!$gridGrounds): ?>
            <?php empty_state('fa-solid fa-futbol', 'No courts available right now', 'Check back soon &middot; courts open for booking will appear here.'); ?>
        <?php else: ?>
            <div class="courts-grid" id="landingCourtsGrid">
                <?php foreach ($gridGrounds as $ground) { ground_card_html($ground); } ?>
            </div>
            <div class="courts-filter-empty" id="courtsFilterEmpty" style="display:none;">
                <div class="empty-icon"><i class="fa-solid fa-futbol"></i></div>
                <p>No courts found in this city for the preview grid.</p>
                <a href="<?php echo grounds_list_url(); ?>" class="btn btn-primary btn-sm">View all courts</a>
            </div>
            <?php if ($landingPages > 1): ?>
                <nav class="pagination" id="landingPagination" aria-label="Landing courts pages" data-per-page="<?php echo $landingPerPage; ?>" data-per-page-mobile="<?php echo $landingPerPageMobile; ?>">
                    <button type="button" class="page-link" data-landing-page="prev" aria-label="Previous page"><i class="fa-solid fa-chevron-left"></i></button>
                    <?php for ($i = 1; $i <= $landingPages; $i++): ?>
                        <button type="button" class="page-link<?php echo $i === 1 ? ' active' : ''; ?>" data-landing-page="<?php echo $i; ?>"<?php echo $i === 1 ? ' aria-current="page"' : ''; ?>><?php echo $i; ?></button>
                    <?php endfor; ?>
                    <button type="button" class="page-link" data-landing-page="next" aria-label="Next page"><i class="fa-solid fa-chevron-right"></i></button>
                </nav>
            <?php endif; ?>
            <div class="section-foot center">
                <a href="<?php echo grounds_list_url(); ?>" class="btn btn-outline btn-lg">View all courts <i class="fa-solid fa-arrow-right"></i></a>
            </div>
        <?php endif; ?>
    </div>
</section>

<div class="container">
    <hr class="section-divider">
</div>

<section class="section section-steps">
    <div class="container">
        <div class="section-head section-head-left">
            <h2 class="section-title">How GoalSpace works</h2>
        </div>
        <div class="steps-visual">
            <div class="step-card">
                <div class="step-card-img step-shot">
                    <img src="<?php echo base_url('assets/img/steps/step-1-browse-courts.png'); ?>" alt="GoalSpace courts list showing Downtown Futsal Arena and Golden City Futsal with prices and available slots" loading="lazy" decoding="async">
                </div>
                <div class="step-card-body">
                    <span class="step-badge"><i class="fa-solid fa-magnifying-glass-location"></i> Step 1</span>
                    <h3>Find your court</h3>
                    <p>Browse venues by location, surface type, and player reviews.</p>
                </div>
            </div>
            <div class="step-connector" aria-hidden="true"><i class="fa-solid fa-arrow-right"></i></div>
            <div class="step-card">
                <div class="step-card-img step-shot">
                    <img src="<?php echo base_url('assets/img/steps/step-2-pick-slot.png'); ?>" alt="Ground detail page with the date picker and hourly time slots for booking a court" loading="lazy" decoding="async">
                </div>
                <div class="step-card-body">
                    <span class="step-badge"><i class="fa-solid fa-calendar-days"></i> Step 2</span>
                    <h3>Pick an open slot</h3>
                    <p>Live schedule directly synced with the venue calendar. Choose your match time.</p>
                </div>
            </div>
            <div class="step-connector" aria-hidden="true"><i class="fa-solid fa-arrow-right"></i></div>
            <div class="step-card">
                <div class="step-card-img step-shot">
                    <img src="<?php echo base_url('assets/img/steps/step-3-payment.png'); ?>" alt="Checkout page with QR payment, advance or full payment choice, and the booking summary" loading="lazy" decoding="async">
                </div>
                <div class="step-card-body">
                    <span class="step-badge"><i class="fa-solid fa-ticket"></i> Step 3</span>
                    <h3>Show up and play</h3>
                    <p>Receive your QR match pass instantly. Pay online with QR or at the court.</p>
                </div>
            </div>
        </div>
    </div>
</section>

<script>
// Hero date field for the hero search
document.addEventListener('DOMContentLoaded', function() {
    var dateInput = document.getElementById('hqsDate');

    function toISO(d) {
        var m = String(d.getMonth() + 1).padStart(2, '0');
        var day = String(d.getDate()).padStart(2, '0');
        return d.getFullYear() + '-' + m + '-' + day;
    }

    // The date field is dd/mm/yyyy text (native pickers render per browser locale)
    function toDMY(iso) {
        if (!iso) return '';
        var p = iso.split('-');
        return p[2] + '/' + p[1] + '/' + p[0];
    }

    function isoFromDMY(v) {
        var m = /^(\d{1,2})\/(\d{1,2})\/(\d{4})$/.exec(String(v || '').trim());
        if (!m) return '';
        var day = parseInt(m[1], 10), mon = parseInt(m[2], 10), yr = parseInt(m[3], 10);
        var d = new Date(yr, mon - 1, day);
        if (d.getFullYear() !== yr || d.getMonth() !== mon - 1 || d.getDate() !== day) return '';
        return toISO(d);
    }

    function clampISO(iso) {
        if (!iso) return '';
        if (dateInput.dataset.min && iso < dateInput.dataset.min) return dateInput.dataset.min;
        if (dateInput.dataset.max && iso > dateInput.dataset.max) return dateInput.dataset.max;
        return iso;
    }

    if (dateInput) {
        // Keep typing in dd/mm/yyyy shape
        dateInput.addEventListener('input', function() {
            var digits = dateInput.value.replace(/\D/g, '').slice(0, 8);
            if (digits.length > 4) {
                digits = digits.slice(0, 2) + '/' + digits.slice(2, 4) + '/' + digits.slice(4);
            } else if (digits.length > 2) {
                digits = digits.slice(0, 2) + '/' + digits.slice(2);
            }
            dateInput.value = digits;
        });
        dateInput.addEventListener('change', function() {
            var iso = isoFromDMY(dateInput.value);
            if (iso) {
                dateInput.value = toDMY(clampISO(iso));
            } else if (dateInput.value.trim() !== '') {
                dateInput.value = toDMY(dateInput.dataset.min);
            }
        });
    }

    // Keep the resulting URL tidy: empty filters should not appear as params
    var heroForm = document.getElementById('heroSearchForm');
    if (heroForm) {
        heroForm.addEventListener('submit', function() {
            ['location', 'q', 'sort', 'slot', 'date'].forEach(function(name) {
                var ctl = heroForm.elements[name];
                if (ctl && !ctl.value) ctl.disabled = true;
            });
        });
    }
});
</script>

<script>
// Interactive Quick Location Filter for Courts Grid with Smooth Glider
document.addEventListener('DOMContentLoaded', function() {
    var container = document.querySelector('.court-location-pills');
    var glider = document.querySelector('.loc-pill-glider');
    var pills = document.querySelectorAll('.court-location-pills .loc-pill');
    var grid = document.getElementById('landingCourtsGrid');
    var cards = document.querySelectorAll('#landingCourtsGrid .card');
    var emptyMsg = document.getElementById('courtsFilterEmpty');

    function updateGlider(activeEl, immediate) {
        if (!glider || !container || !activeEl) return;
        // Never mark the row as ready when the pill has no layout yet - otherwise
        // the active pill would turn transparent with no glider behind it.
        if (!activeEl.offsetWidth) return;
        var left = activeEl.offsetLeft;
        var top = activeEl.offsetTop;
        var width = activeEl.offsetWidth;
        var height = activeEl.offsetHeight;

        if (immediate) {
            glider.style.transition = 'none';
        } else {
            glider.style.transition = 'transform 0.28s cubic-bezier(0.2, 0, 0, 1), width 0.28s cubic-bezier(0.2, 0, 0, 1), height 0.28s cubic-bezier(0.2, 0, 0, 1)';
        }
        glider.style.transform = 'translate3d(' + left + 'px, ' + top + 'px, 0)';
        glider.style.width = width + 'px';
        glider.style.height = height + 'px';
        glider.style.opacity = '1';
        // The active pill becomes transparent so the green glider shows through.
        container.classList.add('glider-ready');
    }

    if (container) {
        container.classList.add('has-glider');
        var initActive = container.querySelector('.loc-pill.active');
        if (initActive) {
            updateGlider(initActive, true);
            if (document.fonts && document.fonts.ready) {
                document.fonts.ready.then(function() {
                    var cur = container.querySelector('.loc-pill.active');
                    if (cur) updateGlider(cur, true);
                });
            }
        }
    }

    window.addEventListener('resize', function() {
        var cur = container ? container.querySelector('.loc-pill.active') : null;
        if (cur) updateGlider(cur, true);
    });

    pills.forEach(function(pill) {
        pill.addEventListener('click', function(e) {
            e.preventDefault();
            if (this.classList.contains('active')) return;

            pills.forEach(function(p) {
                p.classList.remove('active', 'is-active');
                p.setAttribute('aria-selected', 'false');
            });
            this.classList.add('active', 'is-active');
            this.setAttribute('aria-selected', 'true');
            updateGlider(this, false);

            var filter = this.getAttribute('data-city') || 'all';
            activeFilter = filter;
            // A new city is a fresh result set - restart at page 1.
            currentPage = 1;

            if (grid) {
                grid.classList.toggle('is-filtered', filter !== 'all');
            }

            applyLandingPage();
        });
    });

    /* ---- Landing grid pagination: filter first, then page over the matches ---- */
    var pagination = document.getElementById('landingPagination');
    var perPageDesktop = pagination ? (parseInt(pagination.getAttribute('data-per-page'), 10) || 12) : 12;
    var perPageMobile = pagination ? (parseInt(pagination.getAttribute('data-per-page-mobile'), 10) || 6) : 6;
    var activeFilter = 'all';
    var currentPage = 1;

    function perPageNow() {
        return window.innerWidth <= 768 ? perPageMobile : perPageDesktop;
    }

    function applyLandingPage() {
        if (!grid) return;
        var perPage = perPageNow();

        var matches = [];
        cards.forEach(function(card) {
            var cardCity = card.getAttribute('data-city') || '';
            var ok = (activeFilter === 'all' || cardCity.toLowerCase() === activeFilter.toLowerCase());
            if (ok) matches.push(card);
        });

        var totalPages = Math.max(1, Math.ceil(matches.length / perPage));
        if (currentPage > totalPages) currentPage = totalPages;
        if (currentPage < 1) currentPage = 1;

        var start = (currentPage - 1) * perPage;
        var end = start + perPage;

        cards.forEach(function(card) {
            card.style.display = 'none';
            card.classList.remove('card-visible');
        });
        matches.slice(start, end).forEach(function(card) {
            card.style.display = '';
            card.classList.add('card-visible');
        });

        if (emptyMsg) {
            if (matches.length === 0) {
                emptyMsg.style.display = 'block';
                emptyMsg.classList.add('is-visible');
            } else {
                emptyMsg.style.display = 'none';
                emptyMsg.classList.remove('is-visible');
            }
        }

        if (pagination) {
            // Hide the whole control when one page holds every match.
            pagination.style.display = totalPages > 1 ? '' : 'none';
            var btns = pagination.querySelectorAll('[data-landing-page]');
            btns.forEach(function(btn) {
                var v = btn.getAttribute('data-landing-page');
                if (v === 'prev' || v === 'next') return;
                var n = parseInt(v, 10);
                btn.classList.toggle('active', n === currentPage);
                if (n === currentPage) {
                    btn.setAttribute('aria-current', 'page');
                } else {
                    btn.removeAttribute('aria-current');
                }
                // Number buttons only exist for the unfiltered page count; when a
                // city filter shrinks the set, surplus buttons must drop out.
                btn.style.display = n <= totalPages ? '' : 'none';
            });
            var prev = pagination.querySelector('[data-landing-page="prev"]');
            var next = pagination.querySelector('[data-landing-page="next"]');
            if (prev) prev.disabled = currentPage <= 1;
            if (next) next.disabled = currentPage >= totalPages;
        }
    }

    if (pagination) {
        pagination.addEventListener('click', function(e) {
            var btn = e.target && e.target.closest && e.target.closest('[data-landing-page]');
            if (!btn || btn.disabled) return;
            var v = btn.getAttribute('data-landing-page');
            if (v === 'prev') {
                currentPage--;
            } else if (v === 'next') {
                currentPage++;
            } else {
                var n = parseInt(v, 10);
                if (!n || n === currentPage) return;
                currentPage = n;
            }
            applyLandingPage();

            // Keep the section header in view so paging doesn't strand the user
            // mid-grid with the controls below the fold.
            var section = document.getElementById('courts');
            if (section) {
                var y = section.getBoundingClientRect().top + window.pageYOffset - 70;
                window.scrollTo({ top: y, behavior: 'smooth' });
            }
        });
    }

    // Crossing the breakpoint changes how many fit on a page (12 vs 6), so
    // re-page. Same-page resize (still desktop, still mobile) is a no-op.
    var wasMobile = window.innerWidth <= 768;
    window.addEventListener('resize', function() {
        var isMobile = window.innerWidth <= 768;
        if (isMobile !== wasMobile) {
            wasMobile = isMobile;
            applyLandingPage();
        }
    });

    applyLandingPage();

});
</script>
