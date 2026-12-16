<?php
declare(strict_types=1);

namespace App;

/** Prometheus text exposition, computed from a DB snapshot at scrape time. */
final class Metrics
{
    /** Histogram upper bounds in seconds (classic Prometheus default buckets). */
    public const BUCKET_SECONDS = [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1.0, 2.5, 5.0, 10.0];
    public static function render(array $s): string
    {
        $lines = [];
        $lines[] = '# HELP webhook_events_total Total events ingested';
        $lines[] = '# TYPE webhook_events_total counter';
        $lines[] = 'webhook_events_total ' . $s['events_total'];

        $lines[] = '# HELP webhook_attempts_total Delivery attempts by status';
        $lines[] = '# TYPE webhook_attempts_total counter';
        foreach (['pending', 'in_flight', 'retry_scheduled', 'delivered', 'failed'] as $status) {
            $lines[] = sprintf('webhook_attempts_total{status="%s"} %d', $status, $s['attempts_by_status'][$status] ?? 0);
        }

        $lines[] = '# HELP webhook_deliveries_total Successful deliveries (2xx)';
        $lines[] = '# TYPE webhook_deliveries_total counter';
        $lines[] = 'webhook_deliveries_total{result="success"} ' . $s['delivered_total'];
        $lines[] = 'webhook_deliveries_total{result="failed"} ' . $s['failed_total'];

        $lines[] = '# HELP webhook_pending_deliveries Attempts waiting to be delivered';
        $lines[] = '# TYPE webhook_pending_deliveries gauge';
        $lines[] = 'webhook_pending_deliveries ' . $s['pending_gauge'];

        $lines[] = '# HELP webhook_dlq_total Entries waiting in the dead-letter queue';
        $lines[] = '# TYPE webhook_dlq_total gauge';
        $lines[] = 'webhook_dlq_total ' . $s['dlq_pending'];
        $lines[] = '# HELP webhook_dlq_entries_total All DLQ entries ever created';
        $lines[] = '# TYPE webhook_dlq_entries_total counter';
        $lines[] = 'webhook_dlq_entries_total ' . $s['dlq_total'];

        $lines[] = '# HELP webhook_endpoints_active Active endpoints';
        $lines[] = '# TYPE webhook_endpoints_active gauge';
        $lines[] = 'webhook_endpoints_active ' . $s['endpoints_active'];

        $lines[] = '# HELP webhook_delivery_duration_seconds Delivery latency histogram';
        $lines[] = '# TYPE webhook_delivery_duration_seconds histogram';
        $bucketCounts = $s['latency_bucket_counts'] ?? [];
        foreach (self::BUCKET_SECONDS as $i => $bound) {
            $le = rtrim(rtrim(number_format($bound, 3, '.', ''), '0'), '.');
            $lines[] = sprintf('webhook_delivery_duration_seconds_bucket{le="%s"} %d', $le, $bucketCounts[$i] ?? 0);
        }
        $lines[] = sprintf('webhook_delivery_duration_seconds_bucket{le="+Inf"} %d', $s['latency_count']);
        $lines[] = 'webhook_delivery_duration_seconds_sum ' . round($s['latency_sum_ms'] / 1000, 6);
        $lines[] = 'webhook_delivery_duration_seconds_count ' . $s['latency_count'];

        return implode("\n", $lines) . "\n";
    }
}
