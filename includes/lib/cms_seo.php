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
            <p class="about-lead">GoalSpace is Nepal\'s dedicated futsal discovery and court reservation platform, connecting sports enthusiasts directly with venue operators in real time.</p>
            <p>Prior to GoalSpace, coordinating a match required navigating busy phone lines, uncertain availability, and unconfirmed reservations. GoalSpace provides immediate operational clarity: view verified real-time availability, secure court slots instantly, and take to the pitch with certainty.</p>
            </div>

            <h2>Core Principles</h2>
            <div class="feature-grid">
                <div class="feature-card">
                    <span class="feature-ico"><i class="fa-solid fa-calendar-check"></i></span>
                    <h3>Guaranteed Scheduling</h3>
                    <p>Every confirmed booking is locked in the system instantly, eliminating duplicate bookings and scheduling conflicts.</p>
                </div>
                <div class="feature-card">
                    <span class="feature-ico"><i class="fa-solid fa-eye"></i></span>
                    <h3>Complete Transparency</h3>
                    <p>Comprehensive facility specifications, hourly rates, surface types, amenities, and player reviews are openly displayed for every venue.</p>
                </div>
                <div class="feature-card">
                    <span class="feature-ico"><i class="fa-solid fa-chart-line"></i></span>
                    <h3>Venue Management Tools</h3>
                    <p>Court operators leverage dedicated management tools to automate bookings, verify digital transactions, and optimize venue utilization.</p>
                </div>
            </div>

            <h2>Platform Users</h2>
            <div class="persona-grid">
                <div class="persona-card">
                    <span class="persona-ico"><i class="fa-solid fa-futbol"></i></span>
                    <h3>Players &amp; Teams</h3>
                    <p>Discover venues by geographic location and amenities, review live availability, secure court time in seconds, and track match records.</p>
                    <a class="persona-cta" href="' . base_url('pages/courts.php') . '">Explore Courts <i class="fa-solid fa-arrow-right"></i></a>
                </div>
                <div class="persona-card">
                    <span class="persona-ico"><i class="fa-solid fa-store"></i></span>
                    <h3>Venue Operators</h3>
                    <p>Modernize front-desk operations, replace physical ledger logs, accept direct digital payments, and manage schedule availability effortlessly.</p>
                    <a class="persona-cta" href="' . base_url('pages/register.php?role=manager') . '">List Your Facility <i class="fa-solid fa-arrow-right"></i></a>
                </div>
                <div class="persona-card">
                    <span class="persona-ico"><i class="fa-solid fa-trophy"></i></span>
                    <h3>Tournament Organizers</h3>
                    <p>Identify vetted venues with multi-court capacity, floodlighting installations, and spectator facilities for competitive events.</p>
                    <a class="persona-cta" href="' . base_url('pages/courts.php') . '">Host an Event <i class="fa-solid fa-arrow-right"></i></a>
                </div>
            </div>

            <h2>Inquiries &amp; Partnerships</h2>
            <p>For strategic partnerships, court onboarding, or platform support, our Kathmandu-based team is accessible via email at <a href="mailto:hello@goalspace.com">hello@goalspace.com</a> or through our <a href="' . base_url('pages/page.php?slug=contact') . '">Contact page</a>.</p>
        ',
        ],
        'privacy' => [
            'title'   => 'Privacy Policy',
            'summary' => 'Comprehensive information on data protection, processing standards, and user privacy rights.',
            'body'    => '
            <p class="updated-note">Last updated: November 2026</p>

            <p>GoalSpace is committed to maintaining the confidentiality, security, and integrity of your personal information. This Privacy Policy details the categories of information we collect, the purposes for which we process that data, the safeguards employed to secure it, and your legal rights regarding your personal records.</p>

            <h2>1. Information We Collect</h2>
            <ul>
                <li><strong>Account Credentials:</strong> When creating an account, we collect your name, email address, contact telephone number, and password. Passwords are cryptographically protected upon entry and are never stored or accessible in plain text.</li>
                <li><strong>Reservation Data:</strong> We maintain transactional records of court reservations, including the selected venue, booking date, scheduled hours, payment method, settlement status, and unique booking reference identifier.</li>
                <li><strong>Technical &amp; Diagnostics Data:</strong> Our systems log standard diagnostic metrics such as browser specifications, operating system, and IP address to preserve operational integrity, prevent unauthorized access, and troubleshoot service anomalies.</li>
            </ul>

            <h2>2. Purpose of Processing</h2>
            <ul>
                <li>To authenticate user access and maintain account security across desktop and mobile devices.</li>
                <li>To verify, schedule, and guarantee court reservations without duplicate scheduling.</li>
                <li>To transmit essential transactional communications, including OTP codes, booking confirmations, and schedule revisions.</li>
                <li>To furnish designated venue managers with player identification and contact details necessary for entry coordination and court access.</li>
                <li>To detect, prevent, and remediate fraudulent activity or violations of platform guidelines.</li>
            </ul>

            <h2>3. Information Sharing &amp; Disclosure</h2>
            <p>GoalSpace does not sell, lease, or monetize personal information to third-party commercial entities. Personal information is disclosed exclusively under the following defined parameters:</p>
            <ul>
                <li><strong>Venue Operators:</strong> The operator of a booked facility receives the player\'s registered name and telephone number solely to facilitate ground access, turf allocation, and attendance management.</li>
                <li><strong>Authorized Service Providers:</strong> Trusted infrastructure and communication partners (such as transactional email dispatch and secure database hosting) operating under binding confidentiality and data protection obligations.</li>
                <li><strong>Legal Compliance:</strong> When disclosure is strictly required pursuant to applicable statutory requirements, regulatory proceedings, or enforceable judicial mandates in Nepal.</li>
            </ul>

            <h2>4. Data Protection Standards</h2>
            <p>We deploy robust organizational and technological safeguards to protect personal data:</p>
            <ul>
                <li>All network communications are transmitted across secure, encrypted communication protocols.</li>
                <li>Passwords and sensitive authentication credentials are protected using industry-standard hashing protocols.</li>
                <li>System data is governed by role-based access permissions, ensuring players, venue managers, and administrators access only authorized records.</li>
            </ul>

            <h2>5. User Rights &amp; Data Management</h2>
            <aside class="legal-callout legal-callout--brand">
                <p><strong>User Data Governance:</strong> You retain complete entitlement to review, export, or permanently delete your account and personal booking history at any time from your Account Settings or by contacting <a href="mailto:hello@goalspace.com">hello@goalspace.com</a>.</p>
            </aside>
            <ul>
                <li><strong>Access and Rectification:</strong> You may review and modify your personal profile information, including contact phone and account avatar, directly within Account Settings.</li>
                <li><strong>Account Deletion:</strong> You may request permanent deletion of your account and associated personal data at any time via security settings or written request to our support team.</li>
            </ul>

            <h2>6. Cookies &amp; Session Storage</h2>
            <p>GoalSpace employs strictly necessary session cookies and local storage tokens to preserve user authentication state, interface preferences (such as light or dark display mode), and navigation flow. We do not implement third-party advertising or cross-site tracking mechanisms.</p>

            <h2>7. Inquiries &amp; Privacy Contact</h2>
            <p>For questions, formal notices, or data inquiries regarding our privacy standards, please reach our administrative team at <a href="mailto:privacy@goalspace.com">privacy@goalspace.com</a> or <a href="mailto:hello@goalspace.com">hello@goalspace.com</a>.</p>
        ',
        ],
        'terms'  => [
            'title'   => 'Terms of Service',
            'summary' => 'Terms governing the access and utilization of the GoalSpace court booking platform.',
            'body'    => '
            <p class="updated-note">Last updated: November 2026</p>

            <p>These Terms of Service ("Terms") govern your access to and utilization of the GoalSpace platform, including our website, mobile interfaces, and digital reservation infrastructure. By registering an account, reserving a court, or accessing our services, you agree to comply with and be bound by these Terms.</p>

            <h2>1. Account Registration &amp; Eligibility</h2>
            <ul>
                <li>Users must be at least 16 years of age (or possess consent from a parent or legal guardian) to establish an account on GoalSpace.</li>
                <li>You agree to provide accurate, current, and complete registration information, including your full legal name, active email address, and verified telephone number.</li>
                <li>You maintain sole responsibility for preserving the confidentiality of your login credentials and for all actions conducted under your authenticated account.</li>
                <li>GoalSpace reserves the right to suspend or terminate accounts that provide fraudulent registration information or misuse the booking system.</li>
            </ul>

            <h2>2. Court Reservations</h2>
            <ul>
                <li><strong>Real-Time Allocation:</strong> Upon completion of checkout, your reservation is confirmed and locked in the venue schedule immediately, preventing concurrent duplicate bookings.</li>
                <li><strong>Punctuality &amp; Session Boundaries:</strong> Bookings strictly commence and terminate at the scheduled hours. Players are advised to arrive at the facility at least 10 minutes prior to kickoff. Reserved time cannot be extended due to late arrival.</li>
                <li><strong>Facility Guidelines:</strong> Players agree to comply with all individual facility regulations, including mandatory turf footwear guidelines (non-marking turf or flat-soled shoes; no metal studs) and standard codes of sporting conduct.</li>
            </ul>

            <h2>3. Pricing &amp; Payments</h2>
            <ul>
                <li><strong>Transparent Rates:</strong> Ground hourly rates are determined directly by venue operators and displayed prior to checkout without hidden surcharges.</li>
                <li><strong>Payment Options:</strong> Depending on the venue\'s configuration, reservations may be secured via full online payment, an advance deposit with remaining balance payable upon arrival, or full payment on-site.</li>
                <li><strong>Merchant Transfers:</strong> Digital QR transactions (e.g. Khalti, eSewa, mobile banking) transfer funds directly to the registered merchant account of the respective venue.</li>
            </ul>

            <h2>4. Cancellations &amp; Refunds</h2>
            <aside class="legal-callout legal-callout--warn">
                <p><strong>24-Hour Notice Policy:</strong> Cancellations submitted at least 24 hours prior to scheduled kickoff qualify for a 100% refund or platform credit. Cancellations within 24 hours forfeit the advance deposit to compensate the venue for allocated turf capacity.</p>
            </aside>
            <ul>
                <li><strong>Timely Notice (24+ hours prior):</strong> Cancellations submitted 24 or more hours before kickoff qualify for a 100% refund or platform rebooking credit.</li>
                <li><strong>Late Cancellation (within 24 hours):</strong> For cancellations made within 24 hours of kickoff, the advance deposit is retained by the venue operator to mitigate idle turf vacancy.</li>
                <li><strong>Non-Attendance:</strong> Failing to attend a confirmed booking without prior cancellation forfeits all deposited funds. Repeated unexcused absences may lead to booking restrictions on your account.</li>
            </ul>

            <h2 id="for-managers">5. Venue Operator Obligations</h2>
            <p>Futsal venue operators who register as Managers on GoalSpace agree to uphold the following standards:</p>
            <ul>
                <li><strong>Listing Accuracy:</strong> Facility specifications, turf type, amenities, operating schedules, and rental rates must remain accurate and up to date.</li>
                <li><strong>Guaranteed Availability:</strong> A confirmed GoalSpace booking is guaranteed. Venues may not reallocate or double-book confirmed time slots.</li>
                <li><strong>Data Confidentiality:</strong> Customer contact details provided to venue operators must be used solely for reservation coordination and must not be used for unsolicited promotional communications.</li>
            </ul>

            <h2>6. Limitation of Liability</h2>
            <p>GoalSpace provides the digital scheduling infrastructure connecting players with independent futsal venue operators. Physical facility maintenance, ground conditions, spectator areas, safety measures, and on-site player conduct remain the sole responsibility of individual venue managers and participants. To the fullest extent permitted by applicable law, GoalSpace disclaims liability for bodily injuries, property damage, or disputes arising at partner facilities.</p>

            <h2>7. Terms Modifications</h2>
            <p>GoalSpace reserves the right to revise these Terms periodically to reflect platform enhancements or regulatory requirements. Material revisions will be reflected with an updated effective date. Continued use of the platform following published modifications constitutes acceptance of the revised Terms.</p>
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
                // If the DB row is from an older schema/migration before November 2026,
                // sync it to the updated professional default.
                $updatedTime = $updated_at ? strtotime($updated_at) : 0;
                if ($updatedTime < strtotime('2026-11-05 00:00:00')) {
                    @save_page($slug, $base['title'], (string)($base['summary'] ?? ''), (string)($base['body'] ?? ''));
                    return $base;
                }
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
