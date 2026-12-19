<?php
require_once __DIR__ . '/../includes/lib/refunds.php';
require_once __DIR__ . '/../includes/lib/format_promo_slots.php';

$cases = [
    ['pending', 'approved', true],
    ['pending', 'paid', true],
    ['pending', 'rejected', true],
    ['approved', 'paid', true],
    ['approved', 'rejected', true],
    ['pending', 'pending', false],
    ['approved', 'approved', false],
    ['approved', 'pending', false],
    ['paid', 'rejected', false],
    ['rejected', 'approved', false],
    ['unknown', 'paid', false],
];

if (!function_exists('refund_status_transition_allowed')) {
    fwrite(STDERR, "FAIL: refund_status_transition_allowed is not defined.\n");
    exit(1);
}

foreach ($cases as [$current, $next, $expected]) {
    $actual = refund_status_transition_allowed($current, $next);
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL: $current -> $next returned " . var_export($actual, true) . "\n");
        exit(1);
    }
}

class RefundTransactionTestConnection
{
    public array $events = [];
    public bool $failPrepare = false;

    public function begin_transaction(): bool
    {
        $this->events[] = 'begin';
        return true;
    }

    public function rollback(): bool
    {
        $this->events[] = 'rollback';
        return true;
    }

    public function commit(): bool
    {
        $this->events[] = 'commit';
        return true;
    }

    public function prepare(string $query): bool
    {
        $this->events[] = 'prepare';
        return !$this->failPrepare;
    }
}

$testConnection = new RefundTransactionTestConnection();
$GLOBALS['conn'] = $testConnection;
$failed = run_refund_transaction(static fn(): bool => false);
if ($failed || $testConnection->events !== ['begin', 'rollback']) {
    fwrite(STDERR, "FAIL: a failed cancellation must roll back.\n");
    exit(1);
}

$testConnection->events = [];
$committed = run_refund_transaction(static fn(): bool => true);
if (!$committed || $testConnection->events !== ['begin', 'commit']) {
    fwrite(STDERR, "FAIL: a successful cancellation must commit.\n");
    exit(1);
}

$testConnection->events = [];
$testConnection->failPrepare = true;
$refundFailed = cancel_booking_with_refund(42, 10.00, 'test', static fn(): bool => true);
if ($refundFailed || $testConnection->events !== ['begin', 'prepare', 'rollback']) {
    fwrite(STDERR, "FAIL: a failed refund insert must roll back cancellation.\n");
    exit(1);
}

class RefundPromoStmt
{
    public function bind_param(...$args): bool { return true; }
    public function execute(): bool { return true; }
    public function close(): bool { return true; }
}

class RefundPromoConnection
{
    public bool $failPrepare = false;

    public function prepare(string $query): RefundPromoStmt|false
    {
        return $this->failPrepare ? false : new RefundPromoStmt();
    }
}

$promoConnection = new RefundPromoConnection();
$GLOBALS['conn'] = $promoConnection;
if (decrement_promo_usage(1) !== true) {
    fwrite(STDERR, "FAIL: decrement_promo_usage must return true when the statement runs.\n");
    exit(1);
}

$promoConnection->failPrepare = true;
if (decrement_promo_usage(1) !== false) {
    fwrite(STDERR, "FAIL: decrement_promo_usage must return false when prepare fails.\n");
    exit(1);
}

fwrite(STDOUT, count($cases) . " refund transition cases, 3 transaction cases and 2 promo give-back cases passed.\n");