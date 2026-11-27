<?php
declare(strict_types=1);

require __DIR__ . '/../src/Churn.php';

use CustomerChurnReport\Churn;

$failed = 0;
function check(string $name, bool $ok): void
{
    global $failed;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    if (!$ok) {
        $failed++;
    }
}
function throws(callable $f): bool
{
    try {
        $f();
    } catch (InvalidArgumentException $e) {
        return true;
    }
    return false;
}

$header = "customer_id,segment,start_date,cancel_date,cancel_reason,mrr\n";

// The glossary page's own example: 400 customers at the start, 20 cancel, a 5 percent customer churn rate.
$lines = '';
for ($i = 1; $i <= 400; $i++) {
    $cancel = $i <= 20 ? '2026-02-10' : '';
    $mrr = $i <= 20 ? 10 : 100; // the leavers are small accounts
    $lines .= "C$i,small,2025-05-01,$cancel,,$mrr\n";
}
$rows = Churn::parseCsv($header . $lines);
$s = Churn::summary($rows, '2026-01-01', '2026-03-31');
check('400 start, 20 lost is 5 percent customer churn', $s['start_customers'] === 400 && $s['lost_customers'] === 20 && abs($s['customer_churn'] - 0.05) < 1e-9);
check('revenue churn is lower when small accounts leave', $s['revenue_churn'] < $s['customer_churn']);
check('verdict says leavers were smaller', str_contains(Churn::verdict($s), 'smaller'));

// New customers in the period are not in the denominator.
$rows2 = Churn::parseCsv($header . "A,s,2025-01-01,,,100\nB,s,2026-02-01,,,100\nC,s,2026-02-05,2026-02-20,,100\n");
$s2 = Churn::summary($rows2, '2026-01-01', '2026-03-31');
check('customers who start inside the period are excluded from the start count', $s2['start_customers'] === 1 && $s2['lost_customers'] === 0);

// Cancelled before the period: not active at the start.
$rows3 = Churn::parseCsv($header . "A,s,2024-01-01,2025-06-01,,100\nB,s,2024-01-01,2026-01-01,,100\n");
check('cancelled before the start is not counted, cancelled on the first day is', Churn::summary($rows3, '2026-01-01', '2026-03-31')['start_customers'] === 1);

// Cancelled after the period end: still a customer.
$rows4 = Churn::parseCsv($header . "A,s,2024-01-01,2026-04-02,,100\n");
check('cancel after the period end is not lost', Churn::summary($rows4, '2026-01-01', '2026-03-31')['lost_customers'] === 0);

// Large customers leaving: revenue churn above customer churn.
$rows5 = Churn::parseCsv($header . "A,large,2024-01-01,2026-02-01,,5000\nB,small,2024-01-01,,,100\nC,small,2024-01-01,,,100\nD,small,2024-01-01,,,100\n");
$s5 = Churn::summary($rows5, '2026-01-01', '2026-03-31');
check('revenue churn above customer churn when a large account leaves', $s5['revenue_churn'] > $s5['customer_churn'] && str_contains(Churn::verdict($s5), 'larger'));

// Empty start: churn is undefined, not zero.
$s6 = Churn::summary([], '2026-01-01', '2026-03-31');
check('no customers at start gives null churn, not zero', $s6['customer_churn'] === null && str_contains(Churn::verdict($s6), 'not defined'));

// Breakdowns.
$bySeg = Churn::breakdown($rows5, '2026-01-01', '2026-03-31', 'segment');
check('breakdown by segment', $bySeg['large']['lost_customers'] === 1 && $bySeg['small']['lost_customers'] === 0);
$rows7 = Churn::parseCsv($header . "A,s,2024-01-01,2026-02-01,price,100\nB,s,2024-01-01,2026-02-02,price,50\nC,s,2024-01-01,2026-02-03,,70\n");
$byR = Churn::breakdown($rows7, '2026-01-01', '2026-03-31', 'reason');
check('breakdown by reason sums lost revenue', $byR['price']['lost_customers'] === 2 && $byR['price']['lost_mrr'] === 150.0 && isset($byR['(no reason recorded)']));
check('cohort is the start quarter', Churn::cohort('2025-05-17') === '2025-Q2' && Churn::cohort('2025-12-01') === '2025-Q4' && Churn::cohort('2025-01-01') === '2025-Q1');
check('unknown breakdown rejected', throws(fn () => Churn::breakdown($rows7, '2026-01-01', '2026-03-31', 'colour')));

// CSV validation.
check('missing column rejected', throws(fn () => Churn::parseCsv("customer_id,mrr\nA,5\n")));
check('bad date rejected', throws(fn () => Churn::parseCsv($header . "A,s,01/02/2025,,,5\n")));
check('negative mrr rejected', throws(fn () => Churn::parseCsv($header . "A,s,2025-01-02,,,-5\n")));
check('short row rejected', throws(fn () => Churn::parseCsv($header . "A,s,2025-01-02\n")));
check('pct formatting', Churn::pct(0.05) === '5.0%' && Churn::pct(null) === 'n/a');

echo $failed === 0 ? "all passed\n" : "$failed failed\n";
exit($failed === 0 ? 0 : 1);
