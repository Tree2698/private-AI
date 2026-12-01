<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../app/Autoload.php';
$slot = filter_var($argv[1] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>32]]);
if ($slot === false) { fwrite(STDERR, "Usage: php generation-worker.php SLOT [--once]\n"); exit(1); }
set_time_limit(0);
$jobs = new \App\GenerationJobs();
$runtime = dirname(__DIR__) . '/storage/runtime';
if (!is_dir($runtime) && !@mkdir($runtime, 0700, true) && !is_dir($runtime)) exit(1);
$lock = fopen($runtime . '/generation-slot-' . $slot . '.lock', 'c+b');
if (!$lock) exit(1);
if (!flock($lock, LOCK_EX | LOCK_NB)) exit(0);
$jobs->recover($slot);
$worker = new \App\GenerationWorker($jobs);
$once = in_array('--once', $argv, true);
do {
    $job = $jobs->claim($slot);
    if ($job) {
        try { $worker->execute($job); }
        catch (Throwable $e) {
            error_log('[AI-WEB] generation worker slot ' . $slot . ': ' . $e::class);
            $jobs->recover($slot);
        }
    } elseif (!$once) {
        usleep(350000);
    }
} while (!$once);
