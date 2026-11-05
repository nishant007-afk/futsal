<?php

/**
 * Static fallback definitions for legal / static pages.
 * The live editor (admin/pages.php) writes into the `pages` table;
 * page_content() merges DB rows over these defaults, so the site
 * keeps working even if the table has not been created yet.
 */
function legal_pages_defaults(): array
{
    return [
        'about'   => [
            'title'   => 'About Us',
            'summary' => 'Connecting passionate futsal players with verified courts across Nepal.',
            // KEPT (removed per request): the two opening paragraphs rendered as one
            // edge-to-edge block of body text with no lead-in. They now sit in
            // .about-hero-copy, which pages/page.php lifts into the left column of a
            // two-column hero so the metrics sit beside them.
            'body'    => '
            <div class="about-hero-copy">
            <p class="about-lead">GoalSpace is Nepal\'s dedicated futsal discovery and court reservation platform. We make booking a court as quick and effortless as scoring a tap-in, connecting players directly with venue managers in real time.</p>
            <p>Before GoalSpace, organizing a friendly match meant making multiple phone calls, checking availability through busy signals, and hoping your court slot was actually held when you arrived. We built GoalSpace to replace guesswork with clarity: see open slots live, lock in your game instantly, and hit the turf with confidence.</p>
            </div>

            <h2>What We Believe In</h2>
            <div class="feature-grid">
                <div class="feature-card">
                    <span class="feature-ico"><i class="fa-solid fa-calendar-check"></i></span>
                    <h3>No More Double Bookings</h3>
                    <p>Every confirmed reservation is locked in our database instantly. There are no verbal holds and no lost time slots.</p>
                </div>
                <div class="feature-card">
                    <span class="feature-ico"><i class="fa-solid fa-eye"></i></span>
                    <h3>Full Transparency</h3>
                    <p>Clear pricing, court dimensions, surface details, parking, changing rooms and customer reviews are openly displayed for every ground.</p>
                </div>
                <div class="feature-card">
                    <span class="feature-ico"><i class="fa-solid fa-chart-line"></i></span>
                    <h3>Empowering Venue Managers</h3>
                    <p>Court owners get dedicated dashboard tools to automate reservations, verify digital QR payments, manage custom rates and run off-peak promotions.</p>
                </div>
            </div>

            <h2>Who Uses GoalSpace</h2>
            <div class="persona-grid">
                <div class="persona-card">
                    <span class="persona-ico"><i class="fa-solid fa-futbol"></i></span>
                    <h3>Players &amp; Teams</h3>
                    <p>Explore local courts by location or amenities, check live free slots, reserve in seconds, and track match histories.</p>
                    <a class="persona-cta" href="' . base_url('pages/courts.php') . '">Find Courts <i class="fa-solid fa-arrow-right"></i></a>
                </div>
                <div class="persona-card">
                    <span class="persona-ico"><i class="fa-solid fa-store"></i></span>
                    <h3>Court Managers</h3>
                    <p>Streamline front-desk operations, replace paper registers, accept cashless payments, and fill off-peak hours with automated promos.</p>
                    <a class="persona-cta" href="' . base_url('pages/register.php?role=manager') . '">List Your Venue <i class="fa-solid fa-arrow-right"></i></a>
                </div>
                <div class="persona-card">
                    <span class="persona-ico"><i class="fa-solid fa-trophy"></i></span>
                    <h3>Tournament Organizers</h3>
                    <p>Discover verified venues with multi-court capacity, floodlights, and spectator seating.</p>
                    <a class="persona-cta" href="' . base_url('pages/courts.php') . '">Host an Event <i class="fa-solid fa-arrow-right"></i></a>
                </div>
            </div>

            <h2>Get in Touch</h2>
            <p>Have ideas to make GoalSpace better, or want to partner with us? Our Kathmandu-based team is always here to listen. Email us anytime at <a href="mailto:hello@goalspace.com">hello@goalspace.com</a> or visit our <a href="' . base_url('pages/page.php?slug=contact') . '">Contact page</a>.</p>
        ',
        ],
        'privacy' => [
            'title'   => 'Privacy Policy',
            'summary' => 'How we collect, protect, and handle your data with complete transparency.',
            'body'    => '
            <p class="updated-note">Last updated: November 2026</p>

            <p>At GoalSpace, we believe keeping your personal details safe is just as important as keeping your court reserved. This Privacy Policy outlines what information we collect, how we use it to give you a seamless booking experience, and how you stay in complete control of your data.</p>

            <h2>1. What We Collect</h2>
            <ul>
                <li><strong>Account Details:</strong> When you sign up, we ask for your name, email address, and phone number. Your account password is protected with strong encryption from day one so that no one, including our staff, can ever read your actual password.</li>
                <li><strong>Booking Information:</strong> When you reserve a court, we save the match details, such as the chosen ground, date, time slot, payment status (Advance, Paid, or Venue Pay), and your booking reference code.</li>
                <li><strong>Device and Usage Information:</strong> We collect basic technical information like your browser type and device display size to make sure pages load fast and fit your screen properly, as well as to keep your account safe from spam and misuse.</li>
            </ul>

            <h2>2. How We Use Your Information</h2>
            <ul>
                <li>To create your account and keep you securely logged in across your phone, tablet, and computer.</li>
                <li>To lock in your court bookings instantly and ensure no other team can book the same slot.</li>
                <li>To send you important match alerts, such as booking confirmation receipts, login verification codes, and schedule updates.</li>
                <li>To share your player name and contact number with the venue manager so they know who to welcome on the pitch.</li>
                <li>To improve court discovery and ensure a fair, reliable platform for everyone.</li>
            </ul>

            <h2>3. When Information Is Shared</h2>
            <p>We never sell, rent, or trade your personal information to advertisers or marketing companies. We only share details in these specific situations:</p>
            <ul>
                <li><strong>With Court Managers:</strong> When you book a court, that specific venue manager receives your name and contact phone number so they can prepare the turf, set aside equipment, and coordinate match kickoff.</li>
                <li><strong>With Essential Service Providers:</strong> We work with trusted partners to deliver automated booking emails, verification codes, and secure hosting. These partners can only use your data to provide these direct services to us.</li>
                <li><strong>For Legal Reasons:</strong> Only if required by applicable law, court order, or official regulation in Nepal.</li>
            </ul>

            <h2>4. Keeping Your Data Safe</h2>
            <p>We take safeguarding your information seriously:</p>
            <ul>
                <li>Your passwords are encrypted automatically and cannot be decrypted by anyone.</li>
                <li>All communication between your browser and our servers is protected with modern web encryption.</li>
                <li>Player records and venue administration are separated with role-based permissions, meaning managers can only view bookings made at their own court.</li>
            </ul>

            <h2>5. Your Choices and Privacy Rights</h2>
            <aside class="legal-callout legal-callout--brand">
                <p><strong>You are always in control of your data.</strong> You can update your profile information, request a copy of your booking history, or permanently delete your account at any time from your settings or by writing to <a href="mailto:hello@goalspace.com">hello@goalspace.com</a>.</p>
            </aside>
            <ul>
                <li><strong>Update Your Details:</strong> You can edit your name, contact phone number, and profile picture at any time in your Account Settings.</li>
                <li><strong>Download or Delete:</strong> You can download your match history or permanently delete your account and personal details directly from your security settings.</li>
            </ul>

            <h2>6. Cookies and Preferences</h2>
            <p>GoalSpace uses simple session cookies and local browser storage strictly for necessary features, such as keeping you logged in and remembering your dark mode preference. We do not use third-party tracking or advertising cookies.</p>

            <h2>7. Questions and Contact</h2>
            <p>If you have any questions or feedback about our privacy practices, please contact us anytime at <a href="mailto:hello@goalspace.com">hello@goalspace.com</a> or visit our <a href="' . base_url('pages/page.php?slug=contact') . '">Contact page</a>.</p>
        ',
        ],
        'terms'  => [
            'title'   => 'Terms of Service',
            'summary' => 'Clear terms governing the use of GoalSpace for players, managers, and visitors.',
            'body'    => '
            <p class="updated-note">Last updated: November 2026</p>

            <p>Welcome to GoalSpace. By using our website, signing up for an account, or reserving a futsal court, you agree to these Terms of Service. We have written them in plain, easy-to-understand language so everyone knows their rights and responsibilities.</p>

            <h2>1. Accounts and Fair Play</h2>
            <ul>
                <li>You must be at least 16 years old (or have consent from a parent or guardian) to create an account on GoalSpace.</li>
                <li>Please use your real name, active email, and working phone number so venue managers and our support team can reach you about your matches.</li>
                <li>You are responsible for keeping your login credentials secure and for all bookings completed under your account.</li>
                <li>We reserve the right to pause or close accounts that submit fake bookings, engage in abusive behavior, or disrupt other players.</li>
            </ul>

            <h2>2. Court Bookings and Kickoff Times</h2>
            <ul>
                <li><strong>Instant Confirmation:</strong> The moment you complete checkout, your time slot is locked in real time. No verbal confirmations or back-and-forth phone calls needed.</li>
                <li><strong>Arriving on Time:</strong> Please arrive at the venue at least 10 minutes before kickoff so you have time to lace up and warm up. Game time starts and ends promptly at your scheduled hour.</li>
                <li><strong>Footwear and Pitch Rules:</strong> Every futsal venue has specific turf guidelines (such as flat-soled futsal shoes or turf trainers, and no metal cleats). Players agree to respect venue rules, facilities, and staff.</li>
            </ul>

            <h2>3. Pricing and Payments</h2>
            <ul>
                <li><strong>Transparent Rates:</strong> Court hourly rates are set directly by venue managers and clearly shown before you confirm your game. There are no surprise checkout fees.</li>
                <li><strong>Payment Options:</strong> Depending on what the venue manager offers, you can pay a 20% advance online with the rest due at the ground, pay the full fee upfront via the court\'s merchant QR code, or pay the full amount when you arrive.</li>
                <li><strong>Direct QR Transfers:</strong> Digital payments via Khalti, eSewa, or mobile banking QR go directly to the verified merchant account of the venue.</li>
            </ul>

            <h2>4. Cancellations and Refunds</h2>
            <aside class="legal-callout legal-callout--warn">
                <p><strong>The 24-hour notice window:</strong> Cancel at least 24 hours before kickoff for a 100% full refund or booking credit. Cancellations made within 24 hours of kickoff forfeit the advance deposit to protect the venue from empty turf.</p>
            </aside>
            <ul>
                <li><strong>24+ Hours Before Match:</strong> Cancellations made at least 24 hours prior to kickoff receive a complete 100% refund or platform credit.</li>
                <li><strong>Within 24 Hours of Match:</strong> For cancellations inside 24 hours, the advance deposit is retained by the venue to cover lost booking opportunities.</li>
                <li><strong>No-Shows:</strong> Failing to show up for a confirmed match forfeits your deposit. Repeated unexcused no-shows may lead to booking restrictions.</li>
            </ul>

            <h2 id="for-managers">5. Court Manager Standards</h2>
            <p>Court operators who list their futsal facilities on GoalSpace agree to maintain the following standards:</p>
            <ul>
                <li><strong>Accurate Details:</strong> Ground descriptions, grass type, amenities, photos, and hourly rates must remain accurate and up to date.</li>
                <li><strong>Guaranteed Turf Access:</strong> Every confirmed reservation made on GoalSpace must be honored. Double-booking a slot through external phone calls or walk-ins is strictly prohibited.</li>
                <li><strong>Respecting Player Privacy:</strong> Customer contact details may only be used to coordinate bookings and never for unsolicited commercial promotions.</li>
            </ul>

            <h2>6. Venue Safety and Platform Role</h2>
            <p>GoalSpace provides the online platform connecting players with futsal courts. Physical ground conditions, changing rooms, parking security, weather disruptions, and player conduct are managed directly by each venue. Players participate at their own discretion and are encouraged to play safely with respect for teammates and opponents.</p>

            <h2>7. Updates to These Terms</h2>
            <p>We may refresh these terms from time to time as we introduce new features or improve the platform. When updates occur, we will post the revised date at the top of this page. Continuing to use GoalSpace means you accept the updated terms.</p>
        ',
        ],
        'contact' => [
            'title'   => 'Contact Us',
            'summary' => 'Get in touch with the GoalSpace team for support, court onboarding, and inquiries.',
            // KEPT (removed per request): the "Support Channels" heading and its four-item
            // list repeated the same email addresses, phone number and Kathmandu address
            // that the sidebar card on this very page already shows, a few hundred pixels
            // below. The intro now runs straight into the form + channels split.
            'body'    => '
            <p>Whether you need assistance with a current booking, want to register your futsal court on our platform, or simply have feedback to share, we are here to help.</p>

            <p class="contact-lead-line">Send a message using the form and our team will get back to you promptly, usually within 4 hours during business days. Prefer to write directly? The channels on the right are all monitored.</p>
        ',
        ],
        'help'    => [
            'title'   => 'Help and Support',
            'summary' => 'Comprehensive answers and tutorials for players, court managers, and administrators.',
            'body'    => '
            <h2 id="for-players">Player Guide</h2>
            <h3>How do I find and book an open futsal court?</h3>
            <p>Browse courts on the <a href="' . base_url('pages/courts.php') . '">Courts page</a> or search by city and neighborhood. Tap any court to view available dates, then click on your preferred open time slot to begin checkout.</p>

            <h3>How does payment work?</h3>
            <p>GoalSpace supports flexible payment options. You can pay a 20% advance online and settle the balance when you arrive, pay 100% upfront via the court\'s official QR code (Khalti, eSewa, or IME Pay), or pay directly at the venue counter.</p>

            <h3>Can I reschedule or cancel my match?</h3>
            <p>Yes. Go to <a href="' . base_url('pages/my_bookings.php') . '">My Bookings</a>, choose your upcoming game, and tap Cancel or Reschedule. Cancellations made 24 hours or more before kickoff qualify for a full refund.</p>

            <h2 id="for-managers">Court Manager Guide</h2>
            <h3>How do I list my futsal ground on GoalSpace?</h3>
            <p>Sign up and select the <strong>Manager</strong> account role, or visit <a href="%MANAGER_URL%">Become a Manager</a>. From your manager dashboard, navigate to "My Grounds" and click "Add Ground" to set your rates, photos, and ground specifications.</p>

            <h3>How do I configure digital QR payments?</h3>
            <p>In "My Grounds", click "Edit" on your court and locate the Payment QR Code section. Upload a clear photo or screenshot of your Khalti, eSewa, or mobile banking QR code so players can scan and transfer fees directly to you.</p>

            <h3>How do I mark payments collected in cash?</h3>
            <p>In your manager Bookings tab, locate the player\'s reservation and click "Mark Paid". The booking status will immediately update to reflect full settlement.</p>

            <h3>Can I block courts for tournaments or private maintenance?</h3>
            <p>Yes. Under court settings, open "Blocked Dates and Times" to temporarily close specific slots from public availability without taking down your entire court profile.</p>

            <h2 id="general-questions">General Questions</h2>
            <h3>What should I do if a venue is closed upon arrival?</h3>
            <p>Please contact our support team immediately at <a href="mailto:hello@goalspace.com">hello@goalspace.com</a> with your booking reference code. We will verify the incident with the manager and promptly issue a full refund or credit.</p>
        ',
        ],
    ];
}

/**
 * Resolve a legal/static page.
 * Falls back to the static defaults in legal_pages_defaults()
 * when the `pages` table is missing or the slug is not present.
 */
function page_content(string $slug): ?array
{
    global $conn;
    $defaults = legal_pages_defaults();
    $base = isset($defaults[$slug]) ? $defaults[$slug] : null;
    if ($base === null) {
        return null;
    }
    // Try the live DB first (table may not exist on a fresh install).
    try {
        $stmt = $conn->prepare('SELECT title, summary, body, updated_at FROM pages WHERE slug = ?');
        if ($stmt) {
            $stmt->bind_param('s', $slug);
            $stmt->execute();
            $stmt->bind_result($title, $summary, $body, $updated_at);
            if ($stmt->fetch()) {
                $stmt->close();
                return [
                    'title'       => (string)$title,
                    'summary'     => (string)$summary,
                    'body'        => (string)$body,
                    'updated_at'  => $updated_at ? (string)$updated_at : '',
                ];
            }
            $stmt->close();
        }
    } catch (Exception $e) {
        // table missing or other DB issue: keep the static fallback
    }
    return $base;
}

/**
 * Persist an edited legal/static page. Inserts or updates the `pages` row.
 * Body HTML is sanitized via allowlist (vanilla, no framework).
 * @return bool true on success
 */
function sanitize_page_body(string $html): string
{
    // Allow only safe formatting tags; strip scripts, iframes, objects, forms, event handlers.
    // div/span/section/aside/time were added for the card grids, callout boxes and the
    // "last updated" chip. None of them load a resource or carry a URL, so they add no
    // injection surface beyond what <p class="..."> already had; the attribute passes
    // below still remove on* handlers, style, and non-safe href protocols.
    $allowed = '<p><br><h2><h3><h4><ul><ol><li><strong><em><b><i><u><a><blockquote><code><pre><hr>'
             . '<div><span><section><aside><time><figure><figcaption><dl><dt><dd><small><mark>';
    $html = strip_tags($html, $allowed);
    // Remove event-handler attributes (onclick= etc.)
    $html = preg_replace('/\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html);
    // Remove style attributes that could hide content or exfiltrate.
    $html = preg_replace('/\s+style\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html);
    // For <a> tags: validate href is a safe target, then rewrite ONLY the href value.
    //
    // Two bugs lived here. (1) The allowlist was https?|mailto:|#, but base_url()
    // returns a root-relative path such as "/pages/courts.php", so every internal link
    // written into page copy - the About page's contact link, the whole Help page -
    // was silently rewritten to "#". (2) The match stopped at the closing quote and
    // never consumed the tag's ">", so a rejected href replaced the opening tag and
    // left its ">" behind as stray text. That is where the visible
    // "or visit our >Contact page." came from.
    // The /s matters: without it the href pattern cannot span a newline, so an
    // attribute like href="java\nscript:alert(1)" never reached the check at all -
    // and browsers strip newlines out of URLs, so that one executes.
    $html = preg_replace_callback('/(<a\s[^>]*?href\s*=\s*)(["\'])(.*?)\2/is', function ($m) {
        $val = rawurldecode(html_entity_decode($m[3], ENT_QUOTES, 'UTF-8'));
        // Strip whitespace/control chars that could bypass protocol check
        $clean = preg_replace('/[\s\x00-\x1f\x7f]+/', '', $val);
        $isAbsolute = (bool)preg_match('~^(https?://|mailto:|tel:|#)~i', $clean);
        // Root-relative is safe, but "//host" is protocol-relative and points off-site.
        $isRelative = strncmp($clean, '/', 1) === 0 && strncmp($clean, '//', 2) !== 0;
        $target = ($isAbsolute || $isRelative) ? $clean : '#';
        return $m[1] . $m[2] . e($target) . $m[2];
    }, $html);
    return trim($html);
}

function save_page(string $slug, string $title, string $summary, string $body): bool
{
    global $conn;
    $defaults = legal_pages_defaults();
    if (!isset($defaults[$slug])) {
        return false;
    }
    $title = mb_substr(trim($title), 0, 150);
    $summary = mb_substr(trim($summary), 0, 255);
    $body = sanitize_page_body($body);
    $stmt = $conn->prepare(
        'INSERT INTO pages (slug, title, summary, body) VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE title = VALUES(title), summary = VALUES(summary), body = VALUES(body), updated_at = CURRENT_TIMESTAMP'
    );
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('ssss', $slug, $title, $summary, $body);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

function render_json_ld(array $data): string
{
    return '<script type="application/ld+json">' . "\n" . json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) . "\n" . '</script>';
}

function ground_seo_meta(array $ground): void
{
    global $page_title, $page_description, $page_image, $page_url, $og_type;
    $title = $ground['name'];
    $loc  = isset($ground['address']) && $ground['address'] !== ''
        ? $ground['address'] : (isset($ground['city']) && $ground['city'] !== '' ? $ground['city'] : 'GoalSpace');
    $page_title       = $title . ' - Book futsal court';
    $page_description = 'Book the ' . $ground['name'] . ' futsal court'
        . ($loc !== 'GoalSpace' ? ' in ' . $loc : '')
        . '. Check real-time availability, prices, and pay securely with GoalSpace.';
    $img = ground_cover($ground['id']);
    $page_image = $img ? absolute_url($img) : absolute_url('assets/img/icon-512.png');
    $page_url     = absolute_url('pages/ground.php?id=' . (int) $ground['id'] . (isset($ground['slug']) && $ground['slug'] !== '' ? '&slug=' . $ground['slug'] : ''));
    $og_type      = 'article';
}

function ground_detail_url(int $ground_id): string
{
    $slug = ground_slug($ground_id);
    if ($slug !== '') {
        return base_url('pages/ground.php?id=' . $ground_id . '&slug=' . $slug);
    }
    return base_url('pages/ground.php?id=' . $ground_id);
}

function ground_slug(int $ground_id): string
{
    global $conn;
    $slug = '';
    $stmt = $conn->prepare('SELECT slug FROM grounds WHERE id = ? LIMIT 1');
    if ($stmt) {
        $stmt->bind_param('i', $ground_id);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($row = $res->fetch_assoc()) {
            $slug = (string) ($row['slug'] ?? '');
        }
        $stmt->close();
    }
    return $slug;
}

function ground_json_ld(array $ground): string
{
    $rating = ground_rating($ground['id']);
    $img    = ground_cover($ground['id']);
    $price  = isset($ground['price']) ? (float) $ground['price'] : 0.0;
    $loc    = $ground['address'] ?? ($ground['city'] ?? '');
    $data   = [
        '@context' => 'https://schema.org',
        '@type'    => 'SportsActivityLocation',
        'name'     => $ground['name'],
        'image'    => $img ? [absolute_url($img)] : [absolute_url('assets/img/icon-512.png')],
        'address'  => [
            '@type'           => 'PostalAddress',
            'streetAddress'   => $ground['address'] ?? '',
            'addressLocality' => $ground['city'] ?? '',
            'addressRegion'   => $ground['state'] ?? '',
            'postalCode'      => $ground['zip'] ?? '',
            'addressCountry'  => 'NP',
        ],
        'geo' => [
            '@type'      => 'GeoCoordinates',
            'latitude'   => $ground['lat'] ?? null,
            'longitude'  => $ground['lng'] ?? null,
        ],
        'priceRange'  => $price > 0 ? '$' . number_format($price, 2) : 'Ask',
        'sport'       => 'Futsal',
        'aggregateRating' => [
            '@type'         => 'AggregateRating',
            'ratingValue'   => $rating['avg'] ?? null,
            'reviewCount'   => $rating['count'] ?? 0,
            'bestRating'    => 5,
            'worstRating'   => 1,
        ],
        'owner' => [
            '@type'       => 'Organization',
            'name'        => 'GoalSpace',
            'telephone'   => '+977-9800-000-000',
            'email'       => 'hello@goalspace.com',
            'url'         => absolute_url('/'),
        ],
        'areaServed' => [
            '@type'            => 'AdministrativeArea',
            'name'             => 'Kathmandu Valley',
            'addressRegion'    => 'Bagmati',
            'addressLocality'  => 'Kathmandu',
        ],
    ];
    return render_json_ld($data);
}

/**
 * True when the court is the dedicated demo/practice court.
 */
function is_demo_ground(array $ground): bool
{
    return isset($ground['slug']) && $ground['slug'] === 'demo-court';
}

/**
 * Human-friendly owner label. The demo court is presented as GoalSpace itself.
 */
function ground_owner_label(array $ground): string
{
    if (is_demo_ground($ground)) {
        return 'GoalSpace';
    }
    return (string) ($ground['owner_name'] ?? '');
}
