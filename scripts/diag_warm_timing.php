<?php
// Times the two "keep it warm" jobs piece by piece. Writes nothing.
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
$q = []; $n = 0; $ms = 0;
DB::listen(function ($e) use (&$q, &$n, &$ms) { $n++; $ms += $e->time; $k = substr(preg_replace(['/\s+/', '/\d+/'], [' ', 'N'], $e->sql), 0, 170); $q[$k] = [($q[$k][0] ?? 0) + 1, ($q[$k][1] ?? 0) + $e->time]; });
$run = function ($name, $f) use (&$q, &$n, &$ms) {
    $q = []; $n = 0; $ms = 0; $t = microtime(true);
    try { $f(); } catch (\Throwable $e) { echo $name.' ERR '.substr($e->getMessage(), 0, 150)."\n"; }
    echo sprintf("## %s: %.1fs, %d queries, %.1fs in db\n", $name, microtime(true) - $t, $n, $ms / 1000);
    uasort($q, function ($a, $b) { return $b[1] <=> $a[1]; });
    foreach (array_slice($q, 0, 5, true) as $k => $v) { echo sprintf("   %.1fs x%d %s\n", $v[1] / 1000, $v[0], $k); }
};
echo 'load '.implode(' ', sys_getloadavg())."\n";
$rc = app(\App\Http\Controllers\ReportController::class);
$to = \Carbon::now()->toDateString(); $end = \Carbon::now()->toDateTimeString();
$run('sales bonus by user', function () use ($rc, $to) { $rc->salesBonusByUserFresh(1, '2026-06-15', $to); });
$run('daily earnings', function () use ($rc, $end) { $rc->buildDailyEarnings(1, \App\Http\Controllers\EmployeeEarningsController::DEFAULT_FROM.' 00:00:00', $end, null, false); });
echo 'load '.implode(' ', sys_getloadavg())."\n";
