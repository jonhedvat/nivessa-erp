<?php

namespace App\Http\Controllers;

use App\AccountTransaction;
use App\Business;
use App\BusinessLocation;
use App\Contact;
use App\CustomerGroup;
use App\Product;
use App\PurchaseLine;
use App\TaxRate;
use App\Transaction;
use App\User;
use App\Utils\BusinessUtil;

use App\Utils\ModuleUtil;
use App\Utils\ProductUtil;
use App\Utils\TransactionUtil;

use App\Variation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Yajra\DataTables\Facades\DataTables;
use Spatie\Activitylog\Models\Activity;
use Excel;

class PurchaseController extends Controller
{
    /**
     * All Utils instance.
     *
     */
    protected $productUtil;
    protected $transactionUtil;
    protected $moduleUtil;

    /**
     * Constructor
     *
     * @param ProductUtils $product
     * @return void
     */
    public function __construct(ProductUtil $productUtil, TransactionUtil $transactionUtil, BusinessUtil $businessUtil, ModuleUtil $moduleUtil)
    {
        $this->productUtil = $productUtil;
        $this->transactionUtil = $transactionUtil;
        $this->businessUtil = $businessUtil;
        $this->moduleUtil = $moduleUtil;

        $this->dummyPaymentLine = ['method' => 'cash', 'amount' => 0, 'note' => '', 'card_transaction_number' => '', 'card_number' => '', 'card_type' => '', 'card_holder_name' => '', 'card_month' => '', 'card_year' => '', 'card_security' => '', 'cheque_number' => '', 'bank_account_number' => '',
        'is_return' => 0, 'transaction_no' => ''];
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        if (!auth()->user()->can('purchase.view') && !auth()->user()->can('purchase.create') && !auth()->user()->can('view_own_purchase')) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = request()->session()->get('user.business_id');
        if (request()->ajax()) {
            $purchases = $this->transactionUtil->getListPurchases($business_id);

            $permitted_locations = auth()->user()->permitted_locations();
            if ($permitted_locations != 'all') {
                $purchases->whereIn('transactions.location_id', $permitted_locations);
            }

            if (!empty(request()->supplier_id)) {
                $purchases->where('contacts.id', request()->supplier_id);
            }
            if (!empty(request()->location_id)) {
                $purchases->where('transactions.location_id', request()->location_id);
            }
            if (!empty(request()->input('payment_status')) && request()->input('payment_status') != 'overdue') {
                $purchases->where('transactions.payment_status', request()->input('payment_status'));
            } elseif (request()->input('payment_status') == 'overdue') {
                $purchases->whereIn('transactions.payment_status', ['due', 'partial'])
                    ->whereNotNull('transactions.pay_term_number')
                    ->whereNotNull('transactions.pay_term_type')
                    ->whereRaw("IF(transactions.pay_term_type='days', DATE_ADD(transactions.transaction_date, INTERVAL transactions.pay_term_number DAY) < CURDATE(), DATE_ADD(transactions.transaction_date, INTERVAL transactions.pay_term_number MONTH) < CURDATE())");
            }

            if (!empty(request()->status)) {
                $purchases->where('transactions.status', request()->status);
            }

            if (!empty(request()->created_by)) {
                $purchases->where('transactions.created_by', request()->created_by);
            }

            if (!empty(request()->start_date) && !empty(request()->end_date)) {
                $start = request()->start_date;
                $end =  request()->end_date;
                $purchases->whereDate('transactions.transaction_date', '>=', $start)
                            ->whereDate('transactions.transaction_date', '<=', $end);
            }

            if (!auth()->user()->can('purchase.view') && auth()->user()->can('view_own_purchase')) {
                $purchases->where('transactions.created_by', request()->session()->get('user.id'));
            }

            $can_update_purchase_status = auth()->user()->can('purchase.update') || auth()->user()->can('purchase.update_status');

            $datatable = Datatables::of($purchases);

            if ($can_update_purchase_status) {
                $datatable->addColumn('select', function ($row) {
                    return '<input type="checkbox" class="purchase_row_select" value="' . $row->id . '">';
                });
            }

            return $datatable
                ->addColumn('action', function ($row) {
                    $html = '<div class="btn-group">
                            <button type="button" class="btn btn-info dropdown-toggle btn-xs" 
                                data-toggle="dropdown" aria-expanded="false">' .
                                __("messages.actions") .
                                '<span class="caret"></span><span class="sr-only">Toggle Dropdown
                                </span>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-left" role="menu">';

                    if (auth()->user()->can("purchase.view")) {
                        $html .= '<li><a href="#" class="print-invoice" data-href="' . action('PurchaseController@printInvoice', [$row->id]) . '"><i class="fas fa-print" aria-hidden="true"></i>'. __("messages.print") .'</a></li>';
                    }
                    if (auth()->user()->can("purchase.update")) {
                        $html .= '<li><a href="' . action('PurchaseController@edit', [$row->id]) . '"><i class="fas fa-edit"></i>' . __("messages.edit") . '</a></li>';
                    }
                    if (auth()->user()->can("purchase.delete")) {
                        $html .= '<li><a href="' . action('PurchaseController@destroy', [$row->id]) . '" class="delete-purchase"><i class="fas fa-trash"></i>' . __("messages.delete") . '</a></li>';
                    }

                    $html .= '<li><a href="' . action('LabelsController@show') . '?purchase_id=' . $row->id . '" data-toggle="tooltip" title="' . __('lang_v1.label_help') . '"><i class="fas fa-barcode"></i>' . __('barcode.labels') . '</a></li>';


                                        


                    if (auth()->user()->can("purchase.update")) {
                        $html .= '<li><a href="' . action('PurchaseReturnController@add', [$row->id]) .
                        '"><i class="fas fa-undo" aria-hidden="true" ></i>' . __("lang_v1.purchase_return") . '</a></li>';
                    }

                    if (auth()->user()->can("purchase.update") || auth()->user()->can("purchase.update_status")) {
                        $html .= '<li><a href="#" data-purchase_id="' . $row->id .
                        '" data-status="' . $row->status . '" class="update_status"><i class="fas fa-edit" aria-hidden="true" ></i>' . __("lang_v1.update_status") . '</a></li>';
                    }

                    // Add Payment — opens the standard payment modal (already on the
                    // index). Only when there's still a balance due.
                    if (auth()->user()->can("purchase.update") && $row->payment_status != 'paid') {
                        $html .= '<li><a href="' . action('TransactionPaymentController@addPayment', [$row->id]) . '" class="add_payment_modal"><i class="fas fa-money-bill-alt" aria-hidden="true"></i> ' . __("purchase.add_payment") . '</a></li>';
                    }

                    $html .=  '</ul></div>';
                    return $html;
                })
                ->removeColumn('id')
                ->editColumn('ref_no', function ($row) {
                    return !empty($row->return_exists) ? $row->ref_no . ' <small class="label bg-red label-round no-print" title="' . __('lang_v1.some_qty_returned') .'"><i class="fas fa-undo"></i></small>' : $row->ref_no;
                })
                ->editColumn(
                    'final_total',
                    '<span class="final_total" data-orig-value="{{$final_total}}">@format_currency($final_total)</span>'
                )
                ->editColumn('transaction_date', '{{@format_datetime($transaction_date)}}')
                ->editColumn('name', '@if(!empty($supplier_business_name)) {{$supplier_business_name}}, <br> @endif {{$name}}')
                ->editColumn(
                    'status',
                    '<a href="#" @if(auth()->user()->can("purchase.update") || auth()->user()->can("purchase.update_status")) class="update_status no-print" data-purchase_id="{{$id}}" data-status="{{$status}}" @endif><span class="label @transaction_status($status) status-label" data-status-name="{{__(\'lang_v1.\' . $status)}}" data-orig-value="{{$status}}">{{__(\'lang_v1.\' . $status)}}
                        </span></a>'
                )
                ->editColumn(
                    'payment_status',
                    function ($row) {
                        $payment_status = Transaction::getPaymentStatus($row);
                        return (string) view('sell.partials.payment_status', ['payment_status' => $payment_status, 'id' => $row->id, 'for_purchase' => true]);
                    }
                )
                ->addColumn('payment_due', function ($row) {
                    $due = $row->final_total - $row->amount_paid;
                    $due_html = '<strong>' . __('lang_v1.purchase') .':</strong> <span class="payment_due" data-orig-value="' . $due . '">' . $this->transactionUtil->num_f($due, true) . '</span>';

                    if (!empty($row->return_exists)) {
                        $return_due = $row->amount_return - $row->return_paid;
                        $due_html .= '<br><strong>' . __('lang_v1.purchase_return') .':</strong> <a href="' . action("TransactionPaymentController@show", [$row->return_transaction_id]) . '" class="view_purchase_return_payment_modal"><span class="purchase_return" data-orig-value="' . $return_due . '">' . $this->transactionUtil->num_f($return_due, true) . '</span></a>';
                    }
                    return $due_html;
                })
                ->setRowAttr([
                    'data-href' => function ($row) {
                        if (auth()->user()->can("purchase.view")) {
                            return  action('PurchaseController@show', [$row->id]) ;
                        } else {
                            return '';
                        }
                    }])
                ->rawColumns(['select', 'final_total', 'action', 'payment_due', 'payment_status', 'status', 'ref_no', 'name'])
                ->make(true);
        }

        $business_locations = BusinessLocation::forDropdown($business_id);
        $suppliers = Contact::suppliersDropdown($business_id, false);
        $orderStatuses = $this->productUtil->orderStatuses();
        $users = User::forDropdown($business_id, false);

        return view('purchase.index')
            ->with(compact('business_locations', 'suppliers', 'orderStatuses', 'users'));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        if (!auth()->user()->can('purchase.create')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        //Check if subscribed or not
        if (!$this->moduleUtil->isSubscribed($business_id)) {
            return $this->moduleUtil->expiredResponse();
        }

        $taxes = TaxRate::where('business_id', $business_id)
                        ->ExcludeForTaxGroup()
                        ->get();
        $orderStatuses = $this->productUtil->orderStatuses();
        $business_locations = BusinessLocation::forDropdown($business_id, false, true);
        $bl_attributes = $business_locations['attributes'];
        $business_locations = $business_locations['locations'];

        // Default purchase location to whatever store the user is currently
        // signed-in / on duty at — POS duty wins, then their assigned home
        // location. Falls back to null so the existing single-location
        // shortcut in the view still kicks in.
        $user_default_location_id = (int) (request()->session()->get('pos_duty_location_id', 0));
        if (!$user_default_location_id) {
            $user_default_location_id = (int) (request()->session()->get('user.business_location_id', 0));
        }
        $user_default_location_id = $user_default_location_id ?: null;

        $currency_details = $this->transactionUtil->purchaseCurrencyDetails($business_id);

        $default_purchase_status = null;
        if (request()->session()->get('business.enable_purchase_status') != 1) {
            $default_purchase_status = 'received';
        }

        $types = [];
        if (auth()->user()->can('supplier.create')) {
            $types['supplier'] = __('report.supplier');
        }
        if (auth()->user()->can('customer.create')) {
            $types['customer'] = __('report.customer');
        }
        if (auth()->user()->can('supplier.create') && auth()->user()->can('customer.create')) {
            $types['both'] = __('lang_v1.both_supplier_customer');
        }
        $customer_groups = CustomerGroup::forDropdown($business_id);

        $business_details = $this->businessUtil->getDetails($business_id);
        $shortcuts = json_decode($business_details->keyboard_shortcuts, true);

        $payment_line = $this->dummyPaymentLine;
        // Purchases pay vendors / suppliers — Sarah's vetted payout channels
        // are Cash, Card, Zelle, Venmo. Constrain the dropdown to those four
        // so cashiers can't pick "Advance / Cheque / Bank Transfer / Other /
        // Custom Payment X" and pollute the data. (transaction_payments.method
        // is VARCHAR since the 2020-07-09 migration so zelle/venmo just save
        // as their string values.)
        $payment_types = $this->purchasePaymentTypes();

        //Accounts
        $accounts = $this->moduleUtil->accountsDropdown($business_id, true);

        $common_settings = !empty(session('business.common_settings')) ? session('business.common_settings') : [];

        // Optional: pre-fill purchase lines from product IDs (used by bulk-send from product list)
        $from_product_ids = [];
        if (request()->has('from_products')) {
            $raw = request()->get('from_products', '');
            $from_product_ids = array_filter(array_map('intval', explode(',', $raw)));

            // A record just added to a kallax already has its one copy in
            // Discogs Warehouse; a purchase would count it twice (Sarah 2026-12-24).
            if ($from_product_ids) {
                $kallaxIds = DB::table('products as p')
                    ->join('variation_location_details as vld', 'vld.product_id', '=', 'p.id')
                    ->join('business_locations as bl', 'bl.id', '=', 'vld.location_id')
                    ->where('p.business_id', $business_id)
                    ->whereIn('p.id', $from_product_ids)
                    ->where('p.created_at', '>=', \Carbon::now()->subDay())
                    ->whereRaw("COALESCE(p.listing_location, '') <> ''")
                    ->where('bl.name', 'like', '%Discogs%')
                    ->where('vld.qty_available', '>', 0)
                    ->pluck('p.id')->map(function ($i) { return (int) $i; })->all();
                $from_product_ids = array_values(array_diff($from_product_ids, $kallaxIds));
            }
        }

        return view('purchase.create')
            ->with(compact('taxes', 'orderStatuses', 'business_locations', 'currency_details', 'default_purchase_status', 'customer_groups', 'types', 'shortcuts', 'payment_line', 'payment_types', 'accounts', 'bl_attributes', 'common_settings', 'from_product_ids', 'user_default_location_id'));
    }

    /**
     * Payment methods allowed on the purchase create / edit forms.
     * Sarah locked this list down to Cash / Card / Zelle / Venmo on
     * 2026-05-19 — the default Util::payment_types() set (Advance,
     * Cheque, Bank Transfer, Other, Custom Payment 1-7) was confusing
     * cashiers and producing junk transaction_payments rows. The
     * transaction_payments.method column has been VARCHAR since the
     * 2020-07-09 migration so 'zelle' / 'venmo' save as-is.
     */
    /**
     * Lines whose product came from a buy paid in store credit may be $0
     * (no cash went out). Overrides the wildcard "> $0" rule per line.
     */
    private function creditBuyPriceRules(Request $request)
    {
        $lines = $request->input('purchases', []);
        if (!is_array($lines) || !$lines) {
            return [];
        }
        $credit = \App\BuyCustomerOffer::creditBuyProductIds(array_column($lines, 'product_id'));
        $rules = [];
        foreach ($lines as $idx => $line) {
            if (in_array((int) ($line['product_id'] ?? 0), $credit, true)) {
                foreach (['purchase_price', 'pp_without_discount', 'purchase_price_inc_tax'] as $f) {
                    $rules['purchases.' . $idx . '.' . $f] = 'nullable|numeric|min:0';
                }
            }
        }
        return $rules;
    }

    private function purchasePaymentTypes()
    {
        return [
            'cash'  => 'Cash',
            'card'  => 'Card',
            'zelle' => 'Zelle',
            'venmo' => 'Venmo',
        ];
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        if (!auth()->user()->can('purchase.create')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = $request->session()->get('user.business_id');

            //Check if subscribed or not
            if (!$this->moduleUtil->isSubscribed($business_id)) {
                return $this->moduleUtil->expiredResponse(action('PurchaseController@index'));
            }

            $transaction_data = $request->only([ 'ref_no', 'status', 'contact_id', 'transaction_date', 'total_before_tax', 'location_id','discount_type', 'discount_amount','tax_id', 'tax_amount', 'shipping_details', 'shipping_charges', 'final_total', 'additional_notes', 'exchange_rate', 'pay_term_number', 'pay_term_type', 'purchase_order_ids']);

            $exchange_rate = $transaction_data['exchange_rate'];

            //Reverse exchange rate and save it.
            //$transaction_data['exchange_rate'] = $transaction_data['exchange_rate'];

            //TODO: Check for "Undefined index: total_before_tax" issue
            //Adding temporary fix by validating
            // Sarah's rule: purchase price must be > 0 everywhere unless the
            // purchase is explicitly flagged as donated. Bare min:0 used to
            // allow phantom $0 lines; min:0.01 closes that.
            // Strip thousand separators from line prices BEFORE validate —
            // the form submits formatted values like "1,234.56" which fail
            // `numeric` until the commas are removed. (num_uf below handles
            // it later, but validate runs first.)
            $purchases_input = $request->input('purchases', []);
            if (is_array($purchases_input)) {
                foreach ($purchases_input as $idx => $line) {
                    foreach (['purchase_price', 'pp_without_discount', 'purchase_price_inc_tax'] as $field) {
                        if (isset($line[$field]) && is_string($line[$field])) {
                            $purchases_input[$idx][$field] = str_replace(',', '', $line[$field]);
                        }
                    }
                }
                $request->merge(['purchases' => $purchases_input]);
            }
            $is_donated = filter_var($request->input('is_donated'), FILTER_VALIDATE_BOOLEAN);
            $price_rule = $is_donated ? 'nullable|numeric|min:0' : 'required|numeric|min:0.01';
            $request->validate([
                'status' => 'required',
                'contact_id' => 'required',
                'transaction_date' => 'required',
                'total_before_tax' => 'required',
                'location_id' => 'required',
                'final_total' => 'required',
                'document' => 'file|max:'. (config('constants.document_size_limit') / 1000),
                // Backstop for the HTML5 `required` on the purchase_price /
                // pp_without_discount / purchase_price_inc_tax inputs. Sarah
                // asked to make purchase price mandatory at save time (2026-05-19).
                // The "Items were donated" checkbox relaxes this to nullable
                // so genuinely free stock can still be received.
                'purchases'   => 'required|array|min:1',
                'purchases.*.purchase_price' => $price_rule,
                'purchases.*.pp_without_discount' => $price_rule,
                'purchases.*.purchase_price_inc_tax' => $price_rule,
            ] + $this->creditBuyPriceRules($request), [
                'purchases.*.purchase_price.required' => 'Purchase price is required on every line. Check "These items were donated" if this is free stock.',
                'purchases.*.pp_without_discount.required' => 'Purchase price is required on every line. Check "These items were donated" if this is free stock.',
                'purchases.*.purchase_price_inc_tax.required' => 'Purchase price (incl. tax) is required on every line. Check "These items were donated" if this is free stock.',
                'purchases.*.purchase_price.min' => 'Purchase price must be greater than $0. Check "These items were donated" for free stock.',
                'purchases.*.pp_without_discount.min' => 'Purchase price must be greater than $0. Check "These items were donated" for free stock.',
                'purchases.*.purchase_price_inc_tax.min' => 'Purchase price (incl. tax) must be greater than $0. Check "These items were donated" for free stock.',
            ]);

            // Tag donated purchases in additional_notes so the [DONATED]
            // marker is searchable in reports and the edit form can recall it.
            // $transaction_data was populated above (line ~295) BEFORE this
            // block, so we have to update both it and the request.
            if ($is_donated) {
                $note = (string) $request->input('additional_notes', '');
                if (strpos($note, '[DONATED]') === false) {
                    $tagged = trim('[DONATED] ' . $note);
                    $request->merge(['additional_notes' => $tagged]);
                    $transaction_data['additional_notes'] = $tagged;
                }
            }

            // Double-receive guard (soft): the form already showed the flag
            // when this looks like a box we have; record it on the purchase.
            $transaction_data['additional_notes'] = $this->duplicateNote($request, $business_id, null, null, $transaction_data['additional_notes'] ?? '');

            $user_id = $request->session()->get('user.id');
            $enable_product_editing = $request->session()->get('business.enable_editing_product_from_purchase');

            //Update business exchange rate.
            Business::update_business($business_id, ['p_exchange_rate' => ($transaction_data['exchange_rate'])]);

            $currency_details = $this->transactionUtil->purchaseCurrencyDetails($business_id);

            //unformat input values
            $transaction_data['total_before_tax'] = $this->productUtil->num_uf($transaction_data['total_before_tax'], $currency_details)*$exchange_rate;

            // If discount type is fixed them multiply by exchange rate, else don't
            if ($transaction_data['discount_type'] == 'fixed') {
                $transaction_data['discount_amount'] = $this->productUtil->num_uf($transaction_data['discount_amount'], $currency_details)*$exchange_rate;
            } elseif ($transaction_data['discount_type'] == 'percentage') {
                $transaction_data['discount_amount'] = $this->productUtil->num_uf($transaction_data['discount_amount'], $currency_details);
            } else {
                $transaction_data['discount_amount'] = 0;
            }

            $transaction_data['tax_amount'] = $this->productUtil->num_uf($transaction_data['tax_amount'], $currency_details)*$exchange_rate;
            $transaction_data['shipping_charges'] = $this->productUtil->num_uf($transaction_data['shipping_charges'], $currency_details)*$exchange_rate;
            $transaction_data['final_total'] = $this->productUtil->num_uf($transaction_data['final_total'], $currency_details)*$exchange_rate;

            $transaction_data['business_id'] = $business_id;
            $transaction_data['created_by'] = $user_id;
            $transaction_data['type'] = 'purchase';
            $transaction_data['payment_status'] = 'due';
            $transaction_data['transaction_date'] = $this->productUtil->uf_date($transaction_data['transaction_date'], true);

            //upload document
            $transaction_data['document'] = $this->transactionUtil->uploadFile($request, 'document', 'documents');

            $transaction_data['custom_field_1'] = $request->input('custom_field_1', null);
            $transaction_data['custom_field_2'] = $request->input('custom_field_2', null);
            $transaction_data['custom_field_3'] = $request->input('custom_field_3', null);
            $transaction_data['custom_field_4'] = $request->input('custom_field_4', null);

            $transaction_data['shipping_custom_field_1'] = $request->input('shipping_custom_field_1', null);
            $transaction_data['shipping_custom_field_2'] = $request->input('shipping_custom_field_2', null);
            $transaction_data['shipping_custom_field_3'] = $request->input('shipping_custom_field_3', null);
            $transaction_data['shipping_custom_field_4'] = $request->input('shipping_custom_field_4', null);
            $transaction_data['shipping_custom_field_5'] = $request->input('shipping_custom_field_5', null);

            if ($request->input('additional_expense_value_1') != '') {
                $transaction_data['additional_expense_key_1'] = $request->input('additional_expense_key_1');
                $transaction_data['additional_expense_value_1'] = $this->productUtil->num_uf($request->input('additional_expense_value_1'), $currency_details)*$exchange_rate;
            }

            if ($request->input('additional_expense_value_2') != '') {
                $transaction_data['additional_expense_key_2'] = $request->input('additional_expense_key_2');
                $transaction_data['additional_expense_value_2'] = $this->productUtil->num_uf($request->input('additional_expense_value_2'), $currency_details)*$exchange_rate;
            }

            if ($request->input('additional_expense_value_3') != '') {
                $transaction_data['additional_expense_key_3'] = $request->input('additional_expense_key_3');
                $transaction_data['additional_expense_value_3'] = $this->productUtil->num_uf($request->input('additional_expense_value_3'), $currency_details)*$exchange_rate;
            }

            if ($request->input('additional_expense_value_4') != '') {
                $transaction_data['additional_expense_key_4'] = $request->input('additional_expense_key_4');
                $transaction_data['additional_expense_value_4'] = $this->productUtil->num_uf($request->input('additional_expense_value_4'), $currency_details)*$exchange_rate;
            }
            
            // Duplicate-entry guard (Sarah 2026-06-20): purchases are typed in by
            // hand and the same order sometimes gets entered twice (e.g. AMS
            // PO2026/3850 & 3851, both $792). Block an exact repeat — same store,
            // supplier, day and total — saved in the last 10 minutes, which is the
            // double-submit / re-type pattern. The window self-clears, so a
            // genuinely separate identical order can be saved by waiting briefly.
            $dupeExisting = Transaction::where('business_id', $business_id)
                ->where('type', 'purchase')
                ->where('location_id', $transaction_data['location_id'])
                ->where('contact_id', $transaction_data['contact_id'])
                ->whereDate('transaction_date', \Carbon::parse($transaction_data['transaction_date'])->format('Y-m-d'))
                ->whereRaw('ABS(final_total - ?) < 0.01', [(float) $transaction_data['final_total']])
                ->where('created_at', '>=', \Carbon::now()->subMinutes(10))
                ->orderBy('id', 'desc')
                ->first();
            if (!empty($dupeExisting)) {
                return redirect('purchases')->with('status', [
                    'success' => 0,
                    'msg' => 'Looks like a duplicate of ' . ($dupeExisting->ref_no ?: ('#' . $dupeExisting->id))
                        . ' — same supplier, store, day and amount ($' . number_format((float) $transaction_data['final_total'], 2)
                        . ') was saved minutes ago, so this one was NOT created. If it is a separate order, wait a moment and save again.',
                ]);
            }

            DB::beginTransaction();

            //Update reference count
            $ref_count = $this->productUtil->setAndGetReferenceCount($transaction_data['type']);
            //Generate reference number
            if (empty($transaction_data['ref_no'])) {
                $transaction_data['ref_no'] = $this->productUtil->generateReferenceNumber($transaction_data['type'], $ref_count);
            }

            $transaction = Transaction::create($transaction_data);
            
            $purchase_lines = [];
            $purchases = $request->input('purchases');

            $this->productUtil->createOrUpdatePurchaseLines($transaction, $purchases, $currency_details, $enable_product_editing);

            //Add Purchase payments
            $this->transactionUtil->createOrUpdatePaymentLines($transaction, $request->input('payment'));

            //update payment status
            $this->transactionUtil->updatePaymentStatus($transaction->id, $transaction->final_total);

            if (!empty($transaction->purchase_order_ids)) {
                $this->transactionUtil->updatePurchaseOrderStatus($transaction->purchase_order_ids);
            }
            
            //Adjust stock over selling if found
            $this->productUtil->adjustStockOverSelling($transaction);

            // Update product purchase dates
            if ($transaction->status == 'received') {
                $this->updateProductPurchaseDates($transaction);
            }

            // AMS special orders: remember the AMS order # on this purchase, and
            // if it landed as received, auto-notify any customers waiting on it.
            // Fully isolated — never let it break the purchase save.
            try {
                \App\Services\AmsPurchaseOrders::put($business_id, $transaction->id, $request->input('ams_order_number'));
                if ($transaction->status == 'received') {
                    \App\Services\AmsArrivalNotifier::handlePurchaseReceived($business_id, $transaction);
                }
            } catch (\Throwable $e) {
                \Log::warning('AMS purchase hook (store) failed: ' . $e->getMessage());
            }

            $this->transactionUtil->activityLog($transaction, 'added');

            DB::commit();

            $output = ['success' => 1,
                            'msg' => __('purchase.purchase_add_success')
                        ];

            // Floor reminder + "meant to edit an existing one?" popup on the
            // next page (layouts/partials/listing_check_modal).
            $listingCheck = \App\Services\ListingCheck::forPurchase($transaction, auth()->id());
            if ($listingCheck) {
                $request->session()->flash('listing_check', $listingCheck);
            }
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Let Laravel render validation errors back to the form. The
            // generic Exception catch below was previously swallowing these
            // (silently sending "something went wrong" to /purchases), which
            // is why $0 line prices appeared to "proceed" — they didn't, but
            // the user never saw why. (Sarah 2026-05-19)
            try { DB::rollBack(); } catch (\Throwable $tx) {}
            throw $e;
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());

            $output = ['success' => 0,
                            'msg' => __('messages.something_went_wrong')
                        ];
        }

        if (!empty($output['success']) && $request->input('save_action') == 'print_labels' && !empty($transaction)) {
            return redirect()
                ->route('labels.show', ['purchase_id' => $transaction->id])
                ->with('status', $output);
        }

        return redirect('purchases')->with('status', $output);
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        // if (!auth()->user()->can('purchase.view')) {
        //     abort(403, 'Unauthorized action.');
        // }

        $business_id = request()->session()->get('user.business_id');
        $taxes = TaxRate::where('business_id', $business_id)
                            ->pluck('name', 'id');
        $purchase = Transaction::where('business_id', $business_id)
                                ->where('id', $id)
                                ->with(
                                    'contact',
                                    'purchase_lines',
                                    'purchase_lines.product',
                                    'purchase_lines.product.unit',
                                    'purchase_lines.product.second_unit',
                                    'purchase_lines.variations',
                                    'purchase_lines.variations.product_variation',
                                    'purchase_lines.sub_unit',
                                    'location',
                                    'payment_lines',
                                    'tax'
                                )
                                ->firstOrFail();

        foreach ($purchase->purchase_lines as $key => $value) {
            if (!empty($value->sub_unit_id)) {
                $formated_purchase_line = $this->productUtil->changePurchaseLineUnit($value, $business_id);
                $purchase->purchase_lines[$key] = $formated_purchase_line;
            }
        }
        
        // Constrained to Cash/Card/Zelle/Venmo on the purchase edit form too.
        $payment_methods = $this->purchasePaymentTypes();

        $purchase_taxes = [];
        if (!empty($purchase->tax)) {
            if ($purchase->tax->is_tax_group) {
                $purchase_taxes = $this->transactionUtil->sumGroupTaxDetails($this->transactionUtil->groupTaxDetails($purchase->tax, $purchase->tax_amount));
            } else {
                $purchase_taxes[$purchase->tax->name] = $purchase->tax_amount;
            }
        }

        //Purchase orders
        $purchase_order_nos = '';
        $purchase_order_dates = '';
        if (!empty($purchase->purchase_order_ids)) {
            $purchase_orders = Transaction::find($purchase->purchase_order_ids);

            $purchase_order_nos = implode(', ', $purchase_orders->pluck('ref_no')->toArray());
            $order_dates = [];
            foreach ($purchase_orders as $purchase_order) {
                $order_dates[] = $this->transactionUtil->format_date($purchase_order->transaction_date, true);
            }
            $purchase_order_dates = implode(', ', $order_dates);
        }

        $activities = Activity::forSubject($purchase)
           ->with(['causer', 'subject'])
           ->latest()
           ->get();

        $statuses = $this->productUtil->orderStatuses();

        // Popups load this by ajax; opened as a link it needs a full page.
        return view(request()->ajax() ? 'purchase.show' : 'purchase.show_page')
                ->with(compact('taxes', 'purchase', 'payment_methods', 'purchase_taxes', 'activities', 'statuses', 'purchase_order_nos', 'purchase_order_dates'));
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        if (!auth()->user()->can('purchase.update')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        //Check if subscribed or not
        if (!$this->moduleUtil->isSubscribed($business_id)) {
            return $this->moduleUtil->expiredResponse(action('PurchaseController@index'));
        }

        //Check if the transaction can be edited or not.
        $edit_days = request()->session()->get('business.transaction_edit_days');
        if (!$this->transactionUtil->canBeEdited($id, $edit_days)) {
            return back()
                ->with('status', ['success' => 0,
                    'msg' => __('messages.transaction_edit_not_allowed', ['days' => $edit_days])]);
        }

        //Check if return exist then not allowed
        if ($this->transactionUtil->isReturnExist($id)) {
            return back()->with('status', ['success' => 0,
                    'msg' => __('lang_v1.return_exist')]);
        }

        $business = Business::find($business_id);

        $currency_details = $this->transactionUtil->purchaseCurrencyDetails($business_id);

        $taxes = TaxRate::where('business_id', $business_id)
                            ->ExcludeForTaxGroup()
                            ->get();
        $purchase = Transaction::where('business_id', $business_id)
                    ->where('id', $id)
                    ->with(
                        'contact',
                        'purchase_lines',
                        'purchase_lines.product',
                        'purchase_lines.product.unit',
                        'purchase_lines.product.second_unit',
                        //'purchase_lines.product.unit.sub_units',
                        'purchase_lines.variations',
                        'purchase_lines.variations.product_variation',
                        'location',
                        'purchase_lines.sub_unit',
                        'purchase_lines.purchase_order_line'
                    )
                    ->first();
        
        foreach ($purchase->purchase_lines as $key => $value) {
            if (!empty($value->sub_unit_id)) {
                $formated_purchase_line = $this->productUtil->changePurchaseLineUnit($value, $business_id);
                $purchase->purchase_lines[$key] = $formated_purchase_line;
            }
        }
        
        $orderStatuses = $this->productUtil->orderStatuses();

        $business_locations = BusinessLocation::forDropdown($business_id);

        $default_purchase_status = null;
        if (request()->session()->get('business.enable_purchase_status') != 1) {
            $default_purchase_status = 'received';
        }

        $types = [];
        if (auth()->user()->can('supplier.create')) {
            $types['supplier'] = __('report.supplier');
        }
        if (auth()->user()->can('customer.create')) {
            $types['customer'] = __('report.customer');
        }
        if (auth()->user()->can('supplier.create') && auth()->user()->can('customer.create')) {
            $types['both'] = __('lang_v1.both_supplier_customer');
        }
        $customer_groups = CustomerGroup::forDropdown($business_id);

        $business_details = $this->businessUtil->getDetails($business_id);
        $shortcuts = json_decode($business_details->keyboard_shortcuts, true);

        $common_settings = !empty(session('business.common_settings')) ? session('business.common_settings') : [];

        $purchase_orders = null;
        if(!empty($common_settings['enable_purchase_order'])) {
            $purchase_orders = Transaction::where('business_id', $business_id)
                                        ->where('type', 'purchase_order')
                                        ->where('contact_id', $purchase->contact_id)
                                        ->where( function($q) use($purchase){
                                            $q->where('status', '!=', 'completed');

                                            if (!empty($purchase->purchase_order_ids)) {
                                                $q->orWhereIn('id', $purchase->purchase_order_ids);
                                            }
                                        })
                                        ->pluck('ref_no', 'id');
        }

        return view('purchase.edit')
            ->with(compact(
                'taxes',
                'purchase',
                'orderStatuses',
                'business_locations',
                'business',
                'currency_details',
                'default_purchase_status',
                'customer_groups',
                'types',
                'shortcuts',
                'purchase_orders',
                'common_settings'
            ));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        if (!auth()->user()->can('purchase.update')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $transaction = Transaction::findOrFail($id);

            //Validate document size + line-item purchase prices.
            // Sarah's rule: purchase price must be > 0 everywhere unless the
            // purchase is explicitly flagged as donated. Bare min:0 used to
            // allow phantom $0 lines; min:0.01 closes that.
            // Strip thousand separators ("1,234.56" → "1234.56") so numeric/min pass.
            $purchases_input = $request->input('purchases', []);
            if (is_array($purchases_input)) {
                foreach ($purchases_input as $idx => $line) {
                    foreach (['purchase_price', 'pp_without_discount', 'purchase_price_inc_tax'] as $field) {
                        if (isset($line[$field]) && is_string($line[$field])) {
                            $purchases_input[$idx][$field] = str_replace(',', '', $line[$field]);
                        }
                    }
                }
                $request->merge(['purchases' => $purchases_input]);
            }
            $is_donated = filter_var($request->input('is_donated'), FILTER_VALIDATE_BOOLEAN);
            $price_rule = $is_donated ? 'nullable|numeric|min:0' : 'required|numeric|min:0.01';
            $request->validate([
                'document' => 'file|max:'. (config('constants.document_size_limit') / 1000),
                'purchases'   => 'required|array|min:1',
                'purchases.*.purchase_price' => $price_rule,
                'purchases.*.pp_without_discount' => $price_rule,
                'purchases.*.purchase_price_inc_tax' => $price_rule,
            ] + $this->creditBuyPriceRules($request), [
                'purchases.*.purchase_price.required' => 'Purchase price is required on every line. Check "These items were donated" if this is free stock.',
                'purchases.*.pp_without_discount.required' => 'Purchase price is required on every line. Check "These items were donated" if this is free stock.',
                'purchases.*.purchase_price_inc_tax.required' => 'Purchase price (incl. tax) is required on every line. Check "These items were donated" if this is free stock.',
                'purchases.*.purchase_price.min' => 'Purchase price must be greater than $0. Check "These items were donated" for free stock.',
                'purchases.*.pp_without_discount.min' => 'Purchase price must be greater than $0. Check "These items were donated" for free stock.',
                'purchases.*.purchase_price_inc_tax.min' => 'Purchase price (incl. tax) must be greater than $0. Check "These items were donated" for free stock.',
            ]);

            // Tag / untag donated purchases in additional_notes so the marker
            // is searchable in reports and the edit form can recall it.
            $note = (string) $request->input('additional_notes', '');
            $has_tag = strpos($note, '[DONATED]') !== false;
            if ($is_donated && !$has_tag) {
                $request->merge(['additional_notes' => trim('[DONATED] ' . $note)]);
            } elseif (!$is_donated && $has_tag) {
                $stripped = trim(preg_replace('/\[DONATED\]\s*/', '', $note));
                $request->merge(['additional_notes' => $stripped]);
            }

            $transaction = Transaction::findOrFail($id);
            $before_status = $transaction->status;
            $business_id = request()->session()->get('user.business_id');
            $enable_product_editing = $request->session()->get('business.enable_editing_product_from_purchase');

            $transaction_before = $transaction->replicate();

            $currency_details = $this->transactionUtil->purchaseCurrencyDetails($business_id);

            $update_data = $request->only([ 'ref_no', 'status', 'contact_id', 'location_id',
                            'transaction_date', 'total_before_tax',
                            'discount_type', 'discount_amount', 'tax_id',
                            'tax_amount', 'shipping_details',
                            'shipping_charges', 'final_total',
                            'additional_notes', 'exchange_rate', 'pay_term_number', 'pay_term_type', 'purchase_order_ids']);

            $update_data['additional_notes'] = $this->duplicateNote($request, $business_id, $id, $before_status, $update_data['additional_notes'] ?? '');

            $exchange_rate = $update_data['exchange_rate'];

            //Reverse exchage rate and save
            //$update_data['exchange_rate'] = number_format(1 / $update_data['exchange_rate'], 2);

            $update_data['transaction_date'] = $this->productUtil->uf_date($update_data['transaction_date'], true);

            //unformat input values
            $update_data['total_before_tax'] = $this->productUtil->num_uf($update_data['total_before_tax'], $currency_details) * $exchange_rate;

            // If discount type is fixed them multiply by exchange rate, else don't
            if ($update_data['discount_type'] == 'fixed') {
                $update_data['discount_amount'] = $this->productUtil->num_uf($update_data['discount_amount'], $currency_details) * $exchange_rate;
            } elseif ($update_data['discount_type'] == 'percentage') {
                $update_data['discount_amount'] = $this->productUtil->num_uf($update_data['discount_amount'], $currency_details);
            } else {
                $update_data['discount_amount'] = 0;
            }

            $update_data['tax_amount'] = $this->productUtil->num_uf($update_data['tax_amount'], $currency_details) * $exchange_rate;
            $update_data['shipping_charges'] = $this->productUtil->num_uf($update_data['shipping_charges'], $currency_details) * $exchange_rate;
            $update_data['final_total'] = $this->productUtil->num_uf($update_data['final_total'], $currency_details) * $exchange_rate;
            //unformat input values ends

            $update_data['custom_field_1'] = $request->input('custom_field_1', null);
            $update_data['custom_field_2'] = $request->input('custom_field_2', null);
            $update_data['custom_field_3'] = $request->input('custom_field_3', null);
            $update_data['custom_field_4'] = $request->input('custom_field_4', null);

            $update_data['shipping_custom_field_1'] = $request->input('shipping_custom_field_1', null);
            $update_data['shipping_custom_field_2'] = $request->input('shipping_custom_field_2', null);
            $update_data['shipping_custom_field_3'] = $request->input('shipping_custom_field_3', null);
            $update_data['shipping_custom_field_4'] = $request->input('shipping_custom_field_4', null);
            $update_data['shipping_custom_field_5'] = $request->input('shipping_custom_field_5', null);

            //upload document
            $document_name = $this->transactionUtil->uploadFile($request, 'document', 'documents');
            if (!empty($document_name)) {
                $update_data['document'] = $document_name;
            }

            $purchase_order_ids = $transaction->purchase_order_ids ?? [];

            $update_data['additional_expense_key_1'] = $request->input('additional_expense_key_1');
            $update_data['additional_expense_key_2'] = $request->input('additional_expense_key_2');
            $update_data['additional_expense_key_3'] = $request->input('additional_expense_key_3');
            $update_data['additional_expense_key_4'] = $request->input('additional_expense_key_4');

            $update_data['additional_expense_value_1'] = $request->input('additional_expense_value_1') != '' ? $this->productUtil->num_uf($request->input('additional_expense_value_1'), $currency_details) * $exchange_rate : 0;
            $update_data['additional_expense_value_2'] = $request->input('additional_expense_value_2') != '' ? $this->productUtil->num_uf($request->input('additional_expense_value_2'), $currency_details) * $exchange_rate: 0;
            $update_data['additional_expense_value_3'] = $request->input('additional_expense_value_3') != '' ? $this->productUtil->num_uf($request->input('additional_expense_value_3'), $currency_details) * $exchange_rate : 0;
            $update_data['additional_expense_value_4'] = $request->input('additional_expense_value_4') != '' ? $this->productUtil->num_uf($request->input('additional_expense_value_4'), $currency_details) * $exchange_rate : 0;

            DB::beginTransaction();

            //If the purchase location was corrected, move already-received stock
            //from the old location to the new one before lines are re-saved.
            //($transaction->location_id is still the old value until update() runs.)
            $old_location_id = $transaction->location_id;
            $new_location_id = $update_data['location_id'] ?? $old_location_id;
            if (!empty($new_location_id) && $new_location_id != $old_location_id && $before_status == 'received') {
                foreach ($transaction->purchase_lines()->get() as $existing_line) {
                    $this->productUtil->decreaseProductQuantity(
                        $existing_line->product_id,
                        $existing_line->variation_id,
                        $old_location_id,
                        $existing_line->quantity
                    );
                    $this->productUtil->updateProductQuantity(
                        $new_location_id,
                        $existing_line->product_id,
                        $existing_line->variation_id,
                        $existing_line->quantity,
                        0,
                        null,
                        false
                    );
                }
            }

            //update transaction
            $transaction->update($update_data);

            //Update transaction payment status
            $payment_status = $this->transactionUtil->updatePaymentStatus($transaction->id);
            $transaction->payment_status = $payment_status;

            $purchases = $request->input('purchases');

            $delete_purchase_lines = $this->productUtil->createOrUpdatePurchaseLines($transaction, $purchases, $currency_details, $enable_product_editing, $before_status);

            //Update mapping of purchase & Sell.
            $this->transactionUtil->adjustMappingPurchaseSellAfterEditingPurchase($before_status, $transaction, $delete_purchase_lines);

            //Adjust stock over selling if found
            $this->productUtil->adjustStockOverSelling($transaction);

            // Update product purchase dates if status changed to received
            if ($transaction->status == 'received' && $before_status != 'received') {
                $this->updateProductPurchaseDates($transaction);
            }

            // AMS special orders: keep the AMS order # in sync, and the moment
            // this purchase transitions into 'received', auto-notify any
            // customers waiting on that order #. Isolated from the save.
            try {
                \App\Services\AmsPurchaseOrders::put($business_id, $transaction->id, $request->input('ams_order_number'));
                if ($transaction->status == 'received' && $before_status != 'received') {
                    \App\Services\AmsArrivalNotifier::handlePurchaseReceived($business_id, $transaction);
                }
            } catch (\Throwable $e) {
                \Log::warning('AMS purchase hook (update) failed: ' . $e->getMessage());
            }

            $new_purchase_order_ids = $transaction->purchase_order_ids ?? [];
            $purchase_order_ids = array_merge($purchase_order_ids, $new_purchase_order_ids);
            if (!empty($purchase_order_ids)) {
                $this->transactionUtil->updatePurchaseOrderStatus($purchase_order_ids);
            }

            $this->transactionUtil->activityLog($transaction, 'edited', $transaction_before);

            DB::commit();

            // Goes in their shift note as "Arrived" (never throws).
            if ($transaction->status == 'received' && $before_status != 'received') {
                $from = DB::table('contacts')->where('id', $transaction->contact_id)->first(['name', 'supplier_business_name']);
                \App\Services\InventoryShiftNote::log('received', (int) $business_id, (int) auth()->id(), [
                    'purchase_id' => (int) $transaction->id,
                    'name' => mb_substr($from ? (trim((string) $from->supplier_business_name) ?: trim((string) $from->name)) : '', 0, 60),
                ]);
            }

            $output = ['success' => 1,
                            'msg' => __('purchase.purchase_update_success')
                        ];
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Let Laravel render validation errors back to the form (Sarah 2026-05-19).
            try { DB::rollBack(); } catch (\Throwable $tx) {}
            throw $e;
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());

            $output = ['success' => 0,
                            'msg' => $e->getMessage()
                        ];
            return back()->with('status', $output);
        }

        return redirect('purchases')->with('status', $output);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        if (!auth()->user()->can('purchase.delete')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            if (request()->ajax()) {
                $business_id = request()->session()->get('user.business_id');

                //Check if return exist then not allowed
                if ($this->transactionUtil->isReturnExist($id)) {
                    $output = [
                        'success' => false,
                        'msg' => __('lang_v1.return_exist')
                    ];
                    return $output;
                }
        
                $transaction = Transaction::where('id', $id)
                                ->where('business_id', $business_id)
                                ->with(['purchase_lines'])
                                ->first();

                //Check if lot numbers from the purchase is selected in sale
                if (request()->session()->get('business.enable_lot_number') == 1 && $this->transactionUtil->isLotUsed($transaction)) {
                    $output = [
                        'success' => false,
                        'msg' => __('lang_v1.lot_numbers_are_used_in_sale')
                    ];
                    return $output;
                }
                
                $delete_purchase_lines = $transaction->purchase_lines;
                DB::beginTransaction();

                $log_properities = [
                    'id' => $transaction->id,
                    'ref_no' => $transaction->ref_no
                ];
                $this->transactionUtil->activityLog($transaction, 'purchase_deleted', $log_properities);

                $transaction_status = $transaction->status;
                if ($transaction_status != 'received') {
                    $transaction->delete();
                } else {
                    //Delete purchase lines first
                    $delete_purchase_line_ids = [];
                    foreach ($delete_purchase_lines as $purchase_line) {
                        $delete_purchase_line_ids[] = $purchase_line->id;
                        $this->productUtil->decreaseProductQuantity(
                            $purchase_line->product_id,
                            $purchase_line->variation_id,
                            $transaction->location_id,
                            $purchase_line->quantity
                        );
                    }
                    PurchaseLine::where('transaction_id', $transaction->id)
                                ->whereIn('id', $delete_purchase_line_ids)
                                ->delete();

                    //Update mapping of purchase & Sell.
                    $this->transactionUtil->adjustMappingPurchaseSellAfterEditingPurchase($transaction_status, $transaction, $delete_purchase_lines);
                }

                //Delete Transaction
                $transaction->delete();

                //Delete account transactions
                AccountTransaction::where('transaction_id', $id)->delete();

                DB::commit();

                $output = ['success' => true,
                            'msg' => __('lang_v1.purchase_delete_success')
                        ];
            }
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
            
            $output = ['success' => false,
                            'msg' => $e->getMessage()
                        ];
        }

        return $output;
    }
    
    /**
     * Retrieves supliers list.
     *
     * @return \Illuminate\Http\Response
     */
    public function getSuppliers()
    {
        if (request()->ajax()) {
            $term = request()->q;
            if (empty($term)) {
                return json_encode([]);
            }

            $business_id = request()->session()->get('user.business_id');
            $user_id = request()->session()->get('user.id');

            $query = Contact::where('business_id', $business_id)
                            ->active();

            $suppliers = $query->where(function ($query) use ($term) {
                $query->where('name', 'like', '%' . $term .'%')
                                ->orWhere('supplier_business_name', 'like', '%' . $term .'%')
                                ->orWhere('contacts.contact_id', 'like', '%' . $term .'%');
            })
                        ->select(
                            'contacts.id', 
                            DB::raw('IF(name="", supplier_business_name, name) as text'), 
                            'supplier_business_name as business_name', 
                            'contacts.mobile',
                            'contacts.address_line_1',
                            'contacts.address_line_2',
                            'contacts.city',
                            'contacts.state',
                            'contacts.country',
                            'contacts.zip_code',
                            'contacts.contact_id', 
                            'contacts.pay_term_type', 
                            'contacts.pay_term_number', 
                            'contacts.balance'
                        )
                        ->onlySuppliers()
                        ->get();
            return json_encode($suppliers);
        }
    }

    /**
     * Retrieves products list.
     *
     * @return \Illuminate\Http\Response
     */
    public function getProducts()
    {
        if (request()->ajax()) {
            $term = request()->term;

            $check_enable_stock = true;
            if (isset(request()->check_enable_stock)) {
                $check_enable_stock = filter_var(request()->check_enable_stock, FILTER_VALIDATE_BOOLEAN);
            }

            $only_variations = false;
            if (isset(request()->only_variations)) {
                $only_variations = filter_var(request()->only_variations, FILTER_VALIDATE_BOOLEAN);
            }

            if (empty($term)) {
                return json_encode([]);
            }

            $business_id = request()->session()->get('user.business_id');
            $q = Product::leftJoin(
                'variations',
                'products.id',
                '=',
                'variations.product_id'
            )->leftJoin(
                'categories',
                'products.category_id',
                '=',
                'categories.id'
            )
                ->where(function ($query) use ($term) {
                    // Split search term into words
                    $searchTerms = explode(' ', $term);
                    
                    $query->where(function($q) use ($searchTerms) {
                        foreach($searchTerms as $term) {
                            $q->where('products.name', 'like', '%' . $term . '%');
                        }
                    });
                    
                    $query->orWhere('sku', 'like', '%' . $term .'%');
                    $query->orWhere('sub_sku', 'like', '%' . $term .'%');
                    $query->orWhere('products.artist', 'like', '%' . $term .'%');
                })
                ->active()
                ->where('products.business_id', $business_id)
                ->whereNull('variations.deleted_at')
                ->select(
                    'products.id as product_id',
                    'products.name',
                    'products.type',
                    // 'products.sku as sku',
                    'variations.id as variation_id',
                    'variations.name as variation',
                    'variations.sell_price_inc_tax as price',
                    'categories.name as catname',
                    'variations.sub_sku as sub_sku',
                    // variation_updated_at is returned so the label-print
                    // autocomplete can auto-pick the most recently updated
                    // entry when several duplicates match (Zak 2026-04-21).
                    'variations.updated_at as variation_updated_at'
                )
                ->groupBy('variation_id');

            if ($check_enable_stock) {
                $q->where('enable_stock', 1);
            }
            if (!empty(request()->location_id)) {
                $q->ForLocation(request()->location_id);
            }
            $products = $q->get();
                
            $products_array = [];
            foreach ($products as $product) {
                $products_array[$product->product_id]['name'] = $product->name;
                $products_array[$product->product_id]['sku'] = $product->sub_sku;
                $products_array[$product->product_id]['type'] = $product->type;
                $products_array[$product->product_id]['price'] = $product->price;
                $products_array[$product->product_id]['catname'] = $product->catname;
                $products_array[$product->product_id]['variations'][]
                = [
                        'variation_id' => $product->variation_id,
                        'variation_name' => $product->variation,
                        'sub_sku' => $product->sub_sku,
                        'price' => $product->sell_price_inc_tax,
                        'updated_at' => $product->variation_updated_at,
                    ];
            }

            $result = [];
            $i = 1;
            $no_of_records = $products->count();
            if (!empty($products_array)) {
                foreach ($products_array as $key => $value) {
                    if ($no_of_records > 1 && $value['type'] != 'single' && !$only_variations) {
                        $result[] = [ 'id' => $i,
                                    'text' => $value['name'] . ' - ' . $value['sku']. ' - '.$value['price'].' - '. $value['catname'],
                                    'variation_id' => 0,
                                    'product_id' => $key
                                ];
                    }
                    $name = $value['name'];
                    foreach ($value['variations'] as $variation) {
                        $text = $name;
                        if ($value['type'] == 'variable') {
                            $text = $text . ' (' . $variation['variation_name'] . ')';
                        }
                        $i++;
                        $result[] = [ 'id' => $i,
                                            'text' => $text . ' - ' . $variation['sub_sku']. ' - '.$value['price'].' - '. $value['catname'],
                                            'product_id' => $key ,
                                            'variation_id' => $variation['variation_id'],
                                            // Surfaced so the label-print autocomplete can
                                            // tiebreak multi-match by most-recently-updated.
                                            'variation_updated_at' => $variation['updated_at'] ?? null,
                                            // Surfaced so the label-print autocomplete can prefer
                                            // the Sealed copy over the Used copy on a UPC scan.
                                            'catname' => $value['catname'],
                                        ];
                    }
                    $i++;
                }
            }
            
            return json_encode($result);
        }
    }
    
    /**
     * Retrieves products list.
     *
     * @return \Illuminate\Http\Response
     */
    public function getPurchaseEntryRow(Request $request)
    {
        if (request()->ajax()) {
            $product_id = $request->input('product_id');
            $variation_id = $request->input('variation_id');
            $business_id = request()->session()->get('user.business_id');
            $location_id = $request->input('location_id');
            $is_purchase_order = $request->has('is_purchase_order');
            $supplier_id = $request->input('supplier_id');

            $hide_tax = 'hide';
            if ($request->session()->get('business.enable_inline_tax') == 1) {
                $hide_tax = '';
            }

            $currency_details = $this->transactionUtil->purchaseCurrencyDetails($business_id);

            if (!empty($product_id)) {
                $row_count = $request->input('row_count');
                $product = Product::where('id', $product_id)
                                    ->with(['unit', 'second_unit'])
                                    ->first();

                // Without this guard, a missing product or a product whose
                // unit relation is null (deleted/orphaned unit_id) would fatal
                // on $product->unit->id below — the AJAX would 500 and any
                // sequential mass-add chain on the client would silently stall
                // at the first bad id (the "Save & send to add purchase only
                // adds 2" report). Bail with an empty row instead so the
                // chain skips this id and keeps going.
                if (empty($product) || empty($product->unit)) {
                    \Log::warning('getPurchaseEntryRow: skipping product_id=' . $product_id . ' (missing product or unit)');
                    return '';
                }

                $sub_units = $this->productUtil->getSubUnits($business_id, $product->unit->id, false, $product_id);

                $query = Variation::where('product_id', $product_id)
                                ->with([
                                    'product_variation', 
                                    'variation_location_details' => function ($q) use ($location_id) {
                                        $q->where('location_id', $location_id);
                                    }
                                ]);
                if ($variation_id !== '0') {
                    $query->where('id', $variation_id);
                }

                $variations =  $query->get();
                $taxes = TaxRate::where('business_id', $business_id)
                            ->ExcludeForTaxGroup()
                            ->get();

                $last_purchase_line = $this->getLastPurchaseLine($variation_id, $location_id, $supplier_id);

                return view('purchase.partials.purchase_entry_row')
                    ->with(compact(
                        'product',
                        'variations',
                        'row_count',
                        'variation_id',
                        'taxes',
                        'currency_details',
                        'hide_tax',
                        'sub_units',
                        'is_purchase_order',
                        'last_purchase_line'
                    ));
            }
        }
    }

    /**
     * Finds last purchase line of a variation for the supplier for a location
     *
     */
    private function getLastPurchaseLine($variation_id, $location_id, $supplier_id = null)
    {
        $query = PurchaseLine::join('transactions as t', 'purchase_lines.transaction_id', 
                        '=', 't.id')
                        ->where('t.location_id', $location_id)
                        ->where('t.type', 'purchase')
                        ->where('t.status', 'received')
                        ->where('purchase_lines.variation_id', $variation_id);

        if (!empty($supplier_id)) {
            $query = $query->where('t.contact_id', '=', $supplier_id);
        }    
        $purchase_line = $query->orderBy('transaction_date', 'desc')
                            ->select('purchase_lines.*')
                            ->first();

        return $purchase_line;                    
    }

    public function importPurchaseProducts(Request $request)
    {
       try {
            $file = $request->file('file');

            $parsed_array = Excel::toArray([], $file);
            //Remove header row
            $imported_data = array_splice($parsed_array[0], 1);

            $business_id = $request->session()->get('user.business_id');
            $location_id = $request->input('location_id');
            $row_count = $request->input('row_count');

            $formatted_data = [];
            $row_index = 0;
            $error_msg = '';
            foreach ($imported_data as $key => $value) {
                $row_index = $key + 1;
                $temp_array = [];
                
                if (!empty($value[0])) {
                    $variation = Variation::where('sub_sku', trim($value[0]))
                                        ->with([
                                            'product_variation',
                                            'variation_location_details' => 
                                                function($q) use ($location_id) {
                                                    $q->where('location_id', $location_id);
                                                }
                                        ])
                                        ->first();

                    $temp_array['variation'] = $variation;

                    if (empty($variation)) {
                        $error_msg = __('lang_v1.product_not_found_exception', ['row' => $row_index, 'sku' => $value[0]]);
                        break;
                    }

                    $product = Product::where('id', $variation->product_id)
                                    ->where('business_id', $business_id)
                                    ->with(['unit'])
                                    ->first();

                    if (empty($product)) {
                        $error_msg = __('lang_v1.product_not_found_exception', ['row' => $row_index, 'sku' => $value[0]]);
                        break;
                    }

                    $temp_array['product'] = $product;

                    $sub_units = $this->productUtil->getSubUnits($business_id, $product->unit->id, false, $product->id);

                    $temp_array['sub_units'] = $sub_units;
                    
                } else {
                    $error_msg = __('lang_v1.product_not_found_exception', ['row' => $row_index, 'sku' => $value[0]]);
                    break;
                }

                if (!empty($value[0])) {
                    $temp_array['quantity'] = $value[1];
                } else {
                    $error_msg = __('lang_v1.quantity_required', ['row' => $row_index]);
                    break;
                }

                $temp_array['unit_cost_before_discount'] = !empty($value[2]) ? $value[2] : $variation->default_purchase_price;
                $temp_array['discount_percent'] = !empty($value[3]) ? $value[3] : 0;

                $tax_id = null;

                if (!empty($value[4])) {
                    $tax_name = trim($value[4]);
                    $tax = TaxRate::where('business_id', $business_id)
                                ->where('name', 'like', "%{$tax_name}%" )
                                ->first();

                    $tax_id =  $tax->id ?? $tax_id;
                }

                $temp_array['tax_id'] = $tax_id;
                $temp_array['lot_number'] = !empty($value[5]) ? $value[5] : null;
                $temp_array['mfg_date'] = !empty($value[6]) ? $this->productUtil->format_date($value[6]) : null;
                $temp_array['exp_date'] = !empty($value[7]) ? $this->productUtil->format_date($value[7]) : null;

                $formatted_data[] = $temp_array;
            }

            if (!empty($error_msg)) {
                return [
                    'success' => false,
                    'msg' => $error_msg
                ];
            }

            $hide_tax = 'hide';
            if ($request->session()->get('business.enable_inline_tax') == 1) {
                $hide_tax = '';
            }

            $taxes = TaxRate::where('business_id', $business_id)
                            ->ExcludeForTaxGroup()
                            ->get();

            $currency_details = $this->transactionUtil->purchaseCurrencyDetails($business_id);

            $html = view('purchase.partials.imported_purchase_product_rows')
                        ->with(compact('formatted_data', 'taxes', 'currency_details', 'hide_tax', 'row_count'))->render();

            return [
                    'success' => true,
                    'msg' => __('lang_v.imported'),
                    'html' => $html
                ];
       } catch (\Exception $e) {
           return [
                    'success' => false,
                    'msg' => $e->getMessage()
                ];
       }
    }

    public function getPurchaseOrderLines($purchase_order_id)
    {
        $business_id = request()->session()->get('user.business_id');
        
        $purchase_order = Transaction::where('business_id', $business_id)
                        ->where('type', 'purchase_order')
                        ->with(['purchase_lines', 'purchase_lines.variations', 
                            'purchase_lines.product', 'purchase_lines.product.unit', 'purchase_lines.variations.product_variation' ])
                        ->findOrFail($purchase_order_id);

        $taxes = TaxRate::where('business_id', $business_id)
                            ->ExcludeForTaxGroup()
                            ->get();

        $sub_units_array = [];
        foreach ($purchase_order->purchase_lines as $pl) {
            $sub_units_array[$pl->id] = $this->productUtil->getSubUnits($business_id, $pl->product->unit->id, false, $pl->product_id);
        }
        $hide_tax = request()->session()->get('business.enable_inline_tax') == 1 ? '' : 'hide';
        $currency_details = $this->transactionUtil->purchaseCurrencyDetails($business_id);
        $row_count = request()->input('row_count');

        $html =  view('purchase.partials.purchase_order_lines')
                ->with(compact(
                    'purchase_order',
                    'taxes',
                    'hide_tax',
                    'currency_details',
                    'row_count',
                    'sub_units_array'
                ))->render();

        return [
            'html' => $html,
            'po' => $purchase_order
        ];

    }
    
    /**
     * Checks if ref_number and supplier combination already exists.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function checkRefNumber(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $contact_id = $request->input('contact_id');
        $ref_no = $request->input('ref_no');
        $purchase_id = $request->input('purchase_id');

        $count = 0;
        if (!empty($contact_id) && !empty($ref_no)) {
            //check in transactions table
            $query = Transaction::where('business_id', $business_id)
                            ->where('ref_no', $ref_no)
                            ->where('contact_id', $contact_id);
            if (!empty($purchase_id)) {
                $query->where('id', '!=', $purchase_id);
            }
            $count = $query->count();
        }
        if ($count == 0) {
            echo "true";
            exit;
        } else {
            echo "false";
            exit;
        }
    }

    /**
     * Checks if ref_number and supplier combination already exists.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    /**
     * Double-receive check for the purchase form (POST /purchases/duplicate-check).
     * Returns the warnings so the form can ask for a reason before saving.
     * Never errors: a failed check returns no warnings.
     */
    public function duplicateCheck(Request $request)
    {
        if (!auth()->user()->can('purchase.create') && !auth()->user()->can('purchase.update')) {
            return response()->json(['warnings' => []]);
        }
        try {
            $business_id = $request->session()->get('user.business_id');
            $purchase_id = (int) $request->input('purchase_id') ?: null;
            if ($purchase_id) {
                $before = DB::table('transactions')->where('business_id', $business_id)->where('id', $purchase_id)->value('status');
                if ($before === 'received') return response()->json(['warnings' => []]);
            }
            $warnings = \App\Services\PurchaseDuplicateGuard::warnings($business_id, (int) $request->input('contact_id'),
                (int) $request->input('location_id'), (string) $request->input('ref_no', ''),
                (array) $request->input('variation_ids', []), (string) $request->input('status', ''), $purchase_id);
            return response()->json(['warnings' => $warnings]);
        } catch (\Throwable $e) {
            \Log::warning('purchase duplicate check failed: ' . $e->getMessage());
            return response()->json(['warnings' => []]);
        }
    }

    // Append the duplicate-check result and the typed reason to the notes.
    // Saving is never blocked here: if the form's check didn't run (old
    // cached JS), the note says no reason was given.
    private function duplicateNote(Request $request, $business_id, $purchase_id, $before_status, $notes)
    {
        try {
            $status = (string) $request->input('status', '');
            if ($purchase_id && ($before_status === 'received' || $status !== 'received')) return $notes;
            $vids = [];
            foreach ((array) $request->input('purchases', []) as $l) {
                if (!empty($l['variation_id'])) $vids[] = (int) $l['variation_id'];
            }
            $contact_id = (int) ($request->input('contact_id') ?: ($purchase_id ? DB::table('transactions')->where('id', $purchase_id)->value('contact_id') : 0));
            $location_id = (int) ($request->input('location_id') ?: ($purchase_id ? DB::table('transactions')->where('id', $purchase_id)->value('location_id') : 0));
            $warnings = \App\Services\PurchaseDuplicateGuard::warnings($business_id, $contact_id, $location_id, (string) $request->input('ref_no', ''), $vids, $status, $purchase_id);
            if (!$warnings) return $notes;
            $who = trim(auth()->user()->first_name . ' ' . auth()->user()->last_name);
            return trim((string) $notes . "\n[Already received? " . \App\Services\PurchaseDuplicateGuard::summary($warnings) . '. Saved by ' . $who . ']');
        } catch (\Throwable $e) {
            \Log::warning('purchase duplicate note failed: ' . $e->getMessage());
            return $notes;
        }
    }

    public function printInvoice($id)
    {
        try {
            $business_id = request()->session()->get('user.business_id');
            $taxes = TaxRate::where('business_id', $business_id)
                                ->pluck('name', 'id');
            $purchase = Transaction::where('business_id', $business_id)
                                    ->where('id', $id)
                                    ->with(
                                        'contact',
                                        'purchase_lines',
                                        'purchase_lines.product',
                                        'purchase_lines.variations',
                                        'purchase_lines.variations.product_variation',
                                        'location',
                                        'payment_lines'
                                    )
                                    ->first();
            $payment_methods = $this->productUtil->payment_types(null, false, $business_id);

            //Purchase orders
            $purchase_order_nos = '';
            $purchase_order_dates = '';
            if (!empty($purchase->purchase_order_ids)) {
                $purchase_orders = Transaction::find($purchase->purchase_order_ids);

                $purchase_order_nos = implode(', ', $purchase_orders->pluck('ref_no')->toArray());
                $order_dates = [];
                foreach ($purchase_orders as $purchase_order) {
                    $order_dates[] = $this->transactionUtil->format_date($purchase_order->transaction_date, true);
                }
                $purchase_order_dates = implode(', ', $order_dates);
            }

            $output = ['success' => 1, 'receipt' => [], 'print_title' => $purchase->ref_no];
            $output['receipt']['html_content'] = view('purchase.partials.show_details', compact('taxes', 'purchase', 'payment_methods', 'purchase_order_nos', 'purchase_order_dates'))->render();
        } catch (\Exception $e) {
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
            
            $output = ['success' => 0,
                            'msg' => __('messages.something_went_wrong')
                        ];
        }

        return $output;
    }

    /**
     * Update purchase status.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function updateStatus(Request $request)
    {
        if (!auth()->user()->can('purchase.update') && !auth()->user()->can('purchase.update_status')) {
            abort(403, 'Unauthorized action.');
        }

        $status = $request->input('status');
        $valid_statuses = array_keys($this->productUtil->orderStatuses());
        if (empty($status) || !in_array($status, $valid_statuses)) {
            return [
                'success' => 0,
                'msg' => __('messages.something_went_wrong')
            ];
        }

        $purchase_ids = $request->input('purchase_ids', []);
        if (empty($purchase_ids)) {
            $purchase_ids = [$request->input('purchase_id')];
        }
        $purchase_ids = array_values(array_unique(array_filter((array) $purchase_ids)));

        if (empty($purchase_ids)) {
            return [
                'success' => 0,
                'msg' => __('messages.something_went_wrong')
            ];
        }

        $business_id = request()->session()->get('user.business_id');

        if (count($purchase_ids) === 1) {
            return $this->updatePurchaseStatusById($purchase_ids[0], $status, $business_id);
        }

        $updated = 0;
        $errors = [];
        foreach ($purchase_ids as $purchase_id) {
            $result = $this->updatePurchaseStatusById($purchase_id, $status, $business_id);
            if (!empty($result['success'])) {
                $updated++;
            } else {
                $errors[] = '#' . $purchase_id . ': ' . ($result['msg'] ?? __('messages.something_went_wrong'));
            }
        }

        $msg = $updated . ' purchase(s) updated.';
        if (!empty($errors)) {
            $msg .= ' Failed: ' . implode(' | ', array_slice($errors, 0, 5));
            if (count($errors) > 5) {
                $msg .= ' and ' . (count($errors) - 5) . ' more.';
            }
        }

        return [
            'success' => $updated > 0 ? 1 : 0,
            'msg' => $msg
        ];
    }

    private function updatePurchaseStatusById($purchase_id, $status, $business_id)
    {
        //Check if the transaction can be edited or not.
        $edit_days = request()->session()->get('business.transaction_edit_days');
        if (!$this->transactionUtil->canBeEdited($purchase_id, $edit_days)) {
            return ['success' => 0,
                    'msg' => __('messages.transaction_edit_not_allowed', ['days' => $edit_days])];
        }

        try {
            $transaction = Transaction::where('business_id', $business_id)
                                ->where('type', 'purchase')
                                ->with(['purchase_lines'])
                                ->findOrFail($purchase_id);

            $before_status = $transaction->status;
            $update_data['status'] = $status;

            // Double-receive guard: receiving from the list flags the purchase
            // when the same supplier ref / items were already received.
            if ($status === 'received' && $before_status !== 'received') {
                $warnings = [];
                try {
                    $warnings = \App\Services\PurchaseDuplicateGuard::warnings($business_id, $transaction->contact_id, $transaction->location_id,
                        $transaction->ref_no, $transaction->purchase_lines->pluck('variation_id')->all(), 'received', $transaction->id);
                } catch (\Throwable $e) {
                    \Log::warning('purchase duplicate check failed: ' . $e->getMessage());
                }
                if ($warnings) {
                    // Sarah 10/20: flag it, don't ask for a reason.
                    $dupFlag = 'Already received? ' . \App\Services\PurchaseDuplicateGuard::summary($warnings);
                    $update_data['additional_notes'] = trim((string) $transaction->additional_notes . "\n[" . $dupFlag . '. Received by '
                        . trim(auth()->user()->first_name . ' ' . auth()->user()->last_name) . ']');
                }
            }

            DB::beginTransaction();

            //update transaction
            $transaction->update($update_data);

            $currency_details = $this->transactionUtil->purchaseCurrencyDetails($business_id);
            foreach ($transaction->purchase_lines as $purchase_line) {
                $this->productUtil->updateProductStock($before_status, $transaction, $purchase_line->product_id, $purchase_line->variation_id, $purchase_line->quantity, $purchase_line->quantity, $currency_details);
            }

            //Update mapping of purchase & Sell.
            $this->transactionUtil->adjustMappingPurchaseSellAfterEditingPurchase($before_status, $transaction, null);

            //Adjust stock over selling if found
            $this->productUtil->adjustStockOverSelling($transaction);

            DB::commit();

            $output = ['success' => 1,
                            'msg' => __('purchase.purchase_update_success') . (!empty($dupFlag) ? ' Flagged: #' . $purchase_id . ' ' . $dupFlag . '.' : '')
                        ];
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
            
            $output = ['success' => 0,
                            'msg' => $e->getMessage()
                        ];
        }

        return $output;
    }
    
      public function importExcel(Request $request)
    {
        if (!auth()->user()->can('purchase.create')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            // Validate the request to ensure an Excel file is uploaded
            $request->validate([
                'purchase_excel' => 'required|file|mimes:xlsx,csv,xls|max:2048',
            ]);

            // Get the file from the request
            $file = $request->file('purchase_excel');

            // Parse the Excel file into an array
            $parsed_array = Excel::toArray([], $file);

            // Ensure the sheet is not empty
            if (empty($parsed_array[0]) || count($parsed_array[0]) <= 1) {
                return redirect()->back()->with('error', 'The uploaded Excel file is empty or improperly formatted.');
            }

            // Remove the header row and store the imported data
            $imported_data = array_splice($parsed_array[0], 1); // Assuming the first sheet is used

            DB::beginTransaction();

            // Prepare data and create transactions for each row in Excel
            foreach ($imported_data as $index => $row) {
                try {
                    // Get contact by contact_id
                    $contact = Contact::where('contact_id', $row[0])->first();
                    if (!$contact) {
                        \Log::warning("Contact not found for contact_id " . $row[1] . " in row " . ($index + 1));
                        continue;
                    }

                    // Get location by location_id
                    $location = BusinessLocation::where('id', $row[2])->first();
                    if (!$location) {
                        \Log::warning("Location not found for location_id " . $row[2] . " in row " . ($index + 1));
                        continue;
                    }
                    $ref_count = $this->productUtil->setAndGetReferenceCount("purchase");

                    // Generate the reference number for the transaction
                    $ref_no = $this->productUtil->generateReferenceNumber('purchase' , $ref_count);

                    // Prepare transaction data
                    $transaction_data = [
                        'ref_no' => $ref_no,
                        'contact_id' => $contact->id,
                        'transaction_date' => $this->productUtil->uf_date($row[1], true),
                        'location_id' => $location->id,
                        'business_id' => $request->session()->get('user.business_id'),
                        'created_by' => $request->session()->get('user.id'),
                        'type' => 'purchase',
                        'payment_status' => 'due',
                    ];

                    // Create the transaction in the database
                    $transaction = Transaction::create($transaction_data);

                    // Handling product data using SKUs
                    $product_skus = explode('|', $row[3]); // Assume SKUs are provided
                    $purchase_prices = explode('|', $row[4]); // Assume purchase prices are provided
                    $quantities = explode('|', $row[5]); // Assume purchase prices are provided


                    // Loop over SKUs to find products and create purchase lines
                    $purchase_line_data = [];
                    foreach ($product_skus as $key => $sku) {
                        $variation = Variation::where('sub_sku', trim($sku))->first();

                        if (!$variation) {
                            \Log::warning("Product variation not found for SKU " . $sku . " in row " . ($index + 1));
                            continue;
                        }

                        // Calculate total_before_tax and other values
                        $quantity = $quantities[$key]??1;
                        $purchase_price = $purchase_prices[$key] ?? 0;


                        $purchase_line_data[] = [
                            'product_id' => $variation->product_id,
                            'variation_id' => $variation->id,
                            'quantity' => $quantity,
                            'pp_without_discount' => $purchase_price,
                            'purchase_price' => $purchase_price,
                            'purchase_price_inc_tax' => $purchase_price, // Adjust with tax if necessary
                            'item_tax' => 0, // Assuming no tax here, modify if tax calculation is needed
                            'purchase_line_tax_id' => null, // Assuming no tax for now
                            'final_total' => $quantity * $purchase_price, // Auto-calculated final total
                            'discount_percent' => 0
                        ];
                    }


                    // Create or update purchase lines
                    $this->productUtil->createOrUpdatePurchaseLines(
                        $transaction,
                        $purchase_line_data,
                        $currency_details = [], // Currency details (if applicable)
                        $enable_product_editing = false // Option to enable/disable product editing
                    );

                    // Update transaction final total
                    $transaction->final_total = array_sum(array_column($purchase_line_data, 'final_total'));
                    $transaction->save();
                } catch (\Exception $e) {
                    \Log::error("Error processing row " . ($index + 1) . ": " . $e->getMessage());
                }
            }

            DB::commit();

            return redirect()->back()->with('success', 'Purchases imported and lines updated successfully!');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error("Error importing purchases: " . $e->getMessage());
            return redirect()->back()->with('error', 'An error occurred while importing purchases.');
        }
    }
    
     public function downloadDemoExcel()
    {
        $fileName = 'purchase_import_demo.xlsx';

        $headers = [
            "Content-Type" => "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
            "Content-Disposition" => "attachment; filename=$fileName",
        ];

        $columns = ['ref_no', 'contact_id', 'transaction_date', 'total_before_tax', 'location_id', 'final_total'];

        $callback = function() use ($columns) {
            $file = fopen('php://output', 'w');
            // Add the headers to the first row
            fputcsv($file, $columns);
            // Add a sample row for demo purposes
            fputcsv($file, ['PO123', '1', '2024-09-11', '500.00', '1', '550.00']);
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function importExcelFile()
    {
        return view('purchase.importfile');
    }

    /**
     * Update product purchase dates when a purchase is received
     */
    private function updateProductPurchaseDates($transaction)
    {
        try {
            $purchase_date = \Carbon\Carbon::parse($transaction->transaction_date)->format('Y-m-d');
            
            // Get unique product IDs from purchase lines
            $product_ids = PurchaseLine::where('transaction_id', $transaction->id)
                ->distinct()
                ->pluck('product_id')
                ->toArray();

            if (empty($product_ids)) {
                return;
            }

            // Update first_purchase_date for products that don't have one or have a later date
            Product::whereIn('id', $product_ids)
                ->where(function($q) use ($purchase_date) {
                    $q->whereNull('first_purchase_date')
                      ->orWhere('first_purchase_date', '>', $purchase_date);
                })
                ->update(['first_purchase_date' => $purchase_date]);
                
        } catch (\Exception $e) {
            \Log::error("Error updating product purchase dates: " . $e->getMessage());
        }
    }
    
    
}
