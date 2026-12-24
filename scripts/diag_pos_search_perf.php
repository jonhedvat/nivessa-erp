<?php
// READ-ONLY: times ways to match a register search, and shows the columns/indexes behind it.
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

foreach (['sticky fingers', 'miles davis', '602508773143', 'st'] as $term) {
    foreach (['first', 'again'] as $pass) {
        DB::flushQueryLog(); DB::enableQueryLog();
        $s = microtime(true);
        $ids = App\Services\RegisterSearch::forStore(1, $term, 1);
        $a = microtime(true);
        $rows = app(App\Utils\ProductUtil::class)->filterProduct(1, $term, 1, 0, null, [], ['name', 'sku', 'sub_sku', 'artist'], false, 'like', $ids);
        $b = microtime(true);
        App\Services\ArtistTitle::fill($rows, 1);
        $c = microtime(true);
        App\Services\RegisterSearch::stockAt(1, $term, [2], 31);
        $d = microtime(true);
        printf("== %s (%s): match %dms, details %dms (%d rows), artist %dms, nearby %dms\n", $term, $pass, ($a - $s) * 1000, ($b - $a) * 1000, count($rows), ($c - $b) * 1000, ($d - $c) * 1000);
        if ($pass === 'again') foreach (DB::getQueryLog() as $q) if ($q['time'] > 40) echo '   ', round($q['time']), 'ms ', substr(preg_replace('/\s+/', ' ', $q['query']), 0, 170), "\n";
    }
}
echo "load: ", implode(' ', sys_getloadavg()), "\n";
