<?php
// READ-ONLY probe #2: website identification, uncovered cost lines, Whatnot fees. No writes.
require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
$bid = (int) DB::table('business')->value('id');
$from = now()->subMonths(6)->startOfMonth()->toDateString();
echo "== website-ish sells by month (contact Website Customer / note website order / blank channel)\n";
foreach (DB::select("SELECT DATE_FORMAT(t.transaction_date,'%Y-%m') m, t.location_id loc, COALESCE(t.channel,'') ch, (c.name='Website Customer') wc, (LOWER(CONCAT(COALESCE(t.staff_note,''),' ',COALESCE(t.additional_notes,''))) LIKE '%website order%') wo, (t.invoice_no LIKE 'WEB%' OR t.ref_no LIKE 'WEB%' OR t.ref_no LIKE '%web%') wref, COUNT(*) n, ROUND(SUM(t.final_total)) rev FROM transactions t LEFT JOIN contacts c ON c.id=t.contact_id WHERE t.business_id=? AND t.type='sell' AND t.status='final' AND t.transaction_date>=? AND (c.name='Website Customer' OR LOWER(CONCAT(COALESCE(t.staff_note,''),' ',COALESCE(t.additional_notes,''))) LIKE '%website%' OR COALESCE(t.channel,'')='' OR t.ref_no LIKE '%web%' OR t.invoice_no LIKE 'WEB%') GROUP BY m, loc, ch, wc, wo, wref ORDER BY m, loc", [$bid, $from]) as $r) echo "$r->m | loc $r->loc | ch=$r->ch | websiteCust=$r->wc | noteWebOrder=$r->wo | webref=$r->wref | n=$r->n | rev=$r->rev\n";
echo "== sample blank-channel txns\n";
foreach (DB::select("SELECT t.id, t.location_id, t.invoice_no, t.ref_no, t.source, c.name cn, LEFT(COALESCE(t.staff_note,''),60) sn, LEFT(COALESCE(t.additional_notes,''),60) an, t.final_total FROM transactions t LEFT JOIN contacts c ON c.id=t.contact_id WHERE t.business_id=? AND t.type='sell' AND COALESCE(t.channel,'')='' AND t.transaction_date>=? ORDER BY t.id DESC LIMIT 12", [$bid, $from]) as $r) echo "$r->id | loc $r->location_id | inv=$r->invoice_no | ref=$r->ref_no | src=$r->source | $r->cn | sn=$r->sn | an=$r->an | $r->final_total\n";
echo "== sample website-customer txns\n";
foreach (DB::select("SELECT t.id, t.location_id, t.channel, t.invoice_no, t.ref_no, t.source, LEFT(COALESCE(t.staff_note,''),70) sn, t.final_total FROM transactions t JOIN contacts c ON c.id=t.contact_id WHERE t.business_id=? AND t.type='sell' AND c.name='Website Customer' ORDER BY t.id DESC LIMIT 8", [$bid]) as $r) echo "$r->id | loc $r->location_id | ch=$r->channel | inv=$r->invoice_no | ref=$r->ref_no | src=$r->source | sn=$r->sn | $r->final_total\n";
echo "== transactions.source values last 6mo\n";
foreach (DB::select("SELECT COALESCE(source,'NULL') s, COALESCE(channel,'') ch, COUNT(*) n FROM transactions WHERE business_id=? AND type='sell' AND transaction_date>=? GROUP BY s, ch", [$bid, $from]) as $r) echo "$r->s | $r->ch | $r->n\n";
echo "== columns on transactions like web/order/channel\n";
foreach (DB::select("SHOW COLUMNS FROM transactions") as $c) if (preg_match('/web|order|channel|source|whatnot|discogs|external/i', $c->Field)) echo "$c->Field ";
echo "\n== top uncovered in-store lines (no purchase mapping, no default cost) last 6mo\n";
foreach (DB::select("SELECT l.product_id, COALESCE(p.name, l.product_name) nm, COUNT(*) n, ROUND(SUM((l.quantity-COALESCE(l.quantity_returned,0))*l.unit_price)) rev FROM transaction_sell_lines l JOIN transactions t ON t.id=l.transaction_id LEFT JOIN products p ON p.id=l.product_id LEFT JOIN variations v ON v.id=l.variation_id WHERE t.business_id=? AND t.type='sell' AND t.status='final' AND t.transaction_date>=? AND t.channel='in_store' AND l.parent_sell_line_id IS NULL AND NOT EXISTS(SELECT 1 FROM transaction_sell_lines_purchase_lines x WHERE x.sell_line_id=l.id) AND COALESCE(v.default_purchase_price,0)<=0 GROUP BY l.product_id, nm ORDER BY rev DESC LIMIT 15", [$bid, $from]) as $r) echo "$r->product_id | $r->nm | n=$r->n | rev=$r->rev\n";
echo "== whatnot orders: rows with earned>0 by month\n";
$bym = [];
foreach (App\Services\WhatnotSeller::whatnotOrders() as $x) { if ($x['type'] !== 'ORDER_EARNINGS') continue; $k = substr($x['date'],0,7) . ($x['earned'] > 0 ? ' earned' : ' noearn'); if (!isset($bym[$k])) $bym[$k]=[0,0,0,0]; $bym[$k][0]++; $bym[$k][1]+=$x['price']; $bym[$k][2]+=$x['paid']; $bym[$k][3]+=$x['earned']; }
ksort($bym); foreach ($bym as $k => $v) echo "$k | n=$v[0] price=".round($v[1])." paid=".round($v[2])." earned=".round($v[3])."\n";
echo "== users named victor/golden\n";
foreach (DB::table('users')->where('business_id',$bid)->where(function($q){$q->where('first_name','like','%victor%')->orWhere('first_name','like','%golden%')->orWhere('last_name','like','%victor%');})->get(['id','first_name','last_name','deleted_at']) as $u) echo "$u->id $u->first_name $u->last_name del=$u->deleted_at\n";
echo "== host commission expense notes\n";
foreach (DB::select("SELECT t.transaction_date, t.final_total, LEFT(COALESCE(t.additional_notes,''),80) an, t.expense_for FROM transactions t JOIN expense_categories ec ON ec.id=t.expense_category_id WHERE t.business_id=? AND t.type='expense' AND ec.name LIKE '%whatnot%' AND t.transaction_date>=? ORDER BY t.transaction_date", [$bid, $from]) as $r) echo "$r->transaction_date | $r->final_total | $r->an | for=$r->expense_for\n";
echo "== discogs at loc 15: avg per order, items per order\n";
foreach (DB::select("SELECT DATE_FORMAT(t.transaction_date,'%Y-%m') m, COUNT(DISTINCT t.id) n, SUM(l.quantity) q, ROUND(SUM(l.quantity*l.unit_price)) lr, ROUND(SUM(t.shipping_charges)) sh FROM transactions t JOIN transaction_sell_lines l ON l.transaction_id=t.id WHERE t.business_id=? AND t.type='sell' AND t.status='final' AND t.channel='discogs' AND t.transaction_date>=? GROUP BY m", [$bid, $from]) as $r) echo "$r->m | orders=$r->n | qty=$r->q | lines_rev=$r->lr | ship=$r->sh\n";
echo "DONE\n";
