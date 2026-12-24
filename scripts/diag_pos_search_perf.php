<?php
// READ-ONLY: times ways to match a register search, and shows the columns/indexes behind it.
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

echo DB::selectOne('select version() v')->v, "\n";
foreach (DB::select("select table_name t, row_format f, table_rows r, round(data_length/1048576) d, round(index_length/1048576) i from information_schema.tables where table_schema=database() and table_name in ('products','variations','variation_location_details','product_locations')") as $r) echo json_encode($r), "\n";
foreach (DB::select("select table_name t, column_name c, character_maximum_length l, character_set_name s, collation_name co from information_schema.columns where table_schema=database() and ((table_name='products' and column_name in ('name','artist','sku')) or (table_name='variations' and column_name='sub_sku'))") as $r) echo json_encode($r), "\n";
foreach (['products', 'variations', 'variation_location_details', 'product_locations'] as $t)
    foreach (DB::select("select index_name n, group_concat(column_name order by seq_in_index) c from information_schema.statistics where table_schema=database() and table_name=? group by index_name", [$t]) as $r) echo "$t: $r->n ($r->c)\n";

$time = function ($label, $sql, $b = []) {
    $best = null; $n = 0;
    for ($i = 0; $i < 3; $i++) { $s = microtime(true); $n = count(DB::select($sql, $b)); $ms = (microtime(true) - $s) * 1000; $best = $best === null ? $ms : min($best, $ms); }
    echo str_pad($label, 46), round($best), "ms  rows=$n\n";
};
$one = ['%sticky%', '%sticky%', '%fingers%', '%fingers%', '%sticky fingers%'];
$w = '((name like ? or artist like ?) and (name like ? or artist like ?) or sku like ?)';
$time('products match, full rows', "select id from products where business_id=1 and is_inactive=0 and $w", $one);
$time('products match, primary scan', "select id from products use index (primary) where business_id=1 and is_inactive=0 and $w", $one);
$time('variations.sub_sku match', "select id from variations where deleted_at is null and sub_sku like ?", ['%sticky fingers%']);
$time('in-stock rows at one store', "select variation_id from variation_location_details where location_id=1 and qty_available>0");
foreach (DB::select("explain select id from products where business_id=1 and is_inactive=0 and $w", $one) as $r) echo json_encode($r), "\n";
echo "load: ", implode(' ', sys_getloadavg()), "  cpus: ", trim((string) shell_exec('nproc')), "\n";
echo "cache driver: ", config('cache.default'), "\n";
