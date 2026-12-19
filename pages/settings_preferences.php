<?php
require_once __DIR__ . '/../config/db.php';

require_login();

$user = current_user();
$currentPage = 'appearance';

$page_title = 'Preferences';
require __DIR__ . '/../includes/header.php';
?>

<div class="stg-layout">
    <?php settings_sidebar('appearance'); ?>

    <div class="stg-main">
        <div class="stg-main-head bd-title-row">
            <a href="<?php echo base_url('profile'); ?>" class="page-back-arrow stg-mob-back" aria-label="Back to profile"><i class="fa-solid fa-arrow-left"></i></a>
            <h1 class="page-title">Appearance</h1>
        </div>
        <div class="stg-content-card">
            <div class="stg-content-section">
                <h3>Theme</h3>
                <div class="theme-options" id="themeOptions" role="radiogroup" aria-label="Colour theme">
                    <button type="button" class="theme-option" data-theme="system" role="radio" aria-checked="false">
                        <i class="fa-solid fa-circle-half-stroke"></i>
                        <span>System</span>
                    </button>
                    <button type="button" class="theme-option" data-theme="light" role="radio" aria-checked="false">
                        <i class="fa-solid fa-sun"></i>
                        <span>Light</span>
                    </button>
                    <button type="button" class="theme-option" data-theme="dark" role="radio" aria-checked="false">
                        <i class="fa-solid fa-moon"></i>
                        <span>Dark</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
<script>
(function () {
    var THEME_KEY = 'goalspace-theme';
    function systemPrefersDark() {
        return window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
    }
    function savedTheme() {
        try { return localStorage.getItem(THEME_KEY); } catch (e) { return null; }
    }
    function activeTheme() {
        var s = savedTheme();
        if (s === 'dark') { return 'dark'; }
        if (s === 'light') { return 'light'; }
        return systemPrefersDark() ? 'dark' : 'light';
    }
    var themeOptions = document.getElementById('themeOptions');
    if (themeOptions) {
        function syncThemeOptions() {
            var s = savedTheme() || 'system';
            Array.prototype.forEach.call(themeOptions.querySelectorAll('.theme-option'), function (opt) {
                var isActive = opt.getAttribute('data-theme') === s;
                opt.classList.toggle('active', isActive);
                opt.setAttribute('aria-checked', isActive ? 'true' : 'false');
            });
            var theme = activeTheme();
            if (typeof window.applyTheme === 'function') {
                window.applyTheme(theme);
            } else {
                document.documentElement.setAttribute('data-theme', theme);
                var themeToggle = document.getElementById('themeToggle');
                var themeIcon = document.getElementById('themeIcon');
                if (themeToggle) { themeToggle.setAttribute('aria-pressed', theme === 'dark' ? 'true' : 'false'); }
                if (themeIcon) { themeIcon.className = 'fa-solid ' + (theme === 'dark' ? 'fa-sun' : 'fa-moon'); }
            }
        }
        themeOptions.addEventListener('click', function (e) {
            var opt = e.target.closest('.theme-option');
            if (!opt) { return; }
            var selected = opt.getAttribute('data-theme');
            try { localStorage.setItem(THEME_KEY, selected); } catch (err) {}
            syncThemeOptions();
        });
        syncThemeOptions();
    }
})();
</script>
