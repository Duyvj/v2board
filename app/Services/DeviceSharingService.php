<?php

namespace App\Services;

use App\Models\UserDevice;
use Illuminate\Support\Facades\Cache;

/**
 * Observe UniProxy reports off the VPN data path. A device row identifies a
 * single enrolment/UUID. Never use an account ID as a substitute for it.
 */
class DeviceSharingService
{
    private const SNAPSHOT = 'noi:sharing:v1:node:';
    private const STREAKS = 'noi:sharing:v1:streaks';
    private const SUMMARY = 'noi:sharing:v1:summary';
    private const MIN_SECONDS = 120;
    private const MIN_SAMPLES = 3;
    private const HISTORY_SECONDS = 86400;
    private const MAX_ALERTS = 500;
    private const MAX_SOURCES = 32;
    private const PER_PAGE = 10;

    private function freshness(): int
    {
        // Allow a little jitter but expire a node before two missed pushes.
        $interval = (int) config('v2board.server_push_interval', 60);
        return max(90, min(3600, (int) ceil($interval * 1.6)));
    }

    /** One cache write per node push, with no new queries for individual devices. */
    public function capture(string $node, array $devices): void
    {
        $key = config('app.key');
        $sources = [];
        foreach ($devices as $id => $values) {
            $unique = [];
            foreach ($values as $value) {
                $ip = $this->address($value);
                if ($ip === null) continue;
                // Stable only within this enrolment. Don't copy the raw IP, HWID
                // or UUID into monitoring data, even for the short-lived snapshot.
                $family = strlen($ip) === 4 ? 'v4' : 'v6';
                $hash = substr(hash_hmac('sha256', $id . ':' . $ip, $key), 0, 24);
                $unique[$family . $hash] = true;
                if (count($unique) >= self::MAX_SOURCES) break;
            }
            if ($unique) $sources[$id] = array_keys($unique);
        }
        Cache::put(self::SNAPSHOT . $node, [
            'at' => now()->timestamp, 'sources' => $sources,
        ], $this->freshness());
    }

    private function address(string $value): ?string
    {
        // UniProxy variants may append "_node", or include a TCP source port.
        $value = trim(explode('_', $value, 2)[0]);
        if ($value === '' || strlen($value) > 64 || str_contains($value, "\0")) return null;
        if (preg_match('/^\[([a-f0-9:.]+)\](?::\d{1,5})?$/iD', $value, $match)
            || preg_match('/^([0-9.]+):\d{1,5}$/D', $value, $match)) {
            $value = $match[1];
        }
        if (!filter_var($value, FILTER_VALIDATE_IP)) return null;
        $ip = inet_pton($value);
        if ($ip === false) return null;
        if (strlen($ip) === 16 && str_starts_with($ip, str_repeat("\0", 10) . "\xff\xff")) {
            $ip = substr($ip, 12);
        }
        if ($ip === str_repeat("\0", strlen($ip))) return null;
        return $ip;
    }

    /** Run once per minute, independently of user and node requests. */
    public function scan(): int
    {
        $now = now()->timestamp;
        $fresh = $this->freshness();
        $nodes = [];
        $observed = [];
        foreach ((new ServerService())->reportingNodes() as $node) {
            $report = Cache::get(self::SNAPSHOT . $node);
            if (!$report || $now - $report['at'] >= $fresh) continue;
            $nodes[$node] = $report['at'];
            foreach ($report['sources'] as $id => $ips) {
                foreach ($ips as $ip) {
                    // The same source on several nodes counts once, using its
                    // most recent report time, never the time the cron ran.
                    $other = $observed[$id][$ip] ?? null;
                    if ($other === null && count($observed[$id] ?? []) >= self::MAX_SOURCES) continue;
                    if ($other === null || $nodes[$other] < $report['at']) $observed[$id][$ip] = $node;
                }
            }
            unset($report);
        }

        $old = Cache::get(self::STREAKS, []);
        $next = [];
        $active = [];
        foreach ($observed as $id => $ips) {
            if (count($ips) < 2) continue;
            foreach ($ips as $ip => $node) {
                $at = $nodes[$node];
                $prev = $old[$id][$ip] ?? null;
                if (!$prev || $at - $prev['last'] > $fresh || $at < $prev['last']) {
                    $entry = ['first' => $at, 'last' => $at, 'samples' => 1];
                } else {
                    $entry = $prev;
                    if ($at > $entry['last']) {
                        $entry['last'] = $at;
                        $entry['samples']++;
                    }
                }
                $next[$id][$ip] = $entry;
            }
            $alert = $this->overlap($next[$id], $ips);
            if ($alert) $active[$id] = $alert + ['active' => true];
        }
        Cache::put(self::STREAKS, $next, $fresh + 60);

        $previous = Cache::get(self::SUMMARY, []);
        $alerts = $active;
        foreach ($previous['alerts'] ?? [] as $id => $alert) {
            if (isset($alerts[$id]) || $now - $alert['last_seen_at'] >= self::HISTORY_SECONDS) continue;
            $alert['active'] = false;
            $alerts[$id] = $alert;
        }
        uasort($alerts, static fn($a, $b) =>
            ($b['active'] <=> $a['active']) ?: ($b['last_seen_at'] <=> $a['last_seen_at']));
        Cache::put(self::SUMMARY, [
            'scanned_at' => $now,
            'last_report_at' => $nodes ? max($nodes) : ($previous['last_report_at'] ?? null),
            'reporting_nodes' => count($nodes),
            'observed_devices' => count($observed),
            'alerts' => array_slice($alerts, 0, self::MAX_ALERTS, true),
        ], self::HISTORY_SECONDS);
        return count($active);
    }

    /**
     * Each address must independently recur. One old Wi-Fi report alongside
     * a stream of new mobile reports must never mature into an alert.
     */
    private function overlap(array $entries, array $ips): ?array
    {
        $stable = array_filter($entries, static fn($e) =>
            $e['samples'] >= self::MIN_SAMPLES && $e['last'] - $e['first'] >= self::MIN_SECONDS);
        if (count($stable) < 2) return null;
        // Find the largest group spanning one common interval, including IPs
        // which joined later. Break ties in favour of the most recent interval.
        $ends = array_unique(array_column($stable, 'last'));
        rsort($ends, SORT_NUMERIC);
        $best = [];
        foreach ($ends as $end) {
            $group = array_filter($stable, static fn($e) =>
                $e['first'] <= $end - self::MIN_SECONDS && $e['last'] >= $end);
            if (count($group) <= count($best)) continue;
            $best = $group;
            $until = $end;
            if (count($best) === count($stable)) break;
        }
        if (count($best) < 2) return null;
        $nodes = [];
        $families = [];
        foreach ($best as $hash => $range) {
            $nodes[$ips[$hash]] = true;
            $families[substr($hash, 0, 2)] = true;
        }
        return [
            'since' => max(array_column($best, 'first')), 'last_seen_at' => $until,
            'ip_count' => count($best), 'nodes' => array_keys($nodes),
            'mixed_family' => count($families) > 1,
        ];
    }

    /**
     * Resolve only current device bindings. Removal/re-enrolment invalidates
     * the previous alert immediately, even before the next scheduled scan.
     */
    public function overview(int $page): array
    {
        $now = now()->timestamp;
        $summary = Cache::get(self::SUMMARY, []);
        $scanned = $summary['scanned_at'] ?? null;
        $isRunning = $scanned && $now - $scanned < 150;
        $fresh = $this->freshness();
        $alerts = array_filter($summary['alerts'] ?? [], static fn($alert) =>
            $now - $alert['last_seen_at'] < self::HISTORY_SECONDS);
        $rows = [];
        $activeCount = 0;
        if ($alerts) {
            $devices = UserDevice::join('v2_user as u', 'u.id', '=', 'v2_user_device.user_id')
                ->whereNotNull('v2_user_device.slot')->whereNotNull('v2_user_device.uuid')
                ->whereIntegerInRaw('v2_user_device.id', array_keys($alerts))
                ->get(['v2_user_device.id', 'v2_user_device.name', 'v2_user_device.slot',
                    'v2_user_device.user_id', 'u.email'])->keyBy('id');
            foreach ($alerts as $id => $alert) {
                $device = $devices->get($id);
                if (!$device) continue;
                $alert['active'] = $alert['active'] && $isRunning && $now - $alert['last_seen_at'] < $fresh;
                if ($alert['active']) $activeCount++;
                $rows[] = $alert + $device->only(['id', 'name', 'slot', 'user_id', 'email']);
            }
        }
        $pages = max(1, (int) ceil(count($rows) / self::PER_PAGE));
        $page = max(1, min($page, $pages));
        $lastReport = $summary['last_report_at'] ?? null;
        $freshReports = $isRunning && $lastReport && $now - $lastReport < $fresh;
        return [
            'data' => array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE),
            'total' => count($rows), 'active_count' => $activeCount,
            'page' => $page, 'pages' => $pages,
            'scanned_at' => $scanned, 'last_report_at' => $lastReport,
            'running' => (bool) $isRunning,
            'reporting_nodes' => $freshReports ? $summary['reporting_nodes'] : 0,
            'observed_devices' => $freshReports ? ($summary['observed_devices'] ?? 0) : 0,
        ];
    }
}
