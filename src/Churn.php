<?php
declare(strict_types=1);

namespace CustomerChurnReport;

/**
 * Churn maths from the OneGTMLab glossary page
 * https://www.onegtmlab.dev/glossary/churn-rate (read 28 Nov 2026).
 *
 * The page says: churn rate is the share of customers, or of recurring revenue, lost over a period.
 * Customer churn counts lost accounts and revenue churn counts lost recurring revenue; the two can
 * differ when large and small customers leave at different rates. A common formula divides the
 * customers lost during a period by the customers at its start. Teams look at churn by segment,
 * cohort and reason.
 */
final class Churn
{
    /** @return array<int,array<string,string>> rows with customer_id, segment, start_date, cancel_date, cancel_reason, mrr */
    public static function parseCsv(string $csv): array
    {
        $lines = preg_split('/\r\n|\n|\r/', trim($csv));
        if ($lines === false || count($lines) < 1 || $lines[0] === '') {
            throw new \InvalidArgumentException('empty CSV');
        }
        $header = array_map('trim', str_getcsv(array_shift($lines), ',', '"', ''));
        foreach (['customer_id', 'segment', 'start_date', 'cancel_date', 'cancel_reason', 'mrr'] as $need) {
            if (!in_array($need, $header, true)) {
                throw new \InvalidArgumentException("missing column: $need");
            }
        }
        $rows = [];
        foreach ($lines as $n => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line, ',', '"', '');
            if (count($cells) !== count($header)) {
                throw new \InvalidArgumentException('row ' . ($n + 2) . ' has ' . count($cells) . ' cells, expected ' . count($header));
            }
            $row = array_combine($header, array_map('trim', $cells));
            if (!is_numeric($row['mrr']) || (float)$row['mrr'] < 0) {
                throw new \InvalidArgumentException('row ' . ($n + 2) . ': mrr must be a non-negative number');
            }
            foreach (['start_date', 'cancel_date'] as $d) {
                if ($row[$d] !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $row[$d])) {
                    throw new \InvalidArgumentException('row ' . ($n + 2) . ": $d must be YYYY-MM-DD");
                }
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /** Active at the start of the period: started before it and not cancelled before it. */
    public static function activeAtStart(array $row, string $from): bool
    {
        return $row['start_date'] < $from && ($row['cancel_date'] === '' || $row['cancel_date'] >= $from);
    }

    /** Lost in the period: was active at the start and cancelled on or before the end. */
    public static function lostInPeriod(array $row, string $from, string $to): bool
    {
        return self::activeAtStart($row, $from) && $row['cancel_date'] !== '' && $row['cancel_date'] <= $to;
    }

    /** @return array{start_customers:int,lost_customers:int,start_mrr:float,lost_mrr:float,customer_churn:?float,revenue_churn:?float} */
    public static function summary(array $rows, string $from, string $to): array
    {
        $sc = $lc = 0;
        $sm = $lm = 0.0;
        foreach ($rows as $r) {
            if (!self::activeAtStart($r, $from)) {
                continue;
            }
            $sc++;
            $sm += (float)$r['mrr'];
            if (self::lostInPeriod($r, $from, $to)) {
                $lc++;
                $lm += (float)$r['mrr'];
            }
        }
        return [
            'start_customers' => $sc,
            'lost_customers' => $lc,
            'start_mrr' => $sm,
            'lost_mrr' => $lm,
            'customer_churn' => $sc > 0 ? $lc / $sc : null,
            'revenue_churn' => $sm > 0 ? $lm / $sm : null,
        ];
    }

    /** Churn split by one column: segment, cancel_reason, or cohort (start quarter). */
    public static function breakdown(array $rows, string $from, string $to, string $by): array
    {
        $groups = [];
        foreach ($rows as $r) {
            if (!self::activeAtStart($r, $from)) {
                continue;
            }
            $key = match ($by) {
                'segment' => $r['segment'] === '' ? '(none)' : $r['segment'],
                'cohort' => self::cohort($r['start_date']),
                'reason' => !self::lostInPeriod($r, $from, $to) ? null : ($r['cancel_reason'] === '' ? '(no reason recorded)' : $r['cancel_reason']),
                default => throw new \InvalidArgumentException("unknown breakdown: $by"),
            };
            if ($key === null) {
                continue;
            }
            $groups[$key][] = $r;
        }
        ksort($groups);
        $out = [];
        foreach ($groups as $key => $g) {
            if ($by === 'reason') {
                $out[$key] = ['lost_customers' => count($g), 'lost_mrr' => array_sum(array_map(fn ($r) => (float)$r['mrr'], $g))];
            } else {
                $out[$key] = self::summary($g, $from, $to);
            }
        }
        return $out;
    }

    public static function cohort(string $date): string
    {
        $y = substr($date, 0, 4);
        $q = intdiv((int)substr($date, 5, 2) - 1, 3) + 1;
        return "$y-Q$q";
    }

    /** Says in words when customer churn and revenue churn point different ways, as the page describes. */
    public static function verdict(array $s): string
    {
        if ($s['customer_churn'] === null || $s['revenue_churn'] === null) {
            return 'No customers active at the start of the period, so churn is not defined.';
        }
        $c = $s['customer_churn'];
        $r = $s['revenue_churn'];
        if (abs($c - $r) < 0.005) {
            return 'Customer churn and revenue churn are within half a point of each other.';
        }
        return $r < $c
            ? 'Revenue churn is lower than customer churn: the customers who left were smaller than the average customer.'
            : 'Revenue churn is higher than customer churn: the customers who left were larger than the average customer.';
    }

    public static function pct(?float $v): string
    {
        return $v === null ? 'n/a' : number_format($v * 100, 1) . '%';
    }
}
