<?php

namespace App\Http\Controllers;

use App\Services\UnderpricedSealedService;
use App\Utils\BusinessUtil;
use Illuminate\Http\Request;

/**
 * /reports/underpriced-sealed: in-stock sealed items at Pico + Hollywood priced
 * under our own sales / distributor cost / what we paid / Discogs. Report only;
 * nothing here changes a price. Admin-only.
 */
class UnderpricedSealedReportController extends Controller
{
    protected $businessUtil;

    public function __construct(BusinessUtil $businessUtil)
    {
        $this->businessUtil = $businessUtil;
    }

    public function index(Request $request, UnderpricedSealedService $svc)
    {
        if (!$this->businessUtil->is_admin(auth()->user())) {
            abort(403, 'This report is admin-only.');
        }
        $business_id = (int) $request->session()->get('user.business_id');
        @set_time_limit(300);

        $locations = $svc->storeLocations($business_id);
        $categories = $svc->sealedCategories($business_id);
        $location_id = (int) $request->input('location_id') ?: null;
        $category_id = (int) $request->input('category_id') ?: null;
        $with_floor = $request->input('cd_floor') === '1';

        $data = $svc->rows($business_id, $request->input('refresh') === '1');
        $rows = UnderpricedSealedService::present($data['rows'], $location_id, $category_id, $with_floor);
        $floorOnly = 0;
        if (!$with_floor) {
            $floorOnly = count(UnderpricedSealedService::present($data['rows'], $location_id, $category_id, true)) - count($rows);
        }

        if ($request->input('export') === 'csv') {
            $fn = 'underpriced-sealed-' . date('Y-m-d') . '.csv';
            return response()->streamDownload(function () use ($rows) {
                $fh = fopen('php://output', 'w');
                fputcsv($fh, ['Store', 'Category', 'Section', 'Artist', 'Title', 'SKU', 'Qty', 'Current price', 'Suggested price', 'Gap per unit', 'Gap x qty', 'Rules', 'Evidence']);
                foreach ($rows as $r) {
                    fputcsv($fh, [$r['store'], $r['category'], $r['section'], $r['artist'], $r['name'], $r['sku'], $r['qty'] + 0,
                        number_format($r['price'], 2, '.', ''), number_format($r['suggested'], 2, '.', ''),
                        number_format($r['gap'], 2, '.', ''), number_format($r['total_gap'], 2, '.', ''),
                        implode(', ', array_column($r['hits'], 'rule')),
                        implode(' | ', array_map(function ($h) { return $h['why'] . ' -> $' . number_format($h['suggest'], 2); }, $r['hits']))]);
                }
                fclose($fh);
            }, $fn, ['Content-Type' => 'text/csv']);
        }

        $byStore = [];
        foreach ($rows as $r) {
            $byStore[$r['store']] = ($byStore[$r['store']] ?? 0) + 1;
        }

        return view('report.underpriced_sealed', [
            'rows' => $rows,
            'locations' => $locations,
            'categories' => $categories,
            'location_id' => $location_id,
            'category_id' => $category_id,
            'with_floor' => $with_floor,
            'floor_only' => $floorOnly,
            'by_store' => $byStore,
            'computed_at' => $data['computed_at'] ?? null,
            'checked' => $data['checked'] ?? 0,
            'total_gap' => array_sum(array_column($rows, 'total_gap')),
        ]);
    }
}
