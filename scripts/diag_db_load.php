<?php
// READ-ONLY: which database queries are using the server.
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
$clean = function ($q) { return substr(preg_replace('/\s+/', ' ', (string) $q), 0, 420); };
echo "--- running now, 3 samples\n";
for ($i = 0; $i < 3; $i++) {
    foreach (DB::select("select time t,state s,info q from information_schema.processlist where info is not null and info not like '%processlist%' order by time desc limit 8") as $r) {
        echo $r->t.'s | '.$r->s.' | '.$clean(preg_replace("/'[^']*'/", '?', $r->q))."\n";
    }
    echo "..\n"; sleep(2);
}
echo "--- heaviest query shapes by total time\n";
try {
    foreach (DB::select("select count_star c, round(sum_timer_wait/1e12) tot, round(avg_timer_wait/1e12,2) av, round(max_timer_wait/1e12,1) mx, sum_rows_examined ex, last_seen ls, digest_text q from performance_schema.events_statements_summary_by_digest order by sum_timer_wait desc limit 18") as $r) {
        echo "total {$r->tot}s | n {$r->c} | avg {$r->av}s | max {$r->mx}s | rows {$r->ex} | last {$r->ls} | ".$clean($r->q)."\n";
    }
} catch (\Throwable $e) { echo 'no digest access: '.substr($e->getMessage(), 0, 160)."\n"; }
