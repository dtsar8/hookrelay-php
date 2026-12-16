<?php
declare(strict_types=1);

namespace App;

/** Prometheus text exposition, computed from a DB snapshot at scrape time. */
final class Metrics
{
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

        $lines[] = '# HELP webhook_delivery_duration_seconds Delivery latency (sum/count; buckets are a TODO)';
        $lines[] = '# TYPE webhook_delivery_duration_seconds summary';
        $lines[] = 'webhook_delivery_duration_seconds_sum ' . round($s['latency_sum_ms'] / 1000, 6);
        $lines[] = 'webhook_delivery_duration_seconds_count ' . $s['latency_count'];

        return implode("\n", $lines) . "\n";
    }
}
