<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class HostHealthService
{
    /**
     * Run all host and application health checks.
     *
     * @return array{finishedAt: string, storedCheckResults: array<int, array<string, mixed>>}
     */
    public function runAll(bool $forceRefresh = false): array
    {
        $results = [
            $this->checkDebugMode(),
            $this->checkOptimizedApp(),
            $this->checkOpcache(),
            $this->checkDiskSpace($forceRefresh),
            $this->checkDatabaseInfo(),
            $this->checkDatabaseLatency(),
            $this->checkSslCertificate(),
        ];

        return [
            'finishedAt' => now()->toIso8601String(),
            'storedCheckResults' => $results,
        ];
    }

    /**
     * Delete all files and subdirectories inside storage/app/temp_uploads.
     *
     * @return array{deleted_files: int, deleted_directories: int, message: string}
     */
    public function clearTempUploads(): array
    {
        $disk = Storage::disk('local');

        if (! $disk->exists('temp_uploads')) {
            return [
                'deleted_files' => 0,
                'deleted_directories' => 0,
                'message' => 'پوشه temp_uploads وجود ندارد یا خالی است.',
            ];
        }

        $files = $disk->files('temp_uploads');
        $directories = $disk->directories('temp_uploads');

        if (! empty($files)) {
            $disk->delete($files);
        }

        foreach ($directories as $directory) {
            $disk->deleteDirectory($directory);
        }

        Cache::forget('server_disk_usage_info');

        $deletedFiles = count($files);
        $deletedDirs = count($directories);

        return [
            'deleted_files' => $deletedFiles,
            'deleted_directories' => $deletedDirs,
            'message' => "پاکسازی با موفقیت انجام شد ({$deletedFiles} فایل و {$deletedDirs} پوشه حذف شد).",
        ];
    }

    /**
     * Check disk usage and automatically clear temp_uploads when usage exceeds the threshold.
     *
     * @return array{cleaned: bool, used_percentage: float, threshold_percentage: float, cleanup_result?: array<string, mixed>}
     */
    public function cleanupTempUploadsIfDiskFull(float $thresholdPercentage = 90.0, bool $forceRefresh = true): array
    {
        $metrics = $this->getDiskUsageMetrics($forceRefresh);
        $usedPercentage = $metrics['used_percentage'];

        if ($usedPercentage > $thresholdPercentage) {
            $cleanupResult = $this->clearTempUploads();

            return [
                'cleaned' => true,
                'used_percentage' => $usedPercentage,
                'threshold_percentage' => $thresholdPercentage,
                'cleanup_result' => $cleanupResult,
            ];
        }

        return [
            'cleaned' => false,
            'used_percentage' => $usedPercentage,
            'threshold_percentage' => $thresholdPercentage,
        ];
    }

    /**
     * Check that APP_DEBUG is disabled in production.
     */
    protected function checkDebugMode(): array
    {
        $actual = (bool) config('app.debug', false);
        $expected = false;
        $isProduction = app()->environment('production');

        if ($actual && $isProduction) {
            return $this->makeResult(
                name: 'DebugMode',
                label: 'Debug Mode',
                status: 'failed',
                shortSummary: 'فعال (خطر امنیتی)',
                notificationMessage: 'حالت Debug در محیط Production فعال است.',
                meta: [
                    'actual' => $actual,
                    'expected' => $expected,
                ],
            );
        }

        if ($actual) {
            return $this->makeResult(
                name: 'DebugMode',
                label: 'Debug Mode',
                status: 'warning',
                shortSummary: 'فعال (محیط غیرتولید)',
                notificationMessage: 'حالت Debug در محیط غیرتولید فعال است.',
                meta: [
                    'actual' => $actual,
                    'expected' => $expected,
                ],
            );
        }

        return $this->makeResult(
            name: 'DebugMode',
            label: 'Debug Mode',
            status: 'ok',
            shortSummary: 'غیرفعال',
            meta: [
                'actual' => $actual,
                'expected' => $expected,
            ],
        );
    }

    /**
     * Check whether config and routes are cached.
     */
    protected function checkOptimizedApp(): array
    {
        $configCached = app()->configurationIsCached();
        $routesCached = app()->routesAreCached();

        if (! $configCached || ! $routesCached) {
            $missing = [];
            if (! $configCached) {
                $missing[] = 'Config';
            }
            if (! $routesCached) {
                $missing[] = 'Routes';
            }
            $missingText = implode(' & ', $missing);

            return $this->makeResult(
                name: 'OptimizedApp',
                label: 'Optimized App',
                status: app()->environment('production') ? 'warning' : 'ok',
                shortSummary: "کش نشده: {$missingText}",
                notificationMessage: app()->environment('production')
                    ? "کش {$missingText} فعال نیست."
                    : '',
                meta: [
                    'config_cached' => $configCached,
                    'routes_cached' => $routesCached,
                ],
            );
        }

        return $this->makeResult(
            name: 'OptimizedApp',
            label: 'Optimized App',
            status: 'ok',
            shortSummary: 'بهینه‌سازی شده',
            meta: [
                'config_cached' => true,
                'routes_cached' => true,
            ],
        );
    }

    /**
     * Check PHP OPcache status and hit rate.
     */
    protected function checkOpcache(): array
    {
        if (! function_exists('opcache_get_status')) {
            return $this->makeResult(
                name: 'Opcache',
                label: 'PHP OPcache',
                status: 'warning',
                shortSummary: 'غیرفعال / نصب نیست',
                notificationMessage: 'اکستنشن OPcache نصب یا فعال نیست.',
            );
        }

        $status = @opcache_get_status(false);

        if ($status === false || empty($status['opcache_enabled'])) {
            return $this->makeResult(
                name: 'Opcache',
                label: 'PHP OPcache',
                status: 'failed',
                shortSummary: 'غیرفعال',
                notificationMessage: 'OPcache در سطح PHP غیرفعال (Disabled) است.',
                meta: [
                    'enabled' => false,
                ],
            );
        }

        $opcacheStats = $status['opcache_statistics'] ?? [];
        $memoryUsage = $status['memory_usage'] ?? [];

        $hitRate = round($opcacheStats['opcache_hit_rate'] ?? 0, 1);
        $hits = $opcacheStats['hits'] ?? 0;
        $misses = $opcacheStats['misses'] ?? 0;
        $totalRequests = $hits + $misses;

        $cachedScripts = $opcacheStats['num_cached_scripts'] ?? 0;
        $usedMemoryMb = round(($memoryUsage['used_memory'] ?? 0) / 1024 / 1024, 2);
        $wastedPercentage = round($memoryUsage['current_wasted_percentage'] ?? 0, 1);

        $meta = [
            'enabled' => true,
            'hit_rate' => $hitRate,
            'cached_scripts' => $cachedScripts,
            'memory_used_mb' => $usedMemoryMb,
        ];
        $shortSummary = "Hit Rate: {$hitRate}% | حافظه: {$usedMemoryMb}MB";

        if ($wastedPercentage > 15) {
            return $this->makeResult(
                name: 'Opcache',
                label: 'PHP OPcache',
                status: 'warning',
                shortSummary: $shortSummary,
                notificationMessage: "حافظه هدررفته OPcache بالا است: {$wastedPercentage}%",
                meta: $meta,
            );
        }

        if ($totalRequests >= 100 && $hitRate < 30) {
            return $this->makeResult(
                name: 'Opcache',
                label: 'PHP OPcache',
                status: 'warning',
                shortSummary: $shortSummary,
                notificationMessage: "نرخ کشینگ در این ورکر پایینه: {$hitRate}%",
                meta: $meta,
            );
        }

        return $this->makeResult(
            name: 'Opcache',
            label: 'PHP OPcache',
            status: 'ok',
            shortSummary: $shortSummary,
            meta: $meta,
        );
    }

    /**
     * Check host disk space usage with multi-layer fallback and 2-hour caching.
     */
    protected function checkDiskSpace(bool $forceRefresh = false): array
    {
        try {
            $metrics = $this->getDiskUsageMetrics($forceRefresh);
            $usedPercentage = $metrics['used_percentage'];

            $autoCleanup = null;
            if ($usedPercentage > 90) {
                $autoCleanup = $this->clearTempUploads();
                $metrics = $this->getDiskUsageMetrics(true);
                $usedPercentage = $metrics['used_percentage'];
            }

            $quotaGb = $metrics['total_gb'];
            $usedGb = $metrics['used_gb'];
            $freeGb = $metrics['free_gb'];

            $summaryText = $usedPercentage < 1 && $usedGb > 0
                ? "{$usedPercentage}% (~{$usedGb} GB)"
                : "{$usedPercentage}% مصرف شده";

            $meta = [
                'disk_space_used_percentage' => $usedPercentage,
                'used_gb' => $usedGb,
                'free_gb' => $freeGb,
                'total_gb' => $quotaGb,
                'source' => $metrics['source'],
                'scanned_path' => $metrics['scanned_path'],
            ];

            if ($autoCleanup !== null) {
                $meta['auto_cleanup'] = $autoCleanup;
            }

            if ($usedPercentage >= 90) {
                return $this->makeResult(
                    name: 'UsedDiskSpace',
                    label: 'Used Disk Space',
                    status: 'failed',
                    shortSummary: $summaryText,
                    notificationMessage: "هشدار دیسک بحرانی: {$usedPercentage}% ({$usedGb} از {$quotaGb} گیگابایت)",
                    meta: $meta,
                );
            }

            if ($usedPercentage >= 80) {
                return $this->makeResult(
                    name: 'UsedDiskSpace',
                    label: 'Used Disk Space',
                    status: 'warning',
                    shortSummary: $summaryText,
                    notificationMessage: "هشدار مصرف هاست: {$usedPercentage}% ({$usedGb} از {$quotaGb} گیگابایت)",
                    meta: $meta,
                );
            }

            return $this->makeResult(
                name: 'UsedDiskSpace',
                label: 'Used Disk Space',
                status: 'ok',
                shortSummary: $summaryText,
                meta: $meta,
            );
        } catch (Throwable $e) {
            return $this->makeResult(
                name: 'UsedDiskSpace',
                label: 'Used Disk Space',
                status: 'warning',
                shortSummary: 'خطا در بررسی',
                notificationMessage: 'خطا در بررسی سهمیه هاست: ' . $e->getMessage(),
            );
        }
    }

    /**
     * Calculate normalized disk usage metrics.
     *
     * @return array{used_percentage: float, used_gb: float, free_gb: float, total_gb: float, source: string, scanned_path: string}
     */
    protected function getDiskUsageMetrics(bool $forceRefresh = false): array
    {
        $defaultQuotaGb = (float) config('filesystems.host_quota_gb', 5);
        $projectPath = base_path();
        $homePath = $this->resolveHomePath($projectPath);

        if ($forceRefresh) {
            Cache::forget('server_disk_usage_info');
        }

        $usage = Cache::remember('server_disk_usage_info', 7200, function () use ($homePath, $projectPath, $defaultQuotaGb) {
            return $this->calculateDiskUsage($homePath, $projectPath, $defaultQuotaGb);
        });

        $usedBytes = (float) ($usage['used_bytes'] ?? 0);
        $quotaBytes = (float) ($usage['quota_bytes'] ?? 0);

        if ($quotaBytes <= 0) {
            $quotaBytes = $defaultQuotaGb * 1024 * 1024 * 1024;
        }

        $quotaGb = round($quotaBytes / (1024 * 1024 * 1024), 2);
        $usedGb = round($usedBytes / (1024 * 1024 * 1024), 2);
        $freeGb = max(0, round($quotaGb - $usedGb, 2));
        $usedPercentage = ($quotaBytes > 0) ? round(($usedBytes / $quotaBytes) * 100, 1) : 0;

        return [
            'used_percentage' => $usedPercentage,
            'used_gb' => $usedGb,
            'free_gb' => $freeGb,
            'total_gb' => $quotaGb,
            'source' => $usage['source'] ?? 'filesystem',
            'scanned_path' => $usage['path'] ?? $homePath,
        ];
    }

    /**
     * Check database connection, version, and approximate size.
     */
    protected function checkDatabaseInfo(): array
    {
        try {
            DB::connection()->getPdo();
            $version = DB::select('SELECT VERSION() as version')[0]->version ?? 'Unknown';
            $dbName = DB::connection()->getDatabaseName();

            $sizeRow = DB::select(
                'SELECT ROUND(SUM(data_length + index_length) / 1024 / 1024, 2) AS size_mb
                 FROM information_schema.TABLES
                 WHERE table_schema = ?',
                [$dbName]
            );

            $sizeMb = $sizeRow[0]->size_mb ?? 0;

            return $this->makeResult(
                name: 'Database',
                label: 'Database',
                status: 'ok',
                shortSummary: "متصل ({$version})",
                meta: [
                    'connection_name' => DB::getDefaultConnection(),
                    'database_name' => $dbName,
                    'version' => $version,
                    'size_mb' => "{$sizeMb} MB",
                ],
            );
        } catch (Throwable $e) {
            return $this->makeResult(
                name: 'Database',
                label: 'Database',
                status: 'failed',
                shortSummary: 'خطا در اتصال',
                notificationMessage: "خطا در اتصال: {$e->getMessage()}",
            );
        }
    }

    /**
     * Check database ping and query latency.
     */
    protected function checkDatabaseLatency(): array
    {
        $start = microtime(true);
        try {
            DB::connection()->getPdo();
            DB::select('SELECT 1');
            $latency = round((microtime(true) - $start) * 1000, 2);

            if ($latency > 150) {
                return $this->makeResult(
                    name: 'DatabasePing',
                    label: 'Database Ping & Latency',
                    status: 'warning',
                    shortSummary: "{$latency} ms",
                    notificationMessage: "پینگ دیتابیس بالاست: {$latency}ms",
                    meta: ['latency_ms' => $latency],
                );
            }

            return $this->makeResult(
                name: 'DatabasePing',
                label: 'Database Ping & Latency',
                status: 'ok',
                shortSummary: "{$latency} ms",
                meta: ['latency_ms' => $latency],
            );
        } catch (Throwable $e) {
            return $this->makeResult(
                name: 'DatabasePing',
                label: 'Database Ping & Latency',
                status: 'failed',
                shortSummary: 'عدم ارتباط',
                notificationMessage: "عدم برقراری ارتباط: {$e->getMessage()}",
            );
        }
    }

    /**
     * Check SSL certificate validity and days until expiration via OpenSSL.
     */
    protected function checkSslCertificate(): array
    {
        $domain = trim((string) config('health.ssl_domain'));

        if ($domain === '') {
            return $this->makeResult(
                name: 'SslCertificate',
                label: 'Ssl Certificate',
                status: 'failed',
                shortSummary: 'تنظیم نشده',
                notificationMessage: 'دامنه برای بررسی گواهی SSL تنظیم نشده است.',
            );
        }

        $host = parse_url(
            str_contains($domain, '://') ? $domain : "https://{$domain}",
            PHP_URL_HOST
        );

        if (! is_string($host) || $host === '') {
            return $this->makeResult(
                name: 'SslCertificate',
                label: 'Ssl Certificate',
                status: 'failed',
                shortSummary: 'نامعتبر',
                notificationMessage: 'مقدار دامنه SSL معتبر نیست.',
            );
        }

        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return $this->makeResult(
                name: 'SslCertificate',
                label: 'Ssl Certificate',
                status: 'warning',
                shortSummary: 'محیط لوکال',
                notificationMessage: "بررسی گواهی SSL برای دامنه لوکال ({$host}) در دسترس نیست.",
                meta: ['domain' => $host],
            );
        }

        try {
            $context = stream_context_create([
                'ssl' => [
                    'capture_peer_cert' => true,
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ],
            ]);

            $client = @stream_socket_client(
                "ssl://{$host}:443",
                $errno,
                $errstr,
                5,
                STREAM_CLIENT_CONNECT,
                $context
            );

            if ($client === false) {
                return $this->makeResult(
                    name: 'SslCertificate',
                    label: 'Ssl Certificate',
                    status: 'failed',
                    shortSummary: 'خطا در اتصال SSL',
                    notificationMessage: "بررسی گواهی SSL برای {$host} ناموفق بود: {$errstr} ({$errno})",
                    meta: ['domain' => $host],
                );
            }

            $params = stream_context_get_params($client);
            fclose($client);

            $certResource = $params['options']['ssl']['peer_certificate'] ?? null;
            if (! $certResource) {
                return $this->makeResult(
                    name: 'SslCertificate',
                    label: 'Ssl Certificate',
                    status: 'failed',
                    shortSummary: 'گواهی یافت نشد',
                    notificationMessage: "گواهی SSL برای {$host} دریافت نشد.",
                    meta: ['domain' => $host],
                );
            }

            $certInfo = openssl_x509_parse($certResource);
            if (! is_array($certInfo) || ! isset($certInfo['validFrom_time_t'], $certInfo['validTo_time_t'])) {
                return $this->makeResult(
                    name: 'SslCertificate',
                    label: 'Ssl Certificate',
                    status: 'failed',
                    shortSummary: 'نامعتبر',
                    notificationMessage: "اطلاعات گواهی SSL برای {$host} قابل خواندن نیست.",
                    meta: ['domain' => $host],
                );
            }

            $now = time();
            $isValid = $now >= $certInfo['validFrom_time_t'] && $now <= $certInfo['validTo_time_t'];
            $daysRemaining = (int) floor(($certInfo['validTo_time_t'] - $now) / 86400);

            if (! $isValid) {
                return $this->makeResult(
                    name: 'SslCertificate',
                    label: 'Ssl Certificate',
                    status: 'failed',
                    shortSummary: 'نامعتبر / منقضی',
                    notificationMessage: "گواهی SSL برای {$host} معتبر نیست.",
                    meta: ['domain' => $host],
                );
            }

            if ($daysRemaining <= 10) {
                return $this->makeResult(
                    name: 'SslCertificate',
                    label: 'Ssl Certificate',
                    status: 'warning',
                    shortSummary: "{$daysRemaining} روز",
                    notificationMessage: "گواهی SSL برای {$host} تا {$daysRemaining} روز دیگر منقضی می‌شود.",
                    meta: [
                        'domain' => $host,
                        'days_until_expiration' => $daysRemaining,
                    ],
                );
            }

            return $this->makeResult(
                name: 'SslCertificate',
                label: 'Ssl Certificate',
                status: 'ok',
                shortSummary: "{$daysRemaining} روز",
                meta: [
                    'domain' => $host,
                    'days_until_expiration' => $daysRemaining,
                ],
            );
        } catch (Throwable $e) {
            return $this->makeResult(
                name: 'SslCertificate',
                label: 'Ssl Certificate',
                status: 'failed',
                shortSummary: 'خطا',
                notificationMessage: "بررسی گواهی SSL برای {$host} ناموفق بود: {$e->getMessage()}",
                meta: ['domain' => $host],
            );
        }
    }

    protected function makeResult(
        string $name,
        string $label,
        string $status,
        string $shortSummary = '',
        string $notificationMessage = '',
        array $meta = [],
    ): array {
        return [
            'name' => $name,
            'label' => $label,
            'status' => $status,
            'shortSummary' => $shortSummary,
            'notificationMessage' => $notificationMessage,
            'meta' => $meta,
        ];
    }

    /**
     * @return array{used_bytes: float, quota_bytes: float, source: string, path?: string}
     */
    protected function calculateDiskUsage(string $homePath, string $projectPath, float $defaultQuotaGb = 5): array
    {
        $duBytes = $this->tryDuCommand($homePath) ?: $this->tryDuCommand($projectPath);
        if ($duBytes > 0) {
            return [
                'used_bytes' => $duBytes,
                'quota_bytes' => 0.0,
                'source' => 'du',
                'path' => $homePath,
            ];
        }

        $systemQuota = $this->trySystemQuotaFunctions($projectPath, $defaultQuotaGb);
        if ($systemQuota !== null) {
            return $systemQuota;
        }

        $homeSize = $this->scanDirectorySize($homePath);
        if ($homeSize > 0) {
            return [
                'used_bytes' => $homeSize,
                'quota_bytes' => 0.0,
                'source' => 'home_scan',
                'path' => $homePath,
            ];
        }

        $knownDirs = array_unique(array_filter([
            $projectPath,
            $homePath . DIRECTORY_SEPARATOR . 'public_html',
            $homePath . DIRECTORY_SEPARATOR . 'api',
            $homePath . DIRECTORY_SEPARATOR . 'tmp',
            $homePath . DIRECTORY_SEPARATOR . 'logs',
            $homePath . DIRECTORY_SEPARATOR . 'ssl',
        ], fn ($p) => is_dir($p) && is_readable($p)));

        $totalKnown = 0.0;
        $scannedPaths = [];
        $seenRealPaths = [];
        foreach ($knownDirs as $dir) {
            $real = realpath($dir) ?: $dir;
            $alreadyCovered = false;
            foreach ($seenRealPaths as $seen) {
                if (str_starts_with($real, $seen . DIRECTORY_SEPARATOR) || $real === $seen) {
                    $alreadyCovered = true;
                    break;
                }
            }
            if ($alreadyCovered) {
                continue;
            }
            $seenRealPaths[] = $real;
            $scannedPaths[] = $dir;
            $totalKnown += $this->scanDirectorySize($dir);
        }

        return [
            'used_bytes' => $totalKnown,
            'quota_bytes' => 0.0,
            'source' => count($scannedPaths) > 1 ? 'cpanel_dirs_scan' : 'project_scan',
            'path' => implode(', ', $scannedPaths) ?: $projectPath,
        ];
    }

    protected function resolveHomePath(string $projectPath): string
    {
        if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
            $userInfo = @posix_getpwuid(@posix_geteuid());
            if (is_array($userInfo) && ! empty($userInfo['dir']) && is_dir($userInfo['dir']) && is_readable($userInfo['dir'])) {
                return rtrim($userInfo['dir'], DIRECTORY_SEPARATOR);
            }
        }

        if (preg_match('#^(/home\d*/[^/]+)#', $projectPath, $matches) && is_dir($matches[1]) && is_readable($matches[1])) {
            return $matches[1];
        }

        return dirname($projectPath);
    }

    /**
     * @return array{used_bytes: float, quota_bytes: float, source: string}|null
     */
    protected function trySystemQuotaFunctions(string $path, float $expectedQuotaGb): ?array
    {
        if (! function_exists('disk_total_space') || ! function_exists('disk_free_space')) {
            return null;
        }

        try {
            $total = @disk_total_space($path);
            $free = @disk_free_space($path);

            if ($total === false || $free === false || $total <= 0 || $free < 0 || $free > $total) {
                return null;
            }

            $expectedBytes = $expectedQuotaGb * 1024 * 1024 * 1024;
            if ($expectedBytes > 0 && $total > ($expectedBytes * 1.5)) {
                return null;
            }

            return [
                'used_bytes' => (float) ($total - $free),
                'quota_bytes' => (float) $total,
                'source' => 'disk_free_space',
            ];
        } catch (Throwable $e) {
            return null;
        }
    }

    protected function tryDuCommand(string $path): ?float
    {
        if (! function_exists('exec') && ! function_exists('shell_exec')) {
            return null;
        }

        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        if (in_array('exec', $disabled, true) && in_array('shell_exec', $disabled, true)) {
            return null;
        }

        try {
            $escaped = escapeshellarg($path);
            $output = @shell_exec("du -sb $escaped 2>/dev/null");
            if ($output && preg_match('/^(\d+)/', trim($output), $matches)) {
                return (float) $matches[1];
            }

            $outputK = @shell_exec("du -sk $escaped 2>/dev/null");
            if ($outputK && preg_match('/^(\d+)/', trim($outputK), $matches)) {
                return (float) $matches[1] * 1024;
            }
        } catch (Throwable $e) {
            // ignore
        }

        return null;
    }

    protected function scanDirectorySize(string $dir): float
    {
        if (! is_dir($dir) || ! is_readable($dir) || is_link($dir)) {
            return 0.0;
        }

        $size = 0.0;

        try {
            $iterator = new \FilesystemIterator($dir, \FilesystemIterator::SKIP_DOTS);

            foreach ($iterator as $item) {
                try {
                    if ($item->isLink()) {
                        continue;
                    }

                    if ($item->isDir()) {
                        $size += $this->scanDirectorySize($item->getPathname());
                    } elseif ($item->isFile()) {
                        $fileSize = $item->getSize();
                        if ($fileSize !== false) {
                            $size += (float) $fileSize;
                        }
                    }
                } catch (Throwable $inner) {
                    continue;
                }
            }
        } catch (Throwable $e) {
            // ignore inaccessible directory
        }

        return $size;
    }
}
