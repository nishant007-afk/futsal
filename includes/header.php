<?php
if (!isset($conn)) {
    require_once __DIR__ . '/../config/db.php';
}
$site_user = is_logged_in() ? current_user() : null;
$flash = get_flash();
if (!$flash && isset($_GET['logged_out']) && $_GET['logged_out'] === '1') {
    $flash = [
        'type'    => 'success',
        'message' => 'You have been logged out successfully.',
        'detail'  => null,
    ];
}
$active = basename($_SERVER['SCRIPT_NAME']);
$activeSection = '';
if (in_array($active, ['ground.php', 'courts.php', 'book.php', 'payment.php', 'receipt.php', 'receipt_pdf.php', 'booking_ics.php'], true)) {
    $activeSection = 'grounds';
} elseif (in_array($active, ['my_bookings.php', 'notifications.php', 'notification_details.php', 'booking_details.php', 'reschedule.php'], true)) {
    $activeSection = 'my_bookings';
} elseif (in_array($active, ['profile.php', 'favorites.php', 'settings.php', 'settings_account.php', 'settings_notifications.php', 'settings_preferences.php', 'security.php'], true)) {
    $activeSection = 'profile';
}

$scriptDir = basename(dirname($_SERVER['SCRIPT_NAME']));
// KEPT (removed per request): the admin console rendered a fixed left sidebar and
// $has_sidebar reserved 260px of horizontal padding for it.
//     $has_sidebar = $site_user && $site_user['role'] === 'admin' && in_array($scriptDir, ['admin'], true);
// The admin console now uses the top navbar with dropdown submenus, so nothing is
// reserved. The class is still added so .has-sidebar rules stay reachable, and
// `body.has-sidebar.adm-topnav` cancels the old padding.
$has_sidebar = false;
$is_admin_console = $site_user && $site_user['role'] === 'admin' && in_array($scriptDir, ['admin'], true);

// Admin top navigation. Each entry is either a direct link or a titled group of
// dropdown links. 'match' lists the script basenames that light the item up, so
// sub-pages (edit_user.php, notify_policy.php) highlight their parent section.
// KEPT (removed per request): every item carried a 'sub' line ("Every venue on the
// platform") and its own 'icon'. The dropdown is now a flat list of page names, so
// both keys are gone. The group-level 'icon' stays: that is the glyph in the parent
// button, which is still wanted.
$admNav = [
    [
        'label' => 'Dashboard', 'icon' => 'fa-solid fa-gauge-high',
        'items' => [['label' => 'Dashboard', 'href' => 'admin/dashboard', 'match' => ['dashboard.php']]],
    ],
    [
        'label' => 'Operations', 'icon' => 'fa-solid fa-diagram-project',
        'items' => [
            ['label' => 'All Courts', 'href' => 'courts', 'match' => ['courts.php']],
            ['label' => 'Courts Management', 'href' => 'admin/grounds', 'match' => ['grounds.php']],
            ['label' => 'Bookings Management', 'href' => 'admin/bookings', 'match' => ['bookings.php']],
            ['label' => 'Court Reviews', 'href' => 'admin/reviews', 'match' => ['reviews.php']],
            ['label' => 'Add New Court', 'href' => 'admin/grounds?new=1', 'match' => []],
        ],
    ],
    [
        'label' => 'Users &amp; Finance', 'icon' => 'fa-solid fa-users-gear',
        'items' => [
            ['label' => 'User Accounts', 'href' => 'admin/users', 'match' => ['users.php', 'edit_user.php']],
            ['label' => 'Manager Subscriptions', 'href' => 'admin/settlements', 'match' => ['settlements.php']],
            ['label' => 'Platform Promo Codes', 'href' => 'admin/promos', 'match' => ['promos.php']],
        ],
    ],
    [
        'label' => 'Platform Settings', 'icon' => 'fa-solid fa-sliders',
        'items' => [
            ['label' => 'Broadcasts &amp; Announcements', 'href' => 'admin/announce', 'match' => ['announce.php', 'notify_policy.php']],
            ['label' => 'Legal Pages &amp; Policies', 'href' => 'admin/pages', 'match' => ['pages.php', 'edit_page.php']],
            ['label' => 'FAQs &amp; Help Content', 'href' => 'faq', 'match' => ['faq.php']],
            ['label' => 'Contact Messages', 'href' => 'admin/contact-messages', 'match' => ['contact_messages.php']],
        ],
    ],
];

// KEPT (removed per request): the $admCrumbs breadcrumb trail and the .adm-crumbs bar
// it rendered. The bar showed a small page name on the left and $page_title on the
// right, directly under a navbar that already carries the same words - and every admin
// page sets its own <h1> plus a back arrow, so the row only ever duplicated them.
// The page's own title is now the single heading.

$role_label = $site_user ? ucfirst($site_user['role']) : '';
$body_role = $site_user ? $site_user['role'] : 'guest';
$body_classes = [$body_role];
if ($is_admin_console) {
    $body_classes[] = 'has-sidebar';
    $body_classes[] = 'adm-topnav';
}
if (in_array($active, ['index.php', '/', ''], true) && !$site_user) {
    $body_classes[] = 'landing';
}
if ($active === 'login.php') {
    $body_classes[] = 'login-page';
}
if ($active === 'courts.php') {
    // The courts page owns search through its filter bar, so the global navbar
    // search is collapsed there to avoid two competing inputs stacked together.
    $body_classes[] = 'courts-page';
}
if ($active === 'faq.php') {
    // The FAQ canvas is a soft off-white so its pure-white topic cards read as elevated.
    $body_classes[] = 'faq-page';
}
if ($active === 'register.php') {
    $body_classes[] = 'register-page';
}
if (in_array($active, ['login.php', 'register.php', 'forgot_password.php', 'reset_password.php', 'verify.php', 'otp_verify.php', 'google_setup.php', 'change_email_otp.php', 'change_password_otp.php', 'delete_account_otp.php'], true)) {
    $body_classes[] = 'auth-page';
}
if ($active === 'page.php' && ($_GET['slug'] ?? '') === 'contact') {
    $body_classes[] = 'contact-page';
}
if (in_array($active, ['settings.php', 'settings_account.php', 'settings_notifications.php', 'settings_preferences.php', 'security.php'], true)) {
    $body_classes[] = 'settings-page';
}
if ($active === 'booking_details.php') {
    // The booking details canvas is slate-50 so its pure-white cards read as elevated.
    $body_classes[] = 'booking-details-page';
}
if (in_array($active, ['booking_details.php', 'payment.php', 'reschedule.php'], true)) {
    // Transactional flows keep the back arrow: leaving mid-flow needs an
    // explicit way back to the booking it belongs to.
    $body_classes[] = 'flow-page';
}
$body_class = implode(' ', $body_classes);

// Back button (mobile-first): injected top-left on form/detail pages. Desktop
// only where there's no persistent nav.
$pageBack = false;
$pageBackUrl = base_url('/');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, interactive-widget=resizes-content">
    <meta name="color-scheme" content="light dark">
    <meta name="theme-color" content="#ffffff" id="metaThemeColor">
    <script>document.documentElement.classList.add('js');
    try {
        var savedTheme = localStorage.getItem('goalspace-theme');
        var prefersDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
        var theme = savedTheme === 'dark' ? 'dark' : (savedTheme === 'system' ? (prefersDark ? 'dark' : 'light') : 'light');
        if (theme === 'dark') document.documentElement.setAttribute('data-theme', 'dark');
        var colorSchemeMeta = document.querySelector('meta[name="color-scheme"]');
        if (colorSchemeMeta) colorSchemeMeta.content = savedTheme === 'dark' ? 'dark' : (savedTheme === 'light' ? 'light' : 'light dark');
        var themeColorMeta = document.getElementById('metaThemeColor') || document.querySelector('meta[name="theme-color"]');
        if (themeColorMeta) themeColorMeta.content = theme === 'dark' ? '#0a0f0c' : '#ffffff';
    } catch (e) {}
    try {
        if (localStorage.getItem('goalspace-sidebar-collapsed') === '1') {
            document.documentElement.classList.add('sidebar-collapsed');
        }
    } catch (e) {}
    if ('scrollRestoration' in history) { history.scrollRestoration = 'manual'; }
    if (/[?&]page=\d+/.test(location.search)) { window.scrollTo(0, 0); document.documentElement.scrollTop = 0; }
    // The host's anti-bot challenge reloads the page with ?i=1; clean it from the
    // address bar so the URL always stays clean.
    try {
        var __gsUrl = new URL(location.href);
        var __needClean = false;
        if (__gsUrl.searchParams.has('i') && __gsUrl.searchParams.get('i') === '1') {
            __gsUrl.searchParams.delete('i');
            __needClean = true;
        }
        if (__gsUrl.searchParams.has('logged_out')) {
            __gsUrl.searchParams.delete('logged_out');
            __needClean = true;
        }
        if (__needClean) {
            history.replaceState(null, '', __gsUrl.pathname + __gsUrl.search + __gsUrl.hash);
        }
    } catch (e) {}</script>
<?php
$tab_title_prefix = '';
if (isset($page_title) && trim((string)$page_title) !== '') {
    $raw_t = trim((string)$page_title);
    $raw_t = str_ireplace(['&bull;', '&#8226;'], '·', $raw_t);
    $raw_t = html_entity_decode($raw_t, ENT_QUOTES, 'UTF-8');
    $raw_t = preg_replace('/\s*(\||-|·)\s*GoalSpace\s*$/i', '', $raw_t);
    if (strcasecmp($raw_t, 'GoalSpace') !== 0 && $raw_t !== '') {
        $tab_title_prefix = $raw_t . ' | ';
    }
}
$full_page_title = $tab_title_prefix . 'GoalSpace';
?>
    <title><?php echo e($full_page_title); ?></title>
    <?php
    $og_title = $full_page_title;
    $og_desc  = isset($page_description) ? e($page_description) : e('Book futsal courts online. Find a free court near you, choose your slot, and pay securely with GoalSpace.');
    $og_image = isset($page_image) ? e($page_image) : e(absolute_url('assets/img/icon-512.png'));
    $og_url   = isset($page_url)    ? e($page_url) : e(absolute_url());
    $og_type  = isset($og_type) && $og_type === 'article' ? 'article' : 'website';
    ?>
    <?php if (in_array($scriptDir, ['admin', 'manager'], true) || in_array($active, ['login.php', 'register.php', 'forgot_password.php', 'reset_password.php', 'verify.php', 'otp_verify.php', 'google_setup.php', 'settings.php', 'settings_account.php', 'settings_notifications.php', 'settings_preferences.php', 'security.php', 'receipt.php', 'receipt_pdf.php', 'booking_ics.php', 'my_bookings.php', 'booking_details.php', 'book.php', 'payment.php', 'thank_you.php'], true)): ?>
    <meta name="robots" content="noindex, nofollow, noarchive, nosnippet">
    <meta name="googlebot" content="noindex, nofollow, noarchive, nosnippet">
    <?php endif; ?>
    <meta name="description" content="<?php echo $og_desc; ?>">
    <meta property="og:title" content="<?php echo $og_title; ?>">
    <meta property="og:description" content="<?php echo $og_desc; ?>">
    <meta property="og:image" content="<?php echo $og_image; ?>">
    <meta property="og:url" content="<?php echo $og_url; ?>">
    <meta property="og:type" content="<?php echo $og_type; ?>">
    <meta property="og:site_name" content="GoalSpace">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?php echo $og_title; ?>">
    <meta name="twitter:description" content="<?php echo $og_desc; ?>">
    <meta name="twitter:image" content="<?php echo $og_image; ?>">
    <link rel="canonical" href="<?php echo $og_url; ?>">
    <link rel="icon" type="image/svg+xml" href="<?php echo base_url('assets/img/favicon.svg'); ?>">
    <link rel="icon" type="image/png" sizes="32x32" href="<?php echo base_url('assets/img/favicon-32x32.png'); ?>">
    <link rel="icon" type="image/png" sizes="16x16" href="<?php echo base_url('assets/img/favicon-16x16.png'); ?>">
    <link rel="apple-touch-icon" sizes="180x180" href="<?php echo base_url('assets/img/apple-touch-icon.png'); ?>">
    <?php
    $ga_id = env('GA_MEASUREMENT_ID') ?: env('GOOGLE_ANALYTICS_ID');
    ?>
    <?php if (!empty($ga_id)): ?>
    <!-- Google Analytics (GA4) -->
    <script async src="https://www.googletagmanager.com/gtag/js?id=<?php echo urlencode($ga_id); ?>"></script>
    <script>
      window.dataLayer = window.dataLayer || [];
      function gtag(){dataLayer.push(arguments);}
      gtag('js', new Date());
      gtag('config', '<?php echo e($ga_id); ?>', {
        anonymize_ip: true,
        cookie_flags: 'SameSite=Lax;Secure'
      });
    </script>
    <?php endif; ?>
    <script>
      window.addEventListener('beforeinstallprompt', function (e) {
        e.preventDefault();
        return false;
      });
      if ('serviceWorker' in navigator) {
        navigator.serviceWorker.getRegistrations().then(function (regs) {
          for (var r of regs) { r.unregister(); }
        });
      }
    </script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Geist:wght@400;500;600;700;800&display=swap">
    <link rel="stylesheet" href="<?php echo base_url('assets/vendor/fontawesome/css/all.min.css'); ?>">
    <link rel="stylesheet" href="<?php echo base_url('assets/css/style.css?v=' . filemtime(__DIR__ . '/../assets/css/style.css')); ?>">
    <?php if (in_array($active, ['index.php', '/', ''], true) && !$site_user): ?>
    <link rel="preload" as="image" href="<?php echo base_url('assets/img/hero-futsal-play.webp'); ?>" type="image/webp" fetchpriority="high">
    <?php endif; ?>
</head>
<body data-role="<?php echo e($body_role); ?>" data-base="<?php echo e(rtrim(base_url(), '/')); ?>" data-csrf="<?php echo e(csrf_token()); ?>" class="<?php echo e($body_class); ?>">
<a class="skip-link" href="#mainContent">Skip to main content</a>
<div id="appLoader" class="app-loader" aria-hidden="true">
    <div class="al-card">
        <div class="al-ball" aria-hidden="true"></div>
        <div class="al-ground" aria-hidden="true"></div>
        <div class="al-text" id="alText">Loading…</div>
    </div>
</div>
<div id="topBar" class="top-bar" aria-hidden="true"><span></span></div>
<header class="site-header">
    <div class="container header-inner">
        <a href="<?php echo base_url('/'); ?>" class="brand" aria-label="GoalSpace home">
            <span class="brand-mark"><i class="fa-solid fa-futbol"></i></span>
            <span class="brand-name">GoalSpace</span>
        </a>

        <nav class="desktop-main-nav" aria-label="Main navigation">
            <?php if ($site_user && $site_user['role'] === 'manager'): ?>
                <a href="<?php echo base_url('manager/dashboard'); ?>" class="dmn-link <?php echo $active === 'dashboard.php' ? 'active' : ''; ?>">Home</a>
                <a href="<?php echo base_url('manager/grounds'); ?>" class="dmn-link <?php echo $active === 'grounds.php' ? 'active' : ''; ?>">My Courts</a>
                <a href="<?php echo base_url('manager/bookings'); ?>" class="dmn-link <?php echo $active === 'bookings.php' ? 'active' : ''; ?>">Bookings</a>
                <a href="<?php echo base_url('manager/subscription'); ?>" class="dmn-link <?php echo $active === 'subscription.php' ? 'active' : ''; ?>">Subscription</a>
                <a href="<?php echo base_url('faq'); ?>" class="dmn-link <?php echo $active === 'faq.php' ? 'active' : ''; ?>">FAQ</a>
            <?php elseif ($site_user && $site_user['role'] === 'admin'): ?>
                <?php /* Admin console navigation matching live domain grouped dropdown system. */ ?>
                <nav class="adm-nav" aria-label="Admin navigation">
                    <ul class="adm-nav-list">
                        <?php foreach ($admNav as $admEntryIndex => $admEntry):
                            $admIsLast = $admEntryIndex === array_key_last($admNav);
                            $admGroupActive = false;
                            foreach ($admEntry['items'] as $admItem) {
                                if (in_array($active, $admItem['match'], true)) { $admGroupActive = true; break; }
                            }
                            $admFirst = $admEntry['items'][0];
                        ?>
                            <li class="adm-nav-item<?php echo $admIsLast ? ' adm-nav-item--end' : ''; ?>">
                                <?php if (count($admEntry['items']) === 1): ?>
                                    <a class="adm-nav-direct<?php echo $admGroupActive ? ' is-active' : ''; ?>"
                                       href="<?php echo base_url($admFirst['href']); ?>"
                                       <?php echo $admGroupActive ? 'aria-current="page"' : ''; ?>><?php echo $admEntry['label']; ?></a>
                                <?php else: ?>
                                    <button type="button" class="adm-nav-btn<?php echo $admGroupActive ? ' is-active' : ''; ?>"
                                            data-adm-toggle aria-expanded="false" aria-haspopup="true"
                                            aria-controls="admMenu<?php echo (int)$admEntryIndex; ?>">
                                        <span class="adm-nav-btn-label"><?php echo $admEntry['label']; ?></span>
                                        <i class="fa-solid fa-chevron-down adm-nav-caret" aria-hidden="true"></i>
                                    </button>
                                    <ul class="adm-nav-menu" id="admMenu<?php echo (int)$admEntryIndex; ?>">
                                        <li class="adm-nav-menu-title"><?php echo $admEntry['label']; ?></li>
                                        <?php foreach ($admEntry['items'] as $admItem):
                                            $admItemActive = in_array($active, $admItem['match'], true);
                                        ?>
                                            <li>
                                                <a class="adm-nav-link<?php echo $admItemActive ? ' is-active' : ''; ?>"
                                                   href="<?php echo base_url($admItem['href']); ?>"
                                                   <?php echo $admItemActive ? 'aria-current="page"' : ''; ?>>
                                                    <span class="adm-nav-link-text"><?php echo $admItem['label']; ?></span>
                                                </a>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </nav>
            <?php else: ?>
                <a href="<?php echo base_url('/'); ?>" class="dmn-link <?php echo in_array($active, ['index.php', '/', ''], true) ? 'active' : ''; ?>">Home</a>
                <a href="<?php echo grounds_list_url(); ?>" class="dmn-link <?php echo $activeSection === 'grounds' ? 'active' : ''; ?>">Courts</a>
                <?php if ($site_user && $site_user['role'] === 'user'): ?>
                    <a href="<?php echo base_url('my-bookings'); ?>" class="dmn-link <?php echo $activeSection === 'my_bookings' || $active === 'my_bookings.php' ? 'active' : ''; ?>">My bookings</a>
                    <a href="<?php echo base_url('favorites'); ?>" class="dmn-link <?php echo $active === 'favorites.php' ? 'active' : ''; ?>">Saved</a>
                <?php else: ?>
                    <a href="<?php echo base_url('register/manager'); ?>" class="dmn-link">Become a Manager</a>
                <?php endif; ?>
                <a href="<?php echo base_url('faq'); ?>" class="dmn-link <?php echo $active === 'faq.php' ? 'active' : ''; ?>">FAQ</a>
            <?php endif; ?>
        </nav>

        <div class="nav-auth">
            <?php if ($site_user): ?>
                <?php $bellNotifications = user_notifications((int)$site_user['id'], 4); ?>
                <div class="bell-wrap" id="bellWrap">
                    <button type="button" class="bell-btn" id="bellBtn" aria-label="Notifications">
                        <i class="fa-regular fa-bell"></i>
                        <?php $unreadCount = unread_notification_count((int)$site_user['id']); ?>
                        <?php if ($unreadCount > 0): ?>
                            <span class="bell-dot" id="bellDot"><?php echo $unreadCount > 9 ? '9+' : $unreadCount; ?></span>
                        <?php endif; ?>
                    </button>
                    <div class="bell-panel" id="bellPanel">
                        <div class="bell-head">
                            <span class="bell-title-wrap">Notifications<?php if ($unreadCount > 0): ?><span class="bell-head-count"><?php echo $unreadCount; ?></span><?php endif; ?></span>
                            <?php if ($bellNotifications && $unreadCount > 0): ?>
                                <form method="post" action="<?php echo base_url('notifications'); ?>" class="d-inline">
                                    <?php echo csrf_field(); ?>
                                    <button type="submit" name="mark_read" value="1" class="bell-markall-link" id="bellMarkAll">Mark all read</button>
                                </form>
                            <?php endif; ?>
                        </div>
                        <div class="bell-list">
                            <?php if (!$bellNotifications): ?>
                                <p class="bell-empty">You're all caught up.</p>
                            <?php else: ?>
                                <?php foreach ($bellNotifications as $n): ?>
                                    <a href="<?php echo base_url('notification/' . $n['id']); ?>" class="bell-item <?php echo $n['is_read'] ? '' : 'unread'; ?>">
                                        <span class="bell-icon"><i class="fa-solid <?php echo e($n['icon']); ?>"></i></span>
                                        <span class="bell-text">
                                            <span class="bell-row-top">
                                                <span class="bell-title"><?php echo e(str_replace('&middot;', '·', $n['title'])); ?></span>
                                                <?php if (!$n['is_read']): ?><span class="bell-unread-dot" title="Unread"></span><?php endif; ?>
                                                <span class="bell-time"><?php echo e(notification_time($n['created_at'])); ?></span>
                                            </span>
                                            <?php if ($n['body'] !== ''): ?><span class="bell-body"><?php echo e(str_replace('&middot;', '·', $n['body'])); ?></span><?php endif; ?>
                                        </span>
                                    </a>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                        <div class="bell-foot">
                            <a href="<?php echo base_url('notifications'); ?>" class="bell-viewall">View all notifications <i class="fa-solid fa-arrow-right"></i></a>
                        </div>
                    </div>
                </div>
                <div class="profile-wrap" id="profileWrap">
                    <button type="button" class="user-chip nav-profile" id="profileBtn" aria-haspopup="true" aria-expanded="false" title="My account">
                        <span class="avatar"><?php if (!empty($site_user['avatar'])): ?><img src="<?php echo base_url('uploads/avatars/' . rawurlencode($site_user['avatar'])); ?>" alt="<?php echo e($site_user['name']); ?>" decoding="async"><?php else: ?><?php echo e(strtoupper(substr($site_user['name'], 0, 1))); ?><?php endif; ?></span>
                    </button>
                    <div class="profile-menu" role="menu">
                        <div class="profile-menu-head">
                            <span class="avatar"><?php if (!empty($site_user['avatar'])): ?><img src="<?php echo base_url('uploads/avatars/' . rawurlencode($site_user['avatar'])); ?>" alt="<?php echo e($site_user['name']); ?>" decoding="async"><?php else: ?><?php echo e(strtoupper(substr($site_user['name'], 0, 1))); ?><?php endif; ?></span>
                            <span class="chip-name">
                                <span><?php echo e($site_user['name']); ?></span>
                                <em><?php echo e($site_user['email']); ?></em>
                            </span>
                        </div>
                        <a href="<?php echo base_url('profile'); ?>" role="menuitem"><i class="fa-solid fa-user"></i> My Profile</a>
                        <?php if ($site_user && $site_user['role'] === 'manager'): ?>
                            <a href="<?php echo base_url('manager/promos'); ?>" role="menuitem"><i class="fa-solid fa-tags"></i> Promo Codes</a>
                        <?php endif; ?>
                        <a href="<?php echo base_url('settings'); ?>" role="menuitem"><i class="fa-solid fa-gear"></i> Settings</a>
                        <button type="button" class="pm-theme" id="themeToggle" role="menuitem" aria-label="Toggle dark mode" aria-pressed="false">
                            <i class="fa-solid fa-moon" id="themeIcon"></i>
                            <span>Dark mode</span>
                            <span class="pm-switch" aria-hidden="true"><span class="pm-knob"></span></span>
                        </button>
                        <form method="post" action="<?php echo base_url('logout'); ?>" class="m-0">
                            <?php echo csrf_field(); ?>
                            <button type="submit" role="menuitem" class="pm-danger"
                                data-confirm="Are you sure you want to log out of your account?"
                                data-confirm-title="Log out?"
                                data-confirm-type="logout"
                                data-confirm-ok="Log out"
                                data-confirm-cancel="Cancel"><i class="fa-solid fa-right-from-bracket"></i> Logout</button>
                        </form>
                    </div>
                </div>
            <?php else: ?>
                <a href="<?php echo base_url('register'); ?>" class="btn btn-primary btn-sm nav-get-started">Get Started</a>
            <?php endif; ?>
        </div>

        <button class="nav-toggle" id="navToggle" aria-label="Menu"><i class="fa-solid fa-bars-staggered"></i></button>
    </div>
</header>

<?php if ($has_sidebar): ?>
<!-- KEPT (removed per request): persistent desktop sidebar for manager and admin consoles.
     The admin console now navigates through the top navbar dropdowns plus the
     breadcrumb row below, which returns the horizontal space to data tables,
     metrics and charts. This markup is inert: $has_sidebar is false.
     <nav class="nav" id="mainNav" aria-label="Main navigation">
         <div class="nav-sidebar-head">
             <a href="<?php echo base_url('/'); ?>" class="brand" aria-label="GoalSpace home">
                 <span class="brand-mark"><i class="fa-solid fa-futbol"></i></span>
                 <span class="brand-name">GoalSpace</span>
             </a>
             <button type="button" class="sidebar-toggle" id="sidebarToggle" aria-label="Toggle sidebar" aria-expanded="true">
                 <i class="fa-solid fa-angles-left"></i>
             </button>
         </div>
         <?php if ($site_user && $site_user['role'] === 'admin'): ?>
             <a href="<?php echo base_url('admin/dashboard'); ?>" class="<?php echo $active === 'dashboard.php' ? 'active' : ''; ?>"><i class="fa-solid fa-house"></i> <span class="nav-label">Home</span></a>
             <a href="<?php echo base_url('admin/users'); ?>" class="<?php echo $active === 'users.php' ? 'active' : ''; ?>"><i class="fa-solid fa-users"></i> <span class="nav-label">Users</span></a>
             <a href="<?php echo base_url('admin/grounds'); ?>" class="<?php echo $active === 'grounds.php' ? 'active' : ''; ?>"><i class="fa-solid fa-store"></i> <span class="nav-label">Grounds</span></a>
             <a href="<?php echo base_url('admin/bookings'); ?>" class="<?php echo $active === 'bookings.php' ? 'active' : ''; ?>"><i class="fa-solid fa-list-check"></i> <span class="nav-label">Bookings</span></a>
             <a href="<?php echo base_url('admin/announce'); ?>" class="<?php echo $active === 'announce.php' ? 'active' : ''; ?>"><i class="fa-solid fa-bullhorn"></i> <span class="nav-label">Announce</span></a>
             <a href="<?php echo base_url('admin/settlements'); ?>" class="<?php echo $active === 'settlements.php' ? 'active' : ''; ?>"><i class="fa-solid fa-hand-holding-dollar"></i> <span class="nav-label">Billing</span></a>
             <a href="<?php echo base_url('admin/contact-messages'); ?>" class="<?php echo $active === 'contact_messages.php' ? 'active' : ''; ?>"><i class="fa-solid fa-inbox"></i> <span class="nav-label">Messages</span></a>
             <a href="<?php echo base_url('admin/pages'); ?>" class="<?php echo $active === 'pages.php' ? 'active' : ''; ?>"><i class="fa-solid fa-file-pen"></i> <span class="nav-label">Legal pages</span></a>
             <a href="<?php echo base_url('admin/notify-policy'); ?>" class="<?php echo $active === 'notify_policy.php' ? 'active' : ''; ?>"><i class="fa-solid fa-paper-plane"></i> <span class="nav-label">Announce update</span></a>
         <?php endif; ?>
         <a href="<?php echo base_url('faq'); ?>" class="nav-faq <?php echo $active === 'faq.php' ? 'active' : ''; ?>"><i class="fa-solid fa-circle-question"></i> <span class="nav-label">FAQ</span></a>
         <div class="nav-sidebar-foot">
             <div class="nsf-wrap">
                 <p class="nsf-meta">GoalSpace &middot; v1.0</p>
             </div>
         </div>
     </nav>
-->
<?php endif; ?>

<?php /* KEPT (removed per request): the .adm-crumbs orientation row ("Dashboard / Operations /
        Grounds & Courts" on the left, $page_title on the right). Each admin page already
        renders its own <h1> and a back arrow, so the row was a second, smaller heading
        carrying the same words. See the note where $admCrumbs used to be defined. */ ?>

<nav class="bottom-nav" id="bottomNav" aria-label="Primary navigation">
    <?php
    $bnMorePages = ['announce.php', 'settlements.php', 'contact_messages.php', 'pages.php', 'notify_policy.php', 'promos.php', 'reviews.php'];
    $bnMoreActive = in_array($active, $bnMorePages, true);
    ?>
    <?php if ($site_user && $site_user['role'] === 'user'): ?>
        <a href="<?php echo base_url('/'); ?>" class="<?php echo in_array($active, ['index.php', '/', ''], true) ? 'active' : ''; ?>" title="Home" aria-label="Home"><i class="fa-solid fa-house"></i><span class="bn-label" hidden>Home</span></a>
        <a href="<?php echo grounds_list_url(); ?>" class="<?php echo $activeSection === 'grounds' ? 'active' : ''; ?>" title="Courts" aria-label="Courts"><i class="fa-solid fa-layer-group"></i><span class="bn-label" hidden>Courts</span></a>
        <a href="<?php echo base_url('my-bookings'); ?>" class="<?php echo in_array($activeSection, ['my_bookings'], true) || $active === 'my_bookings.php' ? 'active' : ''; ?>" title="My bookings" aria-label="My bookings"><i class="fa-solid fa-calendar-check"></i><span class="bn-label" hidden>Bookings</span></a>
        <a href="<?php echo base_url('profile'); ?>" class="<?php echo $activeSection === 'profile' || $active === 'profile.php' ? 'active' : ''; ?>" title="Profile" aria-label="Profile"><i class="fa-solid fa-user"></i><span class="bn-label" hidden>Profile</span></a>
    <?php elseif ($site_user && $site_user['role'] === 'manager'): ?>
        <?php
        $mgrMorePages = ['subscription.php', 'promos.php'];
        $mgrMoreActive = in_array($active, $mgrMorePages, true) || $active === 'faq.php';
        ?>
        <a href="<?php echo base_url('manager/dashboard'); ?>" class="<?php echo $active === 'dashboard.php' ? 'active' : ''; ?>" title="Home" aria-label="Home"><i class="fa-solid fa-house"></i><span class="bn-label" hidden>Home</span></a>
        <a href="<?php echo base_url('manager/grounds'); ?>" class="<?php echo $active === 'grounds.php' ? 'active' : ''; ?>" title="My Courts" aria-label="My Courts"><i class="fa-solid fa-store"></i><span class="bn-label" hidden>Courts</span></a>
        <a href="<?php echo base_url('manager/bookings'); ?>" class="<?php echo $active === 'bookings.php' ? 'active' : ''; ?>" title="Bookings" aria-label="Bookings"><i class="fa-solid fa-list-check"></i><span class="bn-label" hidden>Bookings</span></a>
        <button type="button" class="bn-more <?php echo $mgrMoreActive ? 'active' : ''; ?>" id="bnMoreBtn" aria-expanded="false" aria-haspopup="true" title="More" aria-label="More"><i class="fa-solid fa-ellipsis"></i><span class="bn-label" hidden>More</span></button>
    <?php elseif ($site_user && $site_user['role'] === 'admin'): ?>
        <a href="<?php echo base_url('admin/dashboard'); ?>" class="<?php echo $active === 'dashboard.php' ? 'active' : ''; ?>" title="Home" aria-label="Home"><i class="fa-solid fa-house"></i><span class="bn-label" hidden>Home</span></a>
        <a href="<?php echo base_url('admin/users'); ?>" class="<?php echo $active === 'users.php' ? 'active' : ''; ?>" title="Users" aria-label="Users"><i class="fa-solid fa-users"></i><span class="bn-label" hidden>Users</span></a>
        <a href="<?php echo base_url('admin/grounds'); ?>" class="<?php echo $active === 'grounds.php' ? 'active' : ''; ?>" title="Courts" aria-label="Courts"><i class="fa-solid fa-store"></i><span class="bn-label" hidden>Courts</span></a>
        <a href="<?php echo base_url('admin/bookings'); ?>" class="<?php echo $active === 'bookings.php' ? 'active' : ''; ?>" title="Bookings" aria-label="Bookings"><i class="fa-solid fa-list-check"></i><span class="bn-label" hidden>Bookings</span></a>
        <button type="button" class="bn-more <?php echo $bnMoreActive ? 'active' : ''; ?>" id="bnMoreBtn" aria-expanded="false" aria-haspopup="true" title="More" aria-label="More"><i class="fa-solid fa-ellipsis"></i><span class="bn-label" hidden>More</span></button>
    <?php else: ?>
        <a href="<?php echo base_url('/'); ?>" class="<?php echo in_array($active, ['index.php', '/', ''], true) ? 'active' : ''; ?>" title="Home" aria-label="Home"><i class="fa-solid fa-house"></i><span class="bn-label" hidden>Home</span></a>
        <a href="<?php echo grounds_list_url(); ?>" class="<?php echo $activeSection === 'grounds' ? 'active' : ''; ?>" title="Courts" aria-label="Courts"><i class="fa-solid fa-layer-group"></i><span class="bn-label" hidden>Courts</span></a>
        <a href="<?php echo base_url('register/manager'); ?>" title="Become a Manager" aria-label="Become a Manager"><i class="fa-solid fa-store"></i><span class="bn-label" hidden>Join as manager</span></a>
    <?php endif; ?>
</nav>

<?php if ($site_user && ($site_user['role'] === 'manager' || $site_user['role'] === 'admin')): ?>
<div class="bn-more-overlay" id="bnMoreOverlay" hidden>
    <div class="bn-more-scrim" id="bnMoreScrim" aria-hidden="true"></div>
    <div class="bn-more-sheet" id="bnMorePanel" role="dialog" aria-modal="true" aria-label="More options" hidden>
        <div class="bn-more-handle-bar"><div class="bn-more-handle" aria-hidden="true"></div></div>
        <div class="bn-more-header">
            <h3 class="bn-more-title">More options</h3>
            <button type="button" class="bn-more-close" id="bnMoreClose" aria-label="Close menu">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <div class="bn-more-body">
            <?php if ($site_user['role'] === 'manager'): ?>
                <a href="<?php echo base_url('manager/promos'); ?>" class="bn-more-item <?php echo $active === 'promos.php' ? 'active' : ''; ?>">
                    <span class="bn-more-icon"><i class="fa-solid fa-tags"></i></span>
                    <span class="bn-more-text">
                        <strong>Promos</strong>
                        <small>Discount codes &amp; special rates</small>
                    </span>
                    <i class="fa-solid fa-chevron-right bn-more-arrow"></i>
                </a>
                <a href="<?php echo base_url('manager/subscription'); ?>" class="bn-more-item <?php echo $active === 'subscription.php' ? 'active' : ''; ?>">
                    <span class="bn-more-icon"><i class="fa-solid fa-credit-card"></i></span>
                    <span class="bn-more-text">
                        <strong>Subscription</strong>
                        <small>Plan status, renewals &amp; billing</small>
                    </span>
                    <i class="fa-solid fa-chevron-right bn-more-arrow"></i>
                </a>
                <a href="<?php echo base_url('faq'); ?>" class="bn-more-item <?php echo $active === 'faq.php' ? 'active' : ''; ?>">
                    <span class="bn-more-icon"><i class="fa-solid fa-circle-question"></i></span>
                    <span class="bn-more-text">
                        <strong>Help &amp; FAQ</strong>
                        <small>Common questions &amp; guidelines</small>
                    </span>
                    <i class="fa-solid fa-chevron-right bn-more-arrow"></i>
                </a>
            <?php elseif ($site_user['role'] === 'admin'): ?>
                <a href="<?php echo base_url('admin/promos'); ?>" class="bn-more-item <?php echo $active === 'promos.php' ? 'active' : ''; ?>">
                    <span class="bn-more-icon"><i class="fa-solid fa-tags"></i></span>
                    <span class="bn-more-text">
                        <strong>Promo Codes</strong>
                        <small>Platform-wide discounts &amp; specials</small>
                    </span>
                    <i class="fa-solid fa-chevron-right bn-more-arrow"></i>
                </a>
                <a href="<?php echo base_url('admin/settlements'); ?>" class="bn-more-item <?php echo $active === 'settlements.php' ? 'active' : ''; ?>">
                    <span class="bn-more-icon"><i class="fa-solid fa-hand-holding-dollar"></i></span>
                    <span class="bn-more-text">
                        <strong>Billing &amp; Subs</strong>
                        <small>Manager subscriptions &amp; settlements</small>
                    </span>
                    <i class="fa-solid fa-chevron-right bn-more-arrow"></i>
                </a>
                <a href="<?php echo base_url('admin/reviews'); ?>" class="bn-more-item <?php echo $active === 'reviews.php' ? 'active' : ''; ?>">
                    <span class="bn-more-icon"><i class="fa-solid fa-star"></i></span>
                    <span class="bn-more-text">
                        <strong>Reviews</strong>
                        <small>Ratings, moderation &amp; player feedback</small>
                    </span>
                    <i class="fa-solid fa-chevron-right bn-more-arrow"></i>
                </a>
                <a href="<?php echo base_url('admin/announce'); ?>" class="bn-more-item <?php echo in_array($active, ['announce.php', 'notify_policy.php'], true) ? 'active' : ''; ?>">
                    <span class="bn-more-icon"><i class="fa-solid fa-bullhorn"></i></span>
                    <span class="bn-more-text">
                        <strong>Broadcasts</strong>
                        <small>System announcements &amp; user notifications</small>
                    </span>
                    <i class="fa-solid fa-chevron-right bn-more-arrow"></i>
                </a>
                <a href="<?php echo base_url('admin/contact-messages'); ?>" class="bn-more-item <?php echo $active === 'contact_messages.php' ? 'active' : ''; ?>">
                    <span class="bn-more-icon"><i class="fa-solid fa-inbox"></i></span>
                    <span class="bn-more-text">
                        <strong>Messages</strong>
                        <small>Inquiries submitted via contact page</small>
                    </span>
                    <i class="fa-solid fa-chevron-right bn-more-arrow"></i>
                </a>
                <a href="<?php echo base_url('admin/pages'); ?>" class="bn-more-item <?php echo $active === 'pages.php' ? 'active' : ''; ?>">
                    <span class="bn-more-icon"><i class="fa-solid fa-file-pen"></i></span>
                    <span class="bn-more-text">
                        <strong>Legal Pages</strong>
                        <small>Terms of service, privacy &amp; policies</small>
                    </span>
                    <i class="fa-solid fa-chevron-right bn-more-arrow"></i>
                </a>
                <a href="<?php echo base_url('faq'); ?>" class="bn-more-item <?php echo $active === 'faq.php' ? 'active' : ''; ?>">
                    <span class="bn-more-icon"><i class="fa-solid fa-circle-question"></i></span>
                    <span class="bn-more-text">
                        <strong>Help &amp; FAQ</strong>
                        <small>Frequently asked questions &amp; answers</small>
                    </span>
                    <i class="fa-solid fa-chevron-right bn-more-arrow"></i>
                </a>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<div id="ariaLiveRegion" class="sr-only" aria-live="polite" aria-atomic="true"></div>
<main class="container page" id="mainContent" tabindex="-1">

<?php if ($flash): ?>
    <?php
        $type = $flash['type'];
        $isSuccess = $type === 'success';
        $isError = $type === 'error' || $type === 'warning';
        $cardType = $isSuccess ? 'msg-success' : 'msg-error';
        $icon = $isSuccess ? 'fa-check' : 'fa-xmark';
        $title = $isSuccess ? 'Success' : 'Error';
        $btnClass = $isSuccess ? 'msg-btn-success' : 'msg-btn-error';
        $btnLabel = $isSuccess ? 'Continue' : 'Try again';
        $toastRole = $isSuccess ? 'status' : 'alert';
        $detail = $flash['detail'] ?? null;
        $rawHowUrl = is_array($detail) && !empty($detail['how_url']) ? (string)$detail['how_url'] : '';
        $backUrl = '';
        if ($rawHowUrl !== '') {
            if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $rawHowUrl) || strpos($rawHowUrl, '//') === 0) {
                $backUrl = '';
            } else {
                $backUrl = (strpos($rawHowUrl, '/') === 0) ? $rawHowUrl : base_url($rawHowUrl);
            }
        }
    ?>
    <?php if ($type === 'success' || $type === 'info' || $type === 'warning'): ?>
        <?php
            $toastVariant = $type === 'success' ? 'success' : ($type === 'warning' ? 'warning' : 'info');
            $toastIcon = $type === 'success' ? 'fa-circle-check' : ($type === 'warning' ? 'fa-triangle-exclamation' : 'fa-circle-info');
            $toastRole = $type === 'warning' ? 'alert' : 'status';
            $toastTitle = is_array($detail) && !empty($detail['title']) ? (string)$detail['title'] : '';
        ?>
        <div class="top-flash-wrap toast-wrap" data-pos="top-right">
            <div class="toast toast-<?php echo $toastVariant; ?>" role="<?php echo $toastRole; ?>" aria-live="<?php echo $toastRole === 'alert' ? 'assertive' : 'polite'; ?>">
                <div class="toast-icon"><i class="fa-solid <?php echo $toastIcon; ?>" aria-hidden="true"></i></div>
                <div class="toast-content">
                    <?php if ($toastTitle !== ''): ?>
                        <div class="toast-title"><?php echo e($toastTitle); ?></div>
                    <?php endif; ?>
                    <div class="toast-msg"><span><?php echo e($flash['message']); ?></span></div>
                </div>
                <button type="button" class="toast-close" aria-label="Dismiss"><i class="fa-solid fa-xmark"></i></button>
                <div class="toast-progress" aria-hidden="true"></div>
            </div>
        </div>
    <?php else: ?>
        <div class="top-flash-wrap toast-wrap" data-pos="top-right">
            <div class="toast toast-error" role="alert" aria-live="assertive">
                <div class="toast-icon"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i></div>
                <div class="toast-content">
                    <?php if (is_array($detail) && !empty($detail['title'])): ?>
                        <div class="toast-title"><?php echo e($detail['title']); ?></div>
                    <?php endif; ?>
                    <div class="toast-msg">
                        <span><?php echo e($flash['message']); ?></span>
                        <?php if (is_array($detail) && !empty($detail['why'])): ?>
                            <span class="toast-why"><?php echo e($detail['why']); ?></span>
                        <?php endif; ?>
                        <?php if (is_array($detail) && !empty($detail['how'])): ?>
                            <span class="toast-how"><?php echo e($detail['how']); ?></span>
                        <?php endif; ?>
                        <?php if ($backUrl !== ''): ?>
                        <?php
                            $toastBtnLabel = 'Go back';
                            if (is_array($detail) && !empty($detail['action_label'])) {
                                $toastBtnLabel = (string)$detail['action_label'];
                            } elseif (!empty($detail['how'])) {
                                $toastBtnLabel = 'Try again';
                            }
                        ?>
                        <a href="<?php echo e($backUrl); ?>" class="toast-fix"><i class="fa-solid fa-arrow-left-long"></i> <?php echo e($toastBtnLabel); ?></a>
                        <?php endif; ?>
                    </div>
                </div>
                <button type="button" class="toast-close" aria-label="Dismiss"><i class="fa-solid fa-xmark"></i></button>
                <div class="toast-progress" aria-hidden="true"></div>
            </div>
        </div>
    <?php endif; ?>
<?php endif; ?>

<?php if ($pageBack): ?>
<a href="<?php echo e($pageBackUrl); ?>" class="page-back-arrow page-back-main" data-back aria-label="Go back"><i class="fa-solid fa-arrow-left"></i></a>
<?php endif; ?>






