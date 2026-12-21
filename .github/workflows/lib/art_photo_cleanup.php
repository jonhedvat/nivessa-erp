<?php
// Art & Photography cleanup (Sarah, 2026-12-21): list what is in the category.
require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

$subs = DB::table('categories')->whereNull('deleted_at')->pluck('name', 'id');
$books = DB::table('categories')->where('parent_id', 0)->where('business_id', 1)->whereNull('deleted_at')->where('name', 'like', '%book%')->get(['id', 'name']);
foreach ($books as $b) {
    echo "BOOKCAT #{$b->id} {$b->name}: " . DB::table('categories')->where('parent_id', $b->id)->whereNull('deleted_at')->get(['id', 'name'])->map(fn($c) => "{$c->id}={$c->name}")->implode('; ') . "\n";
}
$users = DB::table('users')->pluck('first_name', 'id');
$rows = DB::table('products')->where('business_id', 1)->where('category_id', 281)->orderBy('id')->get();
$stock = DB::table('variation_location_details as v')->join('business_locations as l', 'l.id', '=', 'v.location_id')
    ->whereIn('v.product_id', $rows->pluck('id'))->get(['v.product_id', 'l.name', 'v.qty_available'])->groupBy('product_id');
foreach ($rows as $r) {
    $st = ($stock[$r->id] ?? collect())->map(fn($s) => $s->name . '=' . (float) $s->qty_available)->implode(',');
    echo implode(' | ', ["ITEM {$r->id}", $r->artist ?: '-', $r->name, $subs[$r->sub_category_id] ?? '-', 'sku ' . $r->sku, substr($r->created_at, 0, 16), $users[$r->created_by] ?? '?',
        'inact' . $r->is_inactive, $st, 'img ' . ($r->image ?: '-'), 'cf ' . mb_substr(implode('~', array_filter([$r->product_custom_field1 ?? '', $r->product_custom_field4 ?? ''])), 0, 90),
        'desc ' . mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags((string) $r->product_description))), 0, 120)]) . "\n";
}
echo "NAMING samples in Posters:\n";
$pc = DB::table('categories')->where('parent_id', 0)->where('business_id', 1)->where('name', 'like', '%poster%')->pluck('id');
foreach (DB::table('products')->whereIn('category_id', $pc)->orderByDesc('id')->limit(25)->get(['id', 'artist', 'name']) as $r) echo "POSTER {$r->id} | {$r->artist} | {$r->name}\n";
