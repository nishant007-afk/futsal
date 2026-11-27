<?php
$code = isset($code) ? (int)$code : 404;
$title = isset($title) ? $title : 'Page not found';
$message = isset($message) ? $message : 'The page you were looking for could not be found.';
$cta_label = isset($cta_label) ? $cta_label : 'Back to home';
$cta_url = isset($cta_url) ? (preg_match('#^(https?://|/)#', $cta_url) ? $cta_url : base_url($cta_url)) : base_url('/');
?>
<?php if ($code === 404): ?>
<section class="err404">
    <div class="err404-inner">
        <div class="err404-art" aria-hidden="true">
            <span class="err404-code">404</span>
            <span class="err404-ball"><i class="fa-solid fa-futbol"></i></span>
            <span class="err404-spot err404-spot-a"></span>
            <span class="err404-spot err404-spot-b"></span>
        </div>

        <div class="err404-copy">
            <p class="err404-kicker"><i class="fa-solid fa-flag" aria-hidden="true"></i> Off the pitch</p>
            <h1><?php echo e($title === 'Page not found' || $title === 'Page Not Found' ? 'This page went out of play' : $title); ?></h1>
            <p class="err404-sub"><?php echo e($message); ?> The link may be broken, the court may have moved, or the page was never here. Let&rsquo;s get you back in the game.</p>

            <form class="err404-search" method="get" action="<?php echo e(base_url('courts')); ?>" role="search">
                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                <input type="search" name="q" placeholder="Search courts or areas" aria-label="Search courts or areas" autocomplete="off">
                <button type="submit" class="btn btn-primary btn-sm">Search</button>
            </form>

            <div class="err404-actions">
                <a href="<?php echo e(base_url('/')); ?>" class="btn btn-primary">
                    <i class="fa-solid fa-house" aria-hidden="true"></i> Back to home
                </a>
                <a href="<?php echo e(base_url('courts')); ?>" class="btn btn-outline">
                    <i class="fa-solid fa-layer-group" aria-hidden="true"></i> Browse courts
                </a>
            </div>

            <nav class="err404-links" aria-label="Helpful links">
                <a href="<?php echo e(base_url('faq')); ?>">FAQ</a>
                <a href="<?php echo e(base_url('my-bookings')); ?>">My bookings</a>
                <a href="<?php echo e(base_url('contact')); ?>">Contact us</a>
            </nav>
        </div>
    </div>
</section>
<?php else: ?>
<div class="container error-page">
    <div class="empty reveal">
        <span class="big error-icon">
            <i class="fa-solid fa-<?php echo $code === 403 ? 'lock' : ($code >= 500 ? 'triangle-exclamation' : 'futbol'); ?>"></i>
        </span>
        <h1><?php echo e($title); ?></h1>
        <p><?php echo e($message); ?></p>
        <a href="<?php echo e($cta_url); ?>" class="btn btn-outline btn-lg">
            <i class="fa-solid fa-arrow-left"></i> <?php echo e($cta_label); ?>
        </a>
    </div>
</div>
<?php endif; ?>
