<?php
// Art & Photography cleanup (Sarah, 2026-12-21): books filed there go to Books,
// and prints/posters named only after an artist or film say what they are.
// Dry run unless COMMIT=1. Writes an undo log; UNDO=<file> restores it.
require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

const ART = 281;
const BOOKS = 120;
$commit = getenv('COMMIT') === '1';
$undoName = basename((string) getenv('UNDO'));

function pushSite(array $ids)
{
    foreach (array_chunk($ids, 20) as $chunk) {
        (new \App\Services\NivessaStockNotifier())->pushProductChanged($chunk);
        usleep(500000);
    }
}

if ($undoName !== '') {
    $rows = json_decode((string) @file_get_contents(storage_path('app/' . $undoName)), true);
    if (!$rows) { echo "UNDO file missing or empty\n"; exit(1); }
    echo 'UNDO ' . count($rows) . " products\n";
    if (!$commit) { echo "DRY RUN: nothing written\n"; exit; }
    foreach ($rows as $r) {
        DB::table('products')->where('id', $r['id'])->update(['name' => $r['name'], 'artist' => $r['artist'], 'category_id' => $r['category_id'], 'sub_category_id' => $r['sub_category_id'], 'updated_at' => now()]);
    }
    pushSite(array_column($rows, 'id'));
    echo "RESTORED\n";
    exit;
}

$books = [
    270 => [153602, 153604, 153607, 153608, 158416, 159338, 159879, 162732, 162735], // Photo Books
    268 => [147571, 147576, 156145, 158414],                                         // Artist & Band Books
    490 => [146420, 146421, 146422, 146423, 146424],                                 // Guide
];
$subNames = DB::table('categories')->where('parent_id', BOOKS)->whereNull('deleted_at')->pluck('name', 'id');
$bookSub = [];
foreach ($books as $sub => $ids) {
    if (!isset($subNames[$sub])) { echo "Missing book subcategory $sub\n"; exit(1); }
    foreach ($ids as $id) $bookSub[$id] = $sub;
}
$suffix = array_fill_keys(range(128493, 128530), ' (Poster)');
$suffix += array_fill_keys(array_merge(range(118847, 118853), range(137557, 137593), range(138170, 138200)), ' (Print)');

$rows = DB::table('products')->where('business_id', 1)->where('category_id', ART)
    ->whereIn('id', array_merge(array_keys($bookSub), array_keys($suffix)))->orderBy('id')
    ->get(['id', 'artist', 'name', 'category_id', 'sub_category_id']);
$undo = []; $todo = []; $n = ['book' => 0, 'poster' => 0, 'print' => 0];
foreach ($rows as $r) {
    if (isset($bookSub[$r->id])) {
        $set = ['category_id' => BOOKS, 'sub_category_id' => $bookSub[$r->id]];
        $n['book']++;
        echo "BOOK {$r->id} | {$r->artist} - {$r->name} -> Books / {$subNames[$bookSub[$r->id]]}\n";
    } else {
        if (preg_match('/\b(poster|print)\b/i', $r->name)) continue;
        $set = ['name' => trim(preg_replace('/\s+/u', ' ', $r->name)) . $suffix[$r->id]];
        $n[$suffix[$r->id] === ' (Poster)' ? 'poster' : 'print']++;
        echo "NAME {$r->id} | " . ($r->artist ?: '-') . " | {$r->name} -> {$set['name']}\n";
    }
    $todo[$r->id] = $set;
    $undo[] = (array) $r;
}
// Same print batch, but keyed in as a Michael Jackson record.
$h = DB::table('products')->where('business_id', 1)->where('id', 138192)->where('category_id', '!=', ART)->where('name', 'HOTEL ANCHOVY')
    ->first(['id', 'artist', 'name', 'category_id', 'sub_category_id']);
$framed = DB::table('categories')->where('parent_id', ART)->where('name', 'Framed Art')->whereNull('deleted_at')->value('id');
if ($h && $framed) {
    $was = DB::table('categories')->where('id', $h->category_id)->value('name');
    echo "MISFILED {$h->id} | " . ($h->artist ?: '-') . " | {$h->name} | {$was} -> Art & Photography / Framed Art, {$h->name} (Print), no artist\n";
    $todo[$h->id] = ['name' => $h->name . ' (Print)', 'artist' => null, 'category_id' => ART, 'sub_category_id' => $framed];
    $undo[] = (array) $h;
}
echo 'TOTAL ' . count($todo) . ' ' . json_encode($n) . "\n";
if (!$commit) { echo "DRY RUN: nothing written\n"; exit; }
if (!$todo) {
    // Already done in the ERP: just send them to the website again.
    $ids = array_merge(array_keys($bookSub), array_keys($suffix), [138192]);
    pushSite($ids);
    echo 'RE-PUSHED ' . count($ids) . " to website, ERP unchanged\n";
    exit;
}

$file = 'art-photo-undo-' . date('Ymd-His') . '.json';
if (!file_put_contents(storage_path('app/' . $file), json_encode($undo, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE))) { echo "Could not write undo log\n"; exit(1); }
DB::transaction(function () use ($todo) {
    foreach ($todo as $id => $set) DB::table('products')->where('id', $id)->update($set + ['updated_at' => now()]);
});
echo "WROTE " . count($todo) . " | undo log: $file\n";
pushSite(array_keys($todo));
echo "PUSHED to website\n";
