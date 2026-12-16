<?php
// READ-ONLY probe: channel mix by month + stock age sizes. No writes.
require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
$bid = (int) DB::table('business')->value('id');
echo "== locations\n";
foreach (DB::table('business_locations')->where('business_id', $bid)->get(['id','name','is_active']) as $l) echo "$l->id | $l->name | active=$l->is_active\n";
$from = now()->subMonths(6)->startOfMonth()->toDateString();
echo "== sells by month/location/channel/is_whatnot since $from\n";
$rows = DB::select("SELECT DATE_FORMAT(t.transaction_date,'%Y-%m') m, t.location_id loc, COALESCE(t.channel,'') ch, COALESCE(t.is_whatnot,0) wn, COUNT(*) n, ROUND(SUM(t.final_total)) rev, ROUND(SUM(t.total_before_tax)) rev_ex, SUM(t.ref_no LIKE 'WNS-%') wns
 FROM transactions t WHERE t.business_id=? AND t.type='sell' AND t.status='final' AND t.transaction_date>=? GROUP BY m, loc, ch, wn ORDER BY m, loc, ch", [$bid, $from]);
foreach ($rows as $r) echo "$r->m | loc $r->loc | ch=$r->ch | wn=$r->wn | n=$r->n | rev=$r->rev | ex=$r->rev_ex | wns=$r->wns\n";
echo "== channel column values all time\n";
foreach (DB::select("SELECT COALESCE(channel,'NULL') ch, COUNT(*) n, MIN(transaction_date) mn, MAX(transaction_date) mx FROM transactions WHERE business_id=? AND type='sell' GROUP BY ch", [$bid]) as $r) echo "$r->ch | $r->n | $r->mn | $r->mx\n";
echo "== COGS coverage last 6mo by channel (lines, lines w/ purchase mapping, lines w/ default cost)\n";
$rows = DB::select("SELECT COALESCE(t.channel,'') ch, COALESCE(t.is_whatnot,0) wn, COUNT(*) lines_n, SUM(EXISTS(SELECT 1 FROM transaction_sell_lines_purchase_lines x WHERE x.sell_line_id=l.id)) mapped, SUM(v.default_purchase_price>0) defcost, ROUND(SUM((l.quantity-COALESCE(l.quantity_returned,0))*l.unit_price)) rev_ex, COUNT(DISTINCT l.product_id) prods
 FROM transaction_sell_lines l JOIN transactions t ON t.id=l.transaction_id LEFT JOIN variations v ON v.id=l.variation_id
 WHERE t.business_id=? AND t.type='sell' AND t.status='final' AND t.transaction_date>=? AND l.parent_sell_line_id IS NULL GROUP BY ch, wn", [$bid, $from]);
foreach ($rows as $r) echo "$r->ch | wn=$r->wn | lines=$r->lines_n | mapped=$r->mapped | defcost=$r->defcost | rev_ex=$r->rev_ex | distinct_products=$r->prods\n";
echo "== Discogs top products by line count (last 6mo)\n";
foreach (DB::select("SELECT l.product_id, p.name, COUNT(*) n, ROUND(SUM(l.unit_price)) rev FROM transaction_sell_lines l JOIN transactions t ON t.id=l.transaction_id LEFT JOIN products p ON p.id=l.product_id WHERE t.business_id=? AND t.type='sell' AND t.status='final' AND t.transaction_date>=? AND t.channel='discogs' GROUP BY l.product_id, p.name ORDER BY n DESC LIMIT 5", [$bid, $from]) as $r) echo "$r->product_id | $r->name | $r->n | $r->rev\n";
echo "== expense categories with whatnot/discogs/fee\n";
foreach (DB::select("SELECT ec.id, ec.name, DATE_FORMAT(t.transaction_date,'%Y-%m') m, ROUND(SUM(t.final_total)) amt, COUNT(*) n FROM transactions t JOIN expense_categories ec ON ec.id=t.expense_category_id WHERE t.business_id=? AND t.type='expense' AND (ec.name LIKE '%whatnot%' OR ec.name LIKE '%discogs%' OR ec.name LIKE '%fee%' OR ec.name LIKE '%paypal%' OR ec.name LIKE '%stripe%' OR ec.name LIKE '%shipping%') AND t.transaction_date>=? GROUP BY ec.id, ec.name, m ORDER BY ec.name, m", [$bid, $from]) as $r) echo "$r->id | $r->name | $r->m | $r->amt | n=$r->n\n";
echo "== whatnot files\n";
$o = App\Services\WhatnotSeller::whatnotOrders(); $bym = [];
foreach ($o as $x) { $k = substr($x['date'],0,7).' '.$x['type']; if (!isset($bym[$k])) $bym[$k]=[0,0,0,0,0]; $bym[$k][0]++; $bym[$k][1]+=$x['qty']; $bym[$k][2]+=$x['price']; $bym[$k][3]+=$x['paid']; $bym[$k][4]+=$x['earned']; }
ksort($bym); foreach ($bym as $k => $v) echo "$k | n=$v[0] qty=$v[1] price=".round($v[2])." paid=".round($v[3])." earned=".round($v[4])."\n";
$st = App\Services\WhatnotSeller::streams(); $bs = [];
foreach ($st as $s) { $k = substr($s['start'],0,7); if (!isset($bs[$k])) $bs[$k]=[0,0]; $bs[$k][0]++; $bs[$k][1]+=$s['minutes']; }
ksort($bs); foreach ($bs as $k => $v) echo "streams $k | n=$v[0] minutes=$v[1]\n";
echo "settings seller=" . App\Services\WhatnotSeller::settings()['seller_name'] . "\n";
echo "== whatnot txns by creator last 6mo\n";
foreach (DB::select("SELECT u.first_name, COUNT(*) n, ROUND(SUM(t.final_total)) rev, SUM(t.staff_note LIKE 'WHATNOT-SELLER%') ws, SUM(t.staff_note LIKE 'WHATNOT-IMPORT%') wi FROM transactions t LEFT JOIN users u ON u.id=t.created_by WHERE t.business_id=? AND t.type='sell' AND t.status='final' AND t.is_whatnot=1 AND t.transaction_date>=? GROUP BY u.first_name", [$bid, $from]) as $r) echo "$r->first_name | $r->n | $r->rev | seller=$r->ws import=$r->wi\n";
echo "== stock sizes: in-stock variation-location rows\n";
foreach (DB::select("SELECT vld.location_id, COUNT(*) n, ROUND(SUM(vld.qty_available)) q, ROUND(SUM(vld.qty_available*v.sell_price_inc_tax)) val FROM variation_location_details vld JOIN variations v ON v.id=vld.variation_id JOIN products p ON p.id=v.product_id WHERE p.business_id=? AND vld.qty_available>0 AND v.deleted_at IS NULL GROUP BY vld.location_id", [$bid]) as $r) echo "loc $r->location_id | rows=$r->n | qty=$r->q | value=$r->val\n";
echo "sell lines total: " . DB::table('transaction_sell_lines')->count() . "\n";
echo "purchase lines total: " . DB::table('purchase_lines')->count() . "\n";
$t0 = microtime(true);
$n = count(DB::select("SELECT l.variation_id, t.location_id, MAX(t.transaction_date) d FROM transaction_sell_lines l JOIN transactions t ON t.id=l.transaction_id WHERE t.business_id=? AND t.type='sell' AND t.status='final' AND t.location_id IN (SELECT id FROM business_locations WHERE name LIKE '%pico%' OR name LIKE '%hollywood%') GROUP BY l.variation_id, t.location_id", [$bid]));
echo "last-sale group rows=$n in " . round(microtime(true)-$t0,1) . "s\n";
echo "DONE\n";
