<?php
$allGrounds = $conn->query('SELECT g.*, u.name AS owner_name FROM grounds g LEFT JOIN users u ON u.id = g.manager_id WHERE g.is_active = 1 ORDER BY g.id')->fetch_all(MYSQLI_ASSOC);
if (!empty($allGrounds)) {
    preload_ground_cards(array_column($allGrounds, 'id'));
}
// Home preview: show a small featured set; the full list lives on /courts.
$gridGrounds = array_slice($allGrounds, 0, 6);
$landingPerPage = 6;
$landingPerPageMobile = 6;
$landingPages = 1;

// Area counts across every active ground (feeds the hero location select)
$areaCounts = ['Kathmandu' => 0, 'Lalitpur' => 0, 'Bhaktapur' => 0];
$cityCounts = ['all' => count($gridGrounds), 'Kathmandu' => 0, 'Lalitpur' => 0, 'Bhaktapur' => 0];
foreach ($gridGrounds as $g) {
    $area = ground_area((string)($g['location'] ?? ''));
    $areaCounts[$area]++;
    $cityCounts[$area]++;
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
            <source type="image/webp" srcset="<?php echo base_url('assets/img/hero-futsal-play-768.webp'); ?> 768w, <?php echo base_url('assets/img/hero-futsal-play.webp'); ?> 1280w" sizes="(max-width: 768px) 100vw, 1280px">
            <img src="<?php echo base_url('assets/img/hero-futsal-play.jpg'); ?>" alt="Players playing futsal on indoor artificial turf court" class="tubik-backdrop-img" width="1280" height="848" fetchpriority="high">
        </picture>
    </div>
    <div class="container hero-tubik-grid">
        <div class="hero-left hero-tubik-left">
            <h1 class="tubik-title">Book verified futsal courts</h1>

            <!-- Inline Quick-Search Booking Widget -->
            <form action="<?php echo grounds_list_url(); ?>" method="get" class="hero-quick-search" id="heroSearchForm" role="search" aria-label="Quick Court Search">
                <div class="hqs-field hqs-field-loc">
                    <label for="hqsLocation" class="hqs-label"><i class="fa-solid fa-location-dot"></i> Area or city</label>
                    <div class="hqs-control">
                        <select id="hqsLocation" name="location" class="hqs-select">
                            <option value="">All areas</option>
                            <?php foreach ($areaCounts as $areaName => $areaN): ?>
                                <?php if ($areaN > 0): ?>
                                <option value="<?php echo e($areaName); ?>"><?php echo e($areaName); ?> (<?php echo (int)$areaN; ?>)</option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="hqs-field hqs-field-date">
                    <label for="hqsDate" class="hqs-label"><i class="fa-regular fa-calendar"></i> Date</label>
                    <div class="hqs-control">
                        <input type="date" id="hqsDate" name="date" class="hqs-input" value="<?php echo date('Y-m-d'); ?>" min="<?php echo date('Y-m-d'); ?>" max="<?php echo date('Y-m-d', strtotime('+30 days')); ?>">
                    </div>
                </div>
                <div class="hqs-field hqs-field-slot">
                    <label for="hqsSlot" class="hqs-label"><i class="fa-regular fa-clock"></i> Time slot</label>
                    <div class="hqs-control">
                        <select id="hqsSlot" name="slot" class="hqs-select">
                            <option value="">Any time</option>
                            <option value="morning">Morning (06:00 - 12:00)</option>
                            <option value="afternoon">Afternoon (12:00 - 17:00)</option>
                            <option value="evening">Evening (17:00 - 22:00)</option>
                            <option value="night">Night (22:00 - 06:00)</option>
                        </select>
                    </div>
                </div>
                <div class="hqs-submit">
                    <button type="submit" class="btn btn-primary hqs-btn" aria-label="Search courts">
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
                <p class="section-eyebrow">Courts</p>
                <h2 class="section-title">A few places to start</h2>
            </div>
        </div>

        <?php if (!$gridGrounds): ?>
            <?php empty_state('fa-solid fa-futbol', 'No courts available right now', 'Check back soon &middot; courts open for booking will appear here.'); ?>
        <?php else: ?>
            <div class="courts-grid" id="landingCourtsGrid">
                <?php foreach ($gridGrounds as $ground) { ground_card_html($ground); } ?>
            </div>
            <div class="section-foot center">
                <a href="<?php echo grounds_list_url(); ?>" class="btn btn-outline">View all courts <i class="fa-solid fa-arrow-right"></i></a>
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
                    <img src="<?php echo base_url('assets/img/steps/step-1-browse-courts.png'); ?>?v=<?php echo filemtime(__DIR__ . '/../../assets/img/steps/step-1-browse-courts.png'); ?>" alt="GoalSpace courts list showing Downtown Futsal Arena and Golden City Futsal with prices and available slots" loading="lazy" decoding="async">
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
                    <img src="<?php echo base_url('assets/img/steps/step-2-pick-slot.png'); ?>?v=<?php echo filemtime(__DIR__ . '/../../assets/img/steps/step-2-pick-slot.png'); ?>" alt="Ground detail page with the date picker and hourly time slots for booking a court" loading="lazy" decoding="async">
                </div>
                <div class="step-card-body">
                    <span class="step-badge"><i class="fa-solid fa-calendar-days"></i> Step 2</span>
                    <h3>Pick an open slot</h3>
                    <p>See the open times for your date. Choose your match time.</p>
                </div>
            </div>
            <div class="step-connector" aria-hidden="true"><i class="fa-solid fa-arrow-right"></i></div>
            <div class="step-card">
                <div class="step-card-img step-shot">
                    <img src="<?php echo base_url('assets/img/steps/step-3-payment.png'); ?>?v=<?php echo filemtime(__DIR__ . '/../../assets/img/steps/step-3-payment.png'); ?>" alt="Checkout page with QR payment, advance or full payment choice, and the booking summary" loading="lazy" decoding="async">
                </div>
                <div class="step-card-body">
                    <span class="step-badge"><i class="fa-solid fa-ticket"></i> Step 3</span>
                    <h3>Show up and play</h3>
                    <p>Get your QR match pass when you book. Pay online with QR or at the court.</p>
                </div>
            </div>
        </div>
    </div>
</section>

<script>
// Hero search: the date field is a native date input (min today, max +30d),
// same pattern as the courts filter, so it submits ISO directly.
document.addEventListener('DOMContentLoaded', function() {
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
