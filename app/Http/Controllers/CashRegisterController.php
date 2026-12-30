<?php

namespace App\Http\Controllers;

use App\BusinessLocation;
use App\CashRegister;
use App\Utils\CashRegisterUtil;
use App\Utils\ModuleUtil;
use Illuminate\Http\Request;

class CashRegisterController extends Controller
{
    /**
     * All Utils instance.
     *
     */
    protected $cashRegisterUtil;
    protected $moduleUtil;

    /**
     * Constructor
     *
     * @param CashRegisterUtil $cashRegisterUtil
     * @return void
     */
    public function __construct(CashRegisterUtil $cashRegisterUtil, ModuleUtil $moduleUtil)
    {
        $this->cashRegisterUtil = $cashRegisterUtil;
        $this->moduleUtil = $moduleUtil;
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        return view('cash_register.index');
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        //like:repair
        $sub_type = request()->get('sub_type');

        $business_id = request()->session()->get('user.business_id');

        // Sarah 2026-05-13: sweep abandoned (>12h open) shifts before the
        // gate runs, so yesterday's leftover open doesn't block today's
        // opening. No human closes another human's register (theft
        // surface); only the system does, when the shift has clearly
        // been abandoned. closing_amount stays NULL on purpose so the
        // reconciliation banner can flag "count missing".
        $this->cashRegisterUtil->autoCloseStaleOpenRegisters($business_id, 12);

        //Check if there is a open register, if yes then redirect to POS screen.
        if ($this->cashRegisterUtil->countOpenedRegister() != 0) {
            return redirect()->action('SellPosController@create', ['sub_type' => $sub_type]);
        }
        $business_locations = BusinessLocation::forDropdown($business_id);

        // Sarah 2026-05-13: surface other cashiers' open registers as a
        // FYI banner on the open form. The new cashier still proceeds
        // (the handover-close flow handles it), but giving them a
        // heads-up means they can ask the prior cashier to close
        // properly first instead of triggering the locked-amount confirm
        // screen for the other person. Soft warning, not a block.
        $other_open_cashiers = [];
        try {
            $others = CashRegister::where('business_id', $business_id)
                ->where('status', 'open')
                ->where('user_id', '!=', auth()->user()->id)
                ->orderBy('created_at', 'asc')
                ->get();
            foreach ($others as $o) {
                $u = \App\User::find($o->user_id);
                $name = $u
                    ? trim(($u->surname ?? '') . ' ' . ($u->first_name ?? '') . ' ' . ($u->last_name ?? ''))
                    : ('User #' . $o->user_id);
                $name = preg_replace('/\s+/', ' ', $name) ?: ('User #' . $o->user_id);
                $loc = \DB::table('business_locations')->where('id', $o->location_id)->value('name');
                $other_open_cashiers[] = [
                    'name'     => $name,
                    'location' => $loc ?: 'Unknown store',
                    'opened'   => \Carbon::parse($o->created_at)
                        ->setTimezone('America/Los_Angeles')->format('g:i A'),
                ];
            }
        } catch (\Throwable $e) {
            \Log::warning('other-open-cashiers fetch failed: ' . $e->getMessage());
        }

        // Sarah 2026-05-14: if this cashier has a recent auto-closed
        // register (system swept it past 12h because they forgot to
        // close), require them to type why before they can open a
        // new shift. Reason goes into the prior register's
        // closing_note so /admin/admin-action-history + the recon
        // page can see it. Skips registers that already carry a
        // reason — one prompt per missed close.
        $prior_unclosed = null;
        try {
            $userId = (int) auth()->user()->id;
            $sevenDaysAgo = \Carbon::now()->subDays(7)->format('Y-m-d H:i:s');
            $candidate = CashRegister::where('business_id', $business_id)
                ->where('user_id', $userId)
                ->where('status', 'close')
                ->where('closed_at', '>=', $sevenDaysAgo)
                ->where('closing_note', 'like', '%Auto-closed by system%')
                ->where(function ($q) {
                    $q->whereNull('closing_note')
                      ->orWhere('closing_note', 'not like', '%Cashier reason:%');
                })
                ->orderBy('closed_at', 'desc')
                ->first();
            if ($candidate) {
                $opened = \Carbon::parse($candidate->created_at)
                    ->setTimezone('America/Los_Angeles');
                $closed = \Carbon::parse($candidate->closed_at)
                    ->setTimezone('America/Los_Angeles');
                $loc = \DB::table('business_locations')
                    ->where('id', $candidate->location_id)
                    ->value('name');
                $prior_unclosed = [
                    'register_id' => (int) $candidate->id,
                    'location'    => $loc ?: 'Unknown store',
                    'opened_at'   => $opened->format('M j, g:i A'),
                    'closed_at'   => $closed->format('M j, g:i A'),
                ];
            }
        } catch (\Throwable $e) {
            \Log::warning('prior-unclosed lookup failed: ' . $e->getMessage());
        }

        // Next deposit number to write on the post-it, per store. The open
        // form lets the cashier pick a location, so JS swaps the displayed
        // number to match the selected store's next number.
        $next_deposit_seqs = [];
        foreach ($business_locations as $loc_id => $loc_name) {
            $next_deposit_seqs[$loc_id] = $this->nextDepositSeq($business_id, $loc_id);
        }
        $cashier_name = $this->cashierDisplayName(auth()->user());

        // What the last shift left in each store's drawer (its closing count
        // minus its close-time safe drop), so the open form can say so when
        // the new count comes in lower (Pico 11/9 and 11/11: $180 and $99
        // gone overnight, no safe drop logged). Display only.
        $last_left = [];
        try {
            foreach ($business_locations as $loc_id => $loc_name) {
                // A drawer is already open here (second till, Jon's side
                // register) - this isn't a handover, say nothing.
                if (\DB::table('cash_registers')->where('business_id', $business_id)->where('location_id', $loc_id)->where('status', 'open')->exists()) continue;
                $prev = \DB::table('cash_registers as cr')->leftJoin('users as u', 'u.id', '=', 'cr.user_id')
                    ->where('cr.business_id', $business_id)->where('cr.location_id', $loc_id)
                    ->where('cr.status', 'close')->whereNotNull('cr.closing_amount')
                    ->where('cr.closed_at', '>=', \Carbon::now()->subHours(36)->format('Y-m-d H:i:s'))
                    ->where(function ($q) { $q->whereNull('cr.closing_note')->orWhere('cr.closing_note', 'not like', '%Auto-closed by system%'); })
                    ->orderByDesc('cr.closed_at')->first(['cr.id', 'cr.closing_amount', 'cr.closed_at', 'u.first_name', 'u.username']);
                if (!$prev) continue;
                $drop = \Schema::hasTable('cash_deposits')
                    ? (float) \DB::table('cash_deposits')->where('cash_register_id', $prev->id)->where('phase', 'close')->sum('amount') : 0.0;
                $last_left[$loc_id] = [
                    'amount' => round((float) $prev->closing_amount - $drop, 2),
                    'who'    => ucfirst(strtolower(trim((string) ($prev->first_name ?: $prev->username)))),
                ];
            }
        } catch (\Throwable $e) {
            \Log::warning('last-left lookup failed: ' . $e->getMessage());
            $last_left = [];
        }

        return view('cash_register.create')->with(compact('business_locations', 'sub_type', 'other_open_cashiers', 'prior_unclosed', 'next_deposit_seqs', 'cashier_name', 'last_left'));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        //like:repair
        $sub_type = request()->get('sub_type');
            
        try {
            // What the cashier counted in the drawer.
            $counted_amount = !empty($request->input('amount'))
                ? (float) $this->cashRegisterUtil->num_uf($request->input('amount'))
                : 0.0;

            // What they ACTUALLY moved to the safe at open (Sarah 2026-05-08).
            // Empty / blank = nothing was moved. Trusted as-is — never auto-
            // filled from the suggestion, because pre-fill risks recording
            // a phantom drop when the cashier didn't actually move anything.
            $rawOpenDrop = $request->input('safe_drop_amount');
            $open_safe_drop = ($rawOpenDrop === null || $rawOpenDrop === '')
                ? 0.0
                : (float) $this->cashRegisterUtil->num_uf($rawOpenDrop);

            // Opening balance recorded for reconciliation = what's left in
            // the drawer after the safe drop. Clamp to 0 if the cashier
            // somehow typed a drop > count (data-entry mistake).
            $initial_amount = max(0.0, $counted_amount - $open_safe_drop);

            $user_id = $request->session()->get('user.id');
            $business_id = $request->session()->get('user.business_id');
            $location_id = $request->input('location_id');

            // Sarah 2026-05-13: sweep >12h abandoned shifts BEFORE the gate
            // so they don't block the next cashier. System-only close —
            // no human closes another human's register.
            $this->cashRegisterUtil->autoCloseStaleOpenRegisters($business_id, 12);

            // Sarah 2026-05-14: if this cashier has a recent auto-closed
            // register with no written reason, require the reason here
            // before letting them open a new shift. Mirrors the lookup
            // in create() above. Writing it back to the prior register's
            // closing_note keeps the audit trail on the row it belongs
            // to (not on the new register, which is unrelated).
            $sevenDaysAgo = \Carbon::now()->subDays(7)->format('Y-m-d H:i:s');
            $priorUnclosed = CashRegister::where('business_id', $business_id)
                ->where('user_id', $user_id)
                ->where('status', 'close')
                ->where('closed_at', '>=', $sevenDaysAgo)
                ->where('closing_note', 'like', '%Auto-closed by system%')
                ->where(function ($q) {
                    $q->whereNull('closing_note')
                      ->orWhere('closing_note', 'not like', '%Cashier reason:%');
                })
                ->orderBy('closed_at', 'desc')
                ->first();
            if ($priorUnclosed) {
                $reason = trim((string) $request->input('prev_close_reason', ''));
                if ($reason === '') {
                    return redirect()->back()
                        ->with('status', [
                            'success' => 0,
                            'msg' => 'Please add a quick note about your last shift before opening a new one.',
                        ])
                        ->withInput();
                }
                $nowLa = \Carbon::now()->setTimezone('America/Los_Angeles')->format('M j, g:i A');
                $stamped = "Cashier reason: {$reason} (typed at {$nowLa})";
                $priorUnclosed->closing_note = $priorUnclosed->closing_note
                    ? trim($priorUnclosed->closing_note) . "\n" . $stamped
                    : $stamped;
                $priorUnclosed->save();
            }

            // Sarah 2026-05-13: only block the SAME cashier from opening
            // twice (one register per shift policy). DIFFERENT cashiers at
            // the same store are now allowed to open — we don't have
            // managers onsite to clear a stuck register, and blocking the
            // next cashier means the floor stops working. The prior
            // cashier (who left without closing) gets force-routed to
            // their close form on their next login via the gate in
            // SellPosController@create — so "make them close it" is
            // enforced at their next session, not at the next cashier's
            // expense.
            $existing_open_self = CashRegister::where('business_id', $business_id)
                ->where('status', 'open')
                ->where('user_id', $user_id)
                ->latest('id')
                ->first();
            if ($existing_open_self) {
                $opened = \Carbon::parse($existing_open_self->created_at)
                    ->setTimezone('America/Los_Angeles')->format('g:i A');
                $openedLoc = \DB::table('business_locations')
                    ->where('id', $existing_open_self->location_id)
                    ->value('name');
                return redirect()->action('SellPosController@create', ['sub_type' => $sub_type])
                    ->with('status', [
                        'success' => 1,
                        'msg' => 'Register is already open'
                            . ($openedLoc ? " at {$openedLoc}" : '')
                            . ' (since ' . $opened . '). One register per shift — keep ringing here.',
                    ]);
            }

            $registerData = [
                'business_id' => $business_id,
                'user_id' => $user_id,
                'status' => 'open',
                'location_id' => $location_id,
                'created_at' => \Carbon::now()->format('Y-m-d H:i:00'),
            ];
            // Only set safe_drop_amount when the column exists (the
            // /admin/install-safe-drop-column installer might not have run
            // on every environment) AND when the cashier actually dropped
            // something — leaving NULL/0 untouched on no-drop opens.
            if ($open_safe_drop > 0 && \Schema::hasColumn('cash_registers', 'safe_drop_amount')) {
                $registerData['safe_drop_amount'] = $open_safe_drop;
            }

            $register = CashRegister::create($registerData);

            // Time clock (Sarah 2026-10-13): learn the store's network from
            // the register open. Never throws.
            try {
                \App\Services\TimeClockService::notePosIp($request, $location_id, $user_id, 0);
            } catch (\Throwable $ex) {
                \Log::info('time clock register-open ip note failed: ' . $ex->getMessage());
            }

            // Sarah 2026-05-13: previously we auto-closed the prior cashier's
            // shift on handover (using the new cashier's count). Reverted
            // because Sarah didn't want logging in as a cashier to silently
            // close Luis's register out from under him. Multiple open
            // registers at the same store are now allowed — the FYI banner
            // on the open form tells the new cashier who else is open so
            // they can decide whether to ask them to close first.

            if (!empty($initial_amount)) {
                $register->cash_register_transactions()->create([
                            'amount' => $initial_amount,
                            'pay_method' => 'cash',
                            'type' => 'credit',
                            'transaction_type' => 'initial'
                        ]);
            }

            // Log the open-time safe drop as its own deposit (assigns the
            // per-store deposit number the cashier wrote on the post-it).
            // Independent of safe_drop_amount on the register row.
            if ($open_safe_drop > 0) {
                $this->recordDeposit(
                    $business_id,
                    $location_id,
                    $register->id,
                    $user_id,
                    $this->cashierDisplayName(auth()->user()),
                    $open_safe_drop,
                    'open'
                );
            }

        } catch (\Exception $e) {
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
        }

        // Route through the "start shift" tasks page when there's anything
        // due today for this cashier's store — the whole point is to make
        // it obvious right when they open up, not buried in a sidebar they
        // never click. Skip straight to the POS when there's nothing to
        // show, so an empty list never costs anyone an extra click. Must
        // never block opening the register itself if this check fails.
        try {
            $storeKey = $this->storeKeyForLocation($location_id);
            if ($storeKey) {
                $hasDueToday = \App\Http\Controllers\TaskController::shiftTasks($business_id, $user_id, $storeKey)->isNotEmpty();
                if ($hasDueToday) {
                    return redirect()->action('TaskController@startShift', ['sub_type' => $sub_type, 'store' => $storeKey]);
                }
            }
        } catch (\Throwable $ex) {
            \Log::warning('start_shift redirect check failed: ' . $ex->getMessage());
        }

        return redirect()->action('SellPosController@create', ['sub_type' => $sub_type]);
    }

    /**
     * Display the specified resource.
     *
     * @param  \App\CashRegister  $cashRegister
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        if (!auth()->user()->can('view_cash_register')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        $register_details =  $this->cashRegisterUtil->getRegisterDetails($id);
        $user_id = $register_details->user_id;
        $open_time = $register_details['open_time'];
        $close_time = !empty($register_details['closed_at']) ? $register_details['closed_at'] : \Carbon::now()->toDateTimeString();
        $details = $this->cashRegisterUtil->getRegisterTransactionDetails($user_id, $open_time, $close_time);

        $payment_types = $this->cashRegisterUtil->payment_types(null, false, $business_id);

        return view('cash_register.register_details')
                    ->with(compact('register_details', 'details', 'payment_types', 'close_time'));
    }

    /**
     * Shows register details modal.
     *
     * @param  void
     * @return \Illuminate\Http\Response
     */
    public function getRegisterDetails()
    {
        if (!auth()->user()->can('view_cash_register')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');
        
        $register_details =  $this->cashRegisterUtil->getRegisterDetails();

        $user_id = auth()->user()->id;
        $open_time = $register_details['open_time'];
        $close_time = \Carbon::now()->toDateTimeString();

        $is_types_of_service_enabled = $this->moduleUtil->isModuleEnabled('types_of_service');

        $details = $this->cashRegisterUtil->getRegisterTransactionDetails($user_id, $open_time, $close_time, $is_types_of_service_enabled);

        $payment_types = $this->cashRegisterUtil->payment_types($register_details->location_id, true, $business_id);
        
        return view('cash_register.register_details')
                ->with(compact('register_details', 'details', 'payment_types', 'close_time'));
    }

    /**
     * Shows close register form.
     *
     * @param  void
     * @return \Illuminate\Http\Response
     */
    /**
     * Cashier's display name in the same surname-first format used across
     * the open-register banners. Safe on a null user.
     */
    private function cashierDisplayName($user): string
    {
        if (!$user) {
            return '';
        }
        $name = trim(($user->surname ?? '') . ' ' . ($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));
        return preg_replace('/\s+/', ' ', $name) ?: '';
    }

    /**
     * Make sure the cash_deposits table exists, creating it on the fly if
     * the one-click installer (/admin/install-cash-deposits-table) was
     * never run on this environment. Idempotent — the CREATE only fires
     * once, every later call short-circuits on hasTable(). This is what
     * keeps deposit numbers actually incrementing: without it, a missing
     * table silently made every deposit show "#1". Returns false only if
     * the table is missing AND we couldn't create it.
     */
    private function ensureDepositsTable(): bool
    {
        try {
            if (\Schema::hasTable('cash_deposits')) {
                return true;
            }
            \Schema::create('cash_deposits', function ($table) {
                $table->increments('id');
                $table->unsignedInteger('business_id');
                $table->unsignedInteger('location_id')->nullable();
                $table->unsignedInteger('cash_register_id')->nullable();
                $table->unsignedInteger('user_id')->nullable();
                $table->string('cashier_name')->nullable();
                $table->unsignedInteger('deposit_seq');
                $table->decimal('amount', 22, 4)->default(0);
                $table->string('phase', 20)->nullable();
                $table->dateTime('deposited_at');
                $table->timestamps();
                $table->unique(['business_id', 'location_id', 'deposit_seq'], 'cd_biz_loc_seq_uniq');
                $table->index(['business_id', 'location_id'], 'cd_biz_loc_idx');
            });
            return true;
        } catch (\Throwable $e) {
            \Log::warning('ensureDepositsTable failed: ' . $e->getMessage());
            return \Schema::hasTable('cash_deposits');
        }
    }

    /**
     * Next per-store deposit number to SHOW the cashier on the open/close
     * form so they can write "Deposit #N" on the envelope. Display-only —
     * the authoritative number is assigned in recordDeposit() at submit.
     */
    private function nextDepositSeq($business_id, $location_id): int
    {
        if (!$this->ensureDepositsTable()) {
            return 1;
        }
        $max = (int) \DB::table('cash_deposits')
            ->where('business_id', $business_id)
            ->where('location_id', $location_id)
            ->max('deposit_seq');
        return $max + 1;
    }

    /**
     * Persist one safe-drop deposit and return its assigned per-store
     * sequence number. Computes max+1 then inserts; if a concurrent drop
     * grabbed the same number, the unique (business, location, deposit_seq)
     * index rejects it and we recompute and retry. This replaces an earlier
     * "SELECT MAX(...) FOR UPDATE" lock that errored on some MySQL setups —
     * and because that error was swallowed, no rows were ever written, so
     * every deposit kept showing "#1". Never throws into the open/close
     * flow — on persistent failure it logs and returns 0 (the drop amount
     * is still saved on the register row).
     */
    private function recordDeposit($business_id, $location_id, $cash_register_id, $user_id, $cashier_name, $amount, $phase): int
    {
        if ((float) $amount <= 0 || !$this->ensureDepositsTable()) {
            return 0;
        }
        $now = \Carbon::now()->format('Y-m-d H:i:s');
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $seq = 1 + (int) \DB::table('cash_deposits')
                ->where('business_id', $business_id)
                ->where('location_id', $location_id)
                ->max('deposit_seq');
            try {
                \DB::table('cash_deposits')->insert([
                    'business_id'      => $business_id,
                    'location_id'      => $location_id,
                    'cash_register_id' => $cash_register_id,
                    'user_id'          => $user_id,
                    'cashier_name'     => $cashier_name,
                    'deposit_seq'      => $seq,
                    'amount'           => (float) $amount,
                    'phase'            => $phase,
                    'deposited_at'     => $now,
                    'created_at'       => $now,
                    'updated_at'       => $now,
                ]);
                return $seq;
            } catch (\Illuminate\Database\QueryException $e) {
                // Most likely the unique index caught a concurrent insert
                // that grabbed this same seq first — recompute and retry.
                // Any other DB error: give up after the last attempt.
                if ($attempt === 4) {
                    \Log::warning('recordDeposit gave up after retries: ' . $e->getMessage());
                    return 0;
                }
            } catch (\Throwable $e) {
                \Log::warning('recordDeposit failed: ' . $e->getMessage());
                return 0;
            }
        }
        return 0;
    }

    public function getCloseRegister($id = null)
    {
        if (!auth()->user()->can('close_cash_register')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');
        $register_details =  $this->cashRegisterUtil->getRegisterDetails($id);

        // No open register for this user (e.g. an owner/admin who never opened
        // one) -> getRegisterDetails returns an all-NULL aggregate row, and the
        // modal's Carbon::createFromFormat($open_time) then throws "Data missing",
        // 500-ing the .btn-modal AJAX so the cashier sees NOTHING happen. Short-
        // circuit with a friendly modal instead of crashing. The close flow must
        // never break.
        if (empty($register_details) || empty($register_details->open_time)) {
            return view('cash_register.no_open_register_modal')->render();
        }

        $user_id = $register_details->user_id;
        $open_time = $register_details['open_time'];
        $close_time = \Carbon::now()->toDateTimeString();

        $is_types_of_service_enabled = $this->moduleUtil->isModuleEnabled('types_of_service');

        $details = $this->cashRegisterUtil->getRegisterTransactionDetails($user_id, $open_time, $close_time, $is_types_of_service_enabled);

        $payment_types = $this->cashRegisterUtil->payment_types($register_details->location_id, true, $business_id);

        $pos_settings = !empty(request()->session()->get('business.pos_settings')) ? json_decode(request()->session()->get('business.pos_settings'), true) : [];

        // Sarah 2026-05-06: surface keying errors at close so the cashier
        // sees "you typed $6.59 on Clover but the sale was $6.71" before
        // leaving their shift. Wrapped in try/catch — POS close flow
        // MUST never break, so any DB hiccup just yields no warnings
        // rather than crashing the modal.
        $keying_errors = [];
        try {
            $keying_errors = $this->detectShiftKeyingErrors(
                $business_id, $user_id, $register_details->location_id, $open_time, $close_time
            );
        } catch (\Throwable $ex) {
            \Log::warning('detectShiftKeyingErrors failed: ' . $ex->getMessage());
        }

        // Expected drawer cash (2026-11-23): opening count (already net of
        // any open safe drop) + cash sales - cash refunds/payouts for this
        // register. The modal never shows this number (blind count); it
        // only warns the cashier when their count is off by more than $5
        // so they recount (11/22 Pico: $20s typed into the $50 row, and a
        // close that counted only the $20s). Never breaks the close.
        $expected_cash = null;
        try {
            $openReg = CashRegister::where('user_id', $user_id)->where('status', 'open')->latest('id')->first();
            if ($openReg) {
                $expected_cash = round((float) \DB::table('cash_register_transactions')
                    ->where('cash_register_id', $openReg->id)
                    ->where('pay_method', 'cash')
                    ->selectRaw("COALESCE(SUM(CASE WHEN type = 'debit' THEN -amount ELSE amount END), 0) AS net")
                    ->value('net'), 2);
            }
        } catch (\Throwable $ex) {
            \Log::warning('close_register expected_cash failed: ' . $ex->getMessage());
        }

        // Next deposit number to write on the post-it for the safe drop at
        // close. Location is known here (this register's store).
        $next_deposit_seq = $this->nextDepositSeq($business_id, $register_details->location_id);
        $cashier_name = $this->cashierDisplayName(\App\User::find($register_details->user_id));

        // Auto shift-notes summary (Sarah): sales + items mass-added + items
        // purchased + labels printed/value/categories for this shift, shown
        // read-only in the close modal. Gated so it stays dark for cashiers
        // until the feature is flipped live; admins always see it (preview).
        // Wrapped in try/catch — close flow MUST never break.
        $shift_summary = null;
        if ($this->shiftNotesEnabled()) {
            try {
                $shift_summary = $this->buildShiftSummary(
                    $business_id, $user_id, $register_details->location_id, $open_time, $close_time
                );
            } catch (\Throwable $ex) {
                \Log::warning('buildShiftSummary failed: ' . $ex->getMessage());
            }
        }

        // All of this cashier's still-open assigned tasks (daily + weekly,
        // not just what's due today), shown right where they're already
        // accounting for their shift instead of a separate popup after
        // they've submitted and moved on. Sarah/manager ask (2026-09-14):
        // put this ABOVE the cash count, not below — see its @include
        // placement near the top of the modal body. Wrapped in try/catch —
        // the close flow MUST never break because of this.
        $due_tasks = [];
        try {
            $storeKey = $this->storeKeyForLocation($register_details->location_id);
            $due_tasks = \App\Http\Controllers\TaskController::myOpenAssignedTasks($business_id, $user_id, $storeKey)
                ->map(function ($t) {
                    return [
                        'id' => $t->id,
                        'title' => $t->title,
                        'priority' => $t->priority,
                        'status' => $t->status,
                    ];
                })->values()->all();
        } catch (\Throwable $ex) {
            \Log::warning('close_register due_tasks failed: ' . $ex->getMessage());
        }

        // Non-admin staff must answer "I did it / I didn't do it" for every
        // task on this shift's list before closing (2026-11-15). Admins keep
        // the plain status bubble above. Never breaks the close.
        $end_tasks = [];
        try {
            if (!app(\App\Utils\BusinessUtil::class)->is_admin(auth()->user())) {
                $storeKey = $this->storeKeyForLocation($register_details->location_id);
                $registerId = \App\Http\Controllers\TaskController::openRegisterId($user_id);
                $end_tasks = \App\Http\Controllers\TaskController::endOfShiftTasks($business_id, $user_id, $storeKey, $registerId)
                    ->map(function ($t) {
                        return [
                            'id' => $t->id,
                            'title' => $t->title,
                            'priority' => $t->priority,
                            'status' => $t->status,
                        ];
                    })->values()->all();
            }
        } catch (\Throwable $ex) {
            \Log::warning('close_register end_tasks failed: ' . $ex->getMessage());
        }

        // Render eagerly so a runtime error inside the (new) shift-summary
        // block can't escape into the middleware as a 500 — the .btn-modal
        // AJAX has no error handler, so a 500 here shows the cashier nothing
        // ("clicking Close Register does nothing"). If the modal fails to
        // render for any reason, fall back to the legacy modal with no
        // summary. The close flow MUST never break.
        $view_data = compact('register_details', 'details', 'payment_types', 'pos_settings', 'keying_errors', 'next_deposit_seq', 'cashier_name', 'shift_summary', 'due_tasks', 'end_tasks', 'expected_cash');
        try {
            return view('cash_register.close_register_modal')->with($view_data)->render();
        } catch (\Throwable $ex) {
            \Log::error('close_register_modal render failed, falling back to legacy: ' . $ex->getMessage());
            $view_data['shift_summary'] = null;
            $view_data['due_tasks'] = [];
            $view_data['end_tasks'] = [];
            return view('cash_register.close_register_modal')->with($view_data)->render();
        }
    }

    /**
     * Auto shift-notes live in the close modal? Strictly the config flag.
     * Deliberately NOT auto-on for admins: the live close modal must stay
     * byte-identical to the original for EVERYONE until launch, so nothing
     * can interfere with cashiers closing their registers. Admins preview
     * the summary on the dedicated /shift-notes/preview page instead, which
     * never touches the POS close flow. Never throws.
     */
    private function shiftNotesEnabled(): bool
    {
        try {
            return (bool) config('nivessa.shift_notes_enabled');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Admin-only guard for the shift-notes settings screen. */
    private function requireShiftNotesAdmin(): void
    {
        $u = auth()->user();
        $is_admin = false;
        try {
            $is_admin = $u && ($u->can('superadmin') || $u->hasAnyPermission('Admin#' . $u->business_id));
        } catch (\Throwable $e) {
        }
        if (!$is_admin) {
            abort(403, 'Unauthorized action.');
        }
    }

    /** Path to the gitignored shift-notes settings file (per server). */
    private function shiftNotesSettingsFile(): string
    {
        return storage_path('app/shift-notes/settings.json');
    }

    /** Resolved #shift-notes webhook: .env wins, else the admin-set file. */
    private function shiftNotesWebhook(): string
    {
        $env = trim((string) config('nivessa.shift_notes_slack_webhook', ''));
        if ($env !== '') {
            return $env;
        }
        try {
            $file = $this->shiftNotesSettingsFile();
            if (is_file($file)) {
                $data = json_decode((string) file_get_contents($file), true) ?: [];
                return trim((string) ($data['slack_webhook'] ?? ''));
            }
        } catch (\Throwable $e) {
        }
        return '';
    }

    /** Settings screen: paste the #shift-notes Slack webhook (admin only). */
    public function shiftNotesSettings()
    {
        $this->requireShiftNotesAdmin();
        $webhook = $this->shiftNotesWebhook();
        $masked = $webhook !== ''
            ? '…' . substr($webhook, -8)
            : '';
        $env_locked = trim((string) config('nivessa.shift_notes_slack_webhook', '')) !== '';
        return view('cash_register.shift_notes_settings', compact('masked', 'env_locked'));
    }

    /**
     * Admin-only standalone preview of the auto shift summary. Builds the
     * summary for the most recent register (open or just-closed) so Sarah
     * can see exactly what the cashier will get at close — WITHOUT touching
     * the live POS close modal. Never persists or posts anything.
     */
    public function shiftNotesPreview()
    {
        $this->requireShiftNotesAdmin();
        $business_id = request()->session()->get('user.business_id');

        $shift_summary = null;
        $register = null;
        $error = null;
        try {
            $register = \DB::table('cash_registers')
                ->where('business_id', $business_id)
                ->orderByDesc('id')
                ->first();
            if ($register) {
                $open_time = (string) $register->created_at;
                $close_time = !empty($register->closed_at)
                    ? (string) $register->closed_at
                    : \Carbon::now()->toDateTimeString();
                $shift_summary = $this->buildShiftSummary(
                    $business_id, $register->user_id, $register->location_id, $open_time, $close_time
                );
            } else {
                $error = 'No registers found yet to preview.';
            }
        } catch (\Throwable $ex) {
            \Log::warning('shiftNotesPreview failed: ' . $ex->getMessage());
            $error = 'Could not build the preview: ' . $ex->getMessage();
        }

        return view('cash_register.shift_notes_preview', compact('shift_summary', 'error'));
    }

    /** Save the webhook to the gitignored settings file (admin only). */
    public function saveShiftNotesSettings(Request $request)
    {
        $this->requireShiftNotesAdmin();
        $url = trim((string) $request->input('slack_webhook'));

        if ($url !== '' && strpos($url, 'https://hooks.slack.com/') !== 0) {
            return redirect()->back()->with('status', [
                'success' => 0,
                'msg' => 'That does not look like a Slack incoming-webhook URL (should start with https://hooks.slack.com/).',
            ]);
        }

        $file = $this->shiftNotesSettingsFile();
        if (!is_dir(dirname($file))) {
            @mkdir(dirname($file), 0775, true);
        }
        file_put_contents($file, json_encode(['slack_webhook' => $url], JSON_PRETTY_PRINT));

        return redirect()->back()->with('status', [
            'success' => 1,
            'msg' => $url === '' ? 'Webhook cleared.' : 'Shift-notes Slack webhook saved.',
        ]);
    }

    /**
     * Staff-facing "End Shift" page for non-cashier roles who don't close a
     * register but still want their shift auto-summarized to #shift-notes —
     * e.g. Zella (pricing/listing) and Nick (fulfillment). Standalone page;
     * it never touches the POS close flow, so it can't endanger cashiers.
     */
    public function endShiftForm()
    {
        $business_id = request()->session()->get('user.business_id');
        $user = auth()->user();
        list($start, $end) = $this->defaultShiftWindow();

        $shift_summary = null;
        $error = null;
        try {
            $shift_summary = $this->buildShiftSummary(
                $business_id, $user->id, null,
                $start->toDateTimeString(), $end->toDateTimeString()
            );
            $this->mergeFulfillmentCounts($shift_summary, $user, $start);
        } catch (\Throwable $ex) {
            \Log::warning('endShiftForm summary failed: ' . $ex->getMessage());
            $error = 'Could not build your shift summary: ' . $ex->getMessage();
        }

        $employee = $this->cashierDisplayName($user);
        $webhook_set = $this->shiftNotesWebhook() !== '';

        return view('cash_register.shift_notes_end', compact(
            'shift_summary', 'error', 'employee', 'webhook_set'
        ));
    }

    /**
     * Build + post the current user's shift note to #shift-notes. Optional
     * shift_start / shift_end (HH:MM today) define the window; otherwise
     * today 00:00 -> now. Always records a JSON copy; the Slack post degrades
     * gracefully if the webhook isn't set yet.
     */
    public function endShift(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $user = auth()->user();
        list($start, $end) = $this->resolveShiftWindow($request);

        try {
            $summary = $this->buildShiftSummary(
                $business_id, $user->id, null,
                $start->toDateTimeString(), $end->toDateTimeString()
            );
            $this->mergeFulfillmentCounts($summary, $user, $start);
        } catch (\Throwable $ex) {
            \Log::warning('endShift summary failed: ' . $ex->getMessage());
            return redirect()->back()->with('status', [
                'success' => 0,
                'msg' => 'Could not build your shift summary. Nothing was posted.',
            ]);
        }

        $payload = [
            'register_id' => null,
            'business_id' => $business_id,
            'employee' => $this->cashierDisplayName($user),
            'location' => null,
            'shift_start' => $start->toDateTimeString(),
            'shift_end' => $end->toDateTimeString(),
            'summary' => $summary,
            'note' => trim((string) $request->input('note', '')),
            'posted_to_slack' => false,
            'created_at' => \Carbon::now()->toDateTimeString(),
        ];

        $posted = $this->postShiftNoteToSlack($payload);
        $payload['posted_to_slack'] = $posted;

        // Time clock: End Shift no longer clocks you out (Sarah 10/29) - you
        // clock out when you leave; a forgotten clock-out ends at this time.
        try {
            \App\Services\TimeClockService::markShiftEnded($user->id, 'end_shift');
        } catch (\Throwable $ex) {
            \Log::warning('time clock end-shift hook failed: ' . $ex->getMessage());
        }

        // Nick (shipping): his End Shift posts the daily shipping summary to
        // #shipping + Sarah's DM (Sarah, 2026-10-12). Runs after the shift
        // note; once per day on the website side; failures logged, ignored.
        if (\App\Services\ShippingShiftNotifier::isShippingStaff($user)) {
            \App\Services\ShippingShiftNotifier::postSummary('end_shift');
        }

        // Durable record (no migration), same folder as register closes.
        try {
            $date = \Carbon::now()->format('Y-m-d');
            $dir = storage_path('app/shift-notes/' . $date);
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $file = $dir . '/endshift-' . $user->id . '-' . \Carbon::now()->format('His') . '.json';
            file_put_contents($file, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } catch (\Throwable $e) {
            \Log::warning('endShift persist failed: ' . $e->getMessage());
        }

        if ($posted) {
            return redirect()->back()->with('status', [
                'success' => 1,
                'msg' => 'Shift note posted to #shift-notes.',
            ]);
        }
        return redirect()->back()->with('status', [
            'success' => 0,
            'msg' => $this->shiftNotesWebhook() === ''
                ? 'Your shift was recorded, but the #shift-notes Slack webhook is not set yet — nothing was posted. An admin can add it under Shift Notes settings.'
                : 'Your shift was recorded but the Slack post did not go through. Please try again.',
        ]);
    }

    /**
     * Inventory staff who clocked out without posting (Sarah 12/28/26): the
     * same note End Shift makes, for the hours not in a note yet. Called by
     * InventoryShiftNote::onClockOut, after the clock-out is saved.
     */
    public function postClockOutNote($user, int $business_id, string $store, string $from, string $to): void
    {
        $payload = [
            'register_id' => null,
            'business_id' => $business_id,
            'employee' => $this->cashierDisplayName($user),
            'location' => $store !== '' ? $store : null,
            'shift_start' => $from,
            'shift_end' => $to,
            'summary' => $this->buildShiftSummary($business_id, $user->id, null, $from, $to),
            'note' => '',
            'source' => 'clock_out',
            'created_at' => \Carbon::now()->toDateTimeString(),
        ];
        $payload['posted_to_slack'] = $this->postShiftNoteToSlack($payload);
        $dir = storage_path('app/shift-notes/' . \Carbon::now()->format('Y-m-d'));
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        file_put_contents($dir . '/endshift-' . $user->id . '-' . \Carbon::now()->format('His') . '.json',
            json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    /** Today 00:00 -> now, in the app timezone. */
    private function defaultShiftWindow(): array
    {
        $tz = config('app.timezone');
        return [\Carbon::today($tz), \Carbon::now($tz)];
    }

    /** Window from optional HH:MM inputs (today); falls back to the default. */
    private function resolveShiftWindow(Request $request): array
    {
        list($start, $end) = $this->defaultShiftWindow();
        $tz = config('app.timezone');
        $s = trim((string) $request->input('shift_start', ''));
        $e = trim((string) $request->input('shift_end', ''));
        try {
            if ($s !== '' && preg_match('/^\d{1,2}:\d{2}$/', $s)) {
                $start = \Carbon::today($tz)->setTimeFromTimeString($s . ':00');
            }
            if ($e !== '' && preg_match('/^\d{1,2}:\d{2}$/', $e)) {
                $end = \Carbon::today($tz)->setTimeFromTimeString($e . ':00');
            }
        } catch (\Throwable $ex) {
            return $this->defaultShiftWindow();
        }
        if ($end->lessThanOrEqualTo($start)) {
            return $this->defaultShiftWindow();
        }
        return [$start, $end];
    }

    /**
     * Fulfillment staff (Nick) ship on nivessa.com, not the ERP, so their
     * picked/shipped come from the website backend — same source and
     * Nick-by-first-name convention as the Employee Productivity report.
     * No-ops on any failure so it can never block the shift note.
     */
    private function mergeFulfillmentCounts(array &$summary, $user, $day): void
    {
        $first = strtolower(trim((string) ($user->first_name ?? '')));
        if ($first === '') {
            $first = strtolower(trim(explode(' ', (string) ($user->full_name ?? ''))[0] ?? ''));
        }
        if ($first !== 'nick') {
            return;
        }
        try {
            $base = rtrim((string) config('nivessa.website_api_url', 'https://nivessa.com'), '/');
            $key = trim((string) config('nivessa.website_api_key', ''));
            if ($key === '') {
                return;
            }
            $date = $day->format('Y-m-d');
            $url = $base . '/api/v1/admin/fulfillment-counts'
                . '?start_date=' . urlencode($date) . '&end_date=' . urlencode($date);
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => ['X-API-Key: ' . $key, 'Accept: application/json'],
                CURLOPT_TIMEOUT => 10,
                CURLOPT_CONNECTTIMEOUT => 5,
            ]);
            $resp = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code >= 200 && $code < 300 && is_string($resp) && $resp !== '') {
                $body = json_decode($resp, true) ?: [];
                if (!empty($body['success'])) {
                    $summary['packages_picked_count'] =
                        (int) ($body['picked_items'] ?? 0) + (int) ($body['packed_items'] ?? 0);
                    $summary['packages_shipped_count'] = (int) ($body['shipped_orders'] ?? 0);
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('endShift fulfillment fetch failed: ' . $e->getMessage());
        }
    }

    /**
     * Build the auto-populated shift summary for one cashier's shift:
     * sales rung, items added via the mass-add form, items entered on the
     * purchase form, and labels printed (count, total value, category mix).
     * Mirrors the per-user queries in the Employee Productivity report,
     * scoped to a single user + this shift's time window.
     */
    private function buildShiftSummary($business_id, $user_id, $location_id, $open_time, $close_time): array
    {
        $sells = \DB::table('transactions')
            ->where('business_id', $business_id)
            ->where('created_by', $user_id)
            ->where('type', 'sell')
            ->where('status', 'final')
            ->whereBetween('created_at', [$open_time, $close_time]);
        $sales = (float) (clone $sells)->sum('final_total');
        $transactions_count = (int) $sells->count();

        $mass_add_count = 0;
        if (\Schema::hasColumn('products', 'added_via')) {
            $mass_add_count = (int) \DB::table('products')
                ->where('business_id', $business_id)
                ->where('created_by', $user_id)
                ->where('added_via', 'mass_add')
                ->whereBetween('created_at', [$open_time, $close_time])
                ->count();
        }

        $purchase_add_count = (int) \DB::table('purchase_lines as pl')
            ->join('transactions as t', 'pl.transaction_id', '=', 't.id')
            ->where('t.business_id', $business_id)
            ->where('t.created_by', $user_id)
            ->whereIn('t.type', ['purchase', 'opening_stock', 'purchase_transfer'])
            ->whereBetween('t.transaction_date', [$open_time, $close_time])
            ->count();

        // New customer accounts created this shift. contacts.created_by is the
        // cashier who added them. Counts walk-in customer signups plus buy-desk
        // sellers (BuyFromCustomer saves those as type 'both'), i.e. every new
        // person this cashier put into the system.
        $customer_accounts_created = (int) \DB::table('contacts')
            ->where('business_id', $business_id)
            ->where('created_by', $user_id)
            ->whereIn('type', ['customer', 'both'])
            ->whereBetween('created_at', [$open_time, $close_time])
            ->count();

        // Buy-from-customer purchases accepted this shift + total paid out. The
        // payout is cash or store credit per payout_type; sum whichever applies
        // (final_amount_paid is written into the matching final_offer_* column
        // on accept, so this is what was actually handed over). Guarded on the
        // table existing so servers pre-dating BFC don't error.
        $buys_count = 0;
        $buys_amount = 0.0;
        if (\Schema::hasTable('buy_customer_offers')) {
            $accepted = \DB::table('buy_customer_offers')
                ->where('business_id', $business_id)
                ->where('created_by', $user_id)
                ->where('status', 'accepted')
                ->whereBetween('accepted_at', [$open_time, $close_time])
                ->get(['payout_type', 'final_offer_cash', 'final_offer_credit']);
            $buys_count = (int) $accepted->count();
            foreach ($accepted as $o) {
                $buys_amount += $o->payout_type === 'store_credit'
                    ? (float) $o->final_offer_credit
                    : (float) $o->final_offer_cash;
            }
        }

        // Labels printed = products put out from the supplier this shift.
        // LabelsController@preview logs one activity_log row per print run
        // with qty + value + category mix in properties.
        $labels_printed_count = 0;
        $labels_value = 0.0;
        $labels_value_sealed = 0.0;
        $labels_value_used = 0.0;
        $labels_categories = [];
        $label_rows = \DB::table('activity_log')
            ->where('description', 'labels_printed')
            ->where('business_id', $business_id)
            ->where('causer_id', $user_id)
            ->whereBetween('created_at', [$open_time, $close_time])
            ->pluck('properties');
        foreach ($label_rows as $props) {
            $d = json_decode($props, true) ?: [];
            $labels_printed_count += (int) ($d['qty'] ?? 0);
            // Runs logged before the LabelsController price guard can carry a
            // barcode-as-price item ($8.7 trillion on 10/11); drop their value.
            if ((float) ($d['value'] ?? 0) > 100000 * max(1, (int) ($d['qty'] ?? 0))
                || (float) ($d['value_used'] ?? 0) > 100000 * max(1, (int) ($d['qty'] ?? 0))) {
                $d['value'] = $d['value_sealed'] = $d['value_used'] = 0;
            }
            $labels_value += (float) ($d['value'] ?? 0);
            // Sealed/used split is only on runs logged after 2026-07-06; older
            // rows lack the keys, so these sums cover just the split-aware runs.
            $labels_value_sealed += (float) ($d['value_sealed'] ?? 0);
            $labels_value_used += (float) ($d['value_used'] ?? 0);
            foreach (($d['categories'] ?? []) as $k => $c) {
                $labels_categories[$k] = ($labels_categories[$k] ?? 0) + (int) $c;
            }
        }
        arsort($labels_categories);

        // Packages picked / shipped this shift. Same source as the Employee
        // Productivity report: activity_log rows where this user flipped a
        // transaction's shipping_status into "packed"/"shipped". Counts
        // distinct transactions per state. Almost always 0 for cashiers
        // (shipping is Nick on nivessa.com, not the ERP) — surfaced only
        // when non-zero so the panel stays clean.
        $packages_picked = [];
        $packages_shipped = [];
        $shipping_edits = \DB::table('activity_log')
            ->where('description', 'shipping_edited')
            ->where('business_id', $business_id)
            ->where('subject_type', 'App\\Transaction')
            ->where('causer_id', $user_id)
            ->whereBetween('created_at', [$open_time, $close_time])
            ->select('subject_id', 'properties')
            ->get();
        foreach ($shipping_edits as $edit) {
            $p = json_decode($edit->properties, true) ?: [];
            $new = $p['attributes']['shipping_status'] ?? null;
            $old = $p['old']['shipping_status'] ?? null;
            if (!$new || $new === $old) {
                continue;
            }
            if ($new === 'packed') {
                $packages_picked[$edit->subject_id] = true;
            } elseif ($new === 'shipped') {
                $packages_shipped[$edit->subject_id] = true;
            }
        }

        // Tasks this cashier completed, and any project activity (joined,
        // started, completed) they logged this shift — so the Slack note
        // shows whether the close-register checklist was actually worked,
        // not just whether it was opened.
        $tasks_completed = [];
        if (\Schema::hasTable('weekly_tasks')) {
            $tasks_completed = \DB::table('weekly_tasks')
                ->where('business_id', $business_id)
                ->where('completed_by', $user_id)
                ->whereBetween('completed_at', [$open_time, $close_time])
                ->orderBy('completed_at')
                ->pluck('title')
                ->all();
        }

        $projects_completed = [];
        $projects_started = [];
        $projects_joined = [];
        if (\Schema::hasTable('projects')) {
            $projects_completed = \DB::table('projects')
                ->where('business_id', $business_id)
                ->where('completed_by', $user_id)
                ->whereBetween('completed_at', [$open_time, $close_time])
                ->orderBy('completed_at')
                ->pluck('title')
                ->all();

            // Only "started" if not also completed this shift, so a project
            // worked start-to-finish in one shift is reported once, as completed.
            $projects_started = \DB::table('projects')
                ->where('business_id', $business_id)
                ->where('started_by', $user_id)
                ->whereBetween('started_at', [$open_time, $close_time])
                ->whereNull('completed_at')
                ->orderBy('started_at')
                ->pluck('title')
                ->all();
        }
        if (\Schema::hasTable('project_contributors')) {
            $projects_joined = \DB::table('projects as p')
                ->join('project_contributors as pc', 'pc.project_id', '=', 'p.id')
                ->where('p.business_id', $business_id)
                ->where('pc.user_id', $user_id)
                ->whereBetween('pc.joined_at', [$open_time, $close_time])
                ->orderBy('pc.joined_at')
                ->pluck('p.title')
                ->all();
        }

        // Manager duty (Sarah 10/13): add the store picture for the shift:
        // all register sales at their store and the registers closed there.
        // Cheap (two indexed queries), only for the manager's own summary.
        $manager = null;
        try {
            if (session('pos_duty') === 'manager' && (int) $user_id === (int) auth()->id()) {
                $mLoc = (int) (session('pos_duty_location_id') ?: $location_id);
                if ($mLoc) {
                    $storeSells = \DB::table('transactions')
                        ->where('business_id', $business_id)
                        ->where('location_id', $mLoc)
                        ->where('type', 'sell')
                        ->where('status', 'final')
                        ->whereBetween('created_at', [$open_time, $close_time]);
                    $manager = [
                        'store' => (string) (session('pos_duty_location_label') ?: ''),
                        'store_sales' => round((float) (clone $storeSells)->sum('final_total'), 2),
                        'store_transactions' => (int) (clone $storeSells)->count(),
                        'registers_closed' => (int) \DB::table('cash_registers')
                            ->where('business_id', $business_id)
                            ->where('location_id', $mLoc)
                            ->where('status', 'close')
                            ->whereBetween('closed_at', [$open_time, $close_time])
                            ->count(),
                    ];
                }
            }
        } catch (\Throwable $ex) {
            \Log::warning('manager shift summary failed: ' . $ex->getMessage());
            $manager = null;
        }

        return [
            'manager' => $manager,
            'inventory' => \App\Services\InventoryShiftNote::build((int) $business_id, (int) $user_id, (string) $open_time, (string) $close_time),
            'sales' => round($sales, 2),
            'transactions_count' => $transactions_count,
            'mass_add_count' => $mass_add_count,
            'purchase_add_count' => $purchase_add_count,
            'customer_accounts_created' => $customer_accounts_created,
            'buys_count' => $buys_count,
            'buys_amount' => round($buys_amount, 2),
            'labels_printed_count' => $labels_printed_count,
            'labels_value' => round($labels_value, 2),
            'labels_value_sealed' => round($labels_value_sealed, 2),
            'labels_value_used' => round($labels_value_used, 2),
            'labels_categories' => $labels_categories,
            'packages_picked_count' => count($packages_picked),
            'packages_shipped_count' => count($packages_shipped),
            'tasks_completed' => array_values($tasks_completed),
            'projects_completed' => array_values($projects_completed),
            'projects_started' => array_values($projects_started),
            'projects_joined' => array_values($projects_joined),
        ];
    }

    /**
     * Persist the shift note (auto summary + the cashier's free-text note)
     * to storage/app/shift-notes/ at close. JSON file per close — no
     * migration, no extra table. This is the durable record the eventual
     * Slack auto-poster will read; for now it just captures the data so
     * the feature can be validated before going live. Never throws into
     * the caller (caller wraps in try/catch as well).
     */
    /**
     * Combine the cashier's structured close-out fields — what we're running
     * low on, weird occurrences, and free-text comments — into the single
     * closing_note string. Each non-empty part is labeled so it reads the same
     * in register_details and the #shift-notes Slack post; the comments box is
     * left unlabeled to preserve the legacy plain-note look. Returns null when
     * every part is blank.
     */
    private function composeClosingNote($runningLow, $weird, $comments): ?string
    {
        $runningLow = trim((string) $runningLow);
        $weird = trim((string) $weird);
        $comments = trim((string) $comments);

        $parts = [];
        if ($runningLow !== '') {
            $parts[] = 'Running low on: ' . $runningLow;
        }
        if ($weird !== '') {
            $parts[] = 'Weird occurrences: ' . $weird;
        }
        if ($comments !== '') {
            $parts[] = $comments;
        }

        return empty($parts) ? null : implode("\n", $parts);
    }

    private function persistShiftNote(Request $request, $register, $user_id, $note): void
    {
        $business_id = $request->session()->get('user.business_id');
        $open_time = (string) $register->created_at;
        $close_time = \Carbon::now()->toDateTimeString();

        $summary = $this->buildShiftSummary($business_id, $user_id, $register->location_id, $open_time, $close_time);
        $location = \App\BusinessLocation::find($register->location_id);

        $payload = [
            'register_id' => $register->id,
            'business_id' => $business_id,
            'employee' => $this->cashierDisplayName(\App\User::find($user_id)),
            'location' => $location->name ?? null,
            'shift_start' => $open_time,
            'shift_end' => $close_time,
            'summary' => $summary,
            'note' => $note,
            'posted_to_slack' => false,
            'created_at' => $close_time,
        ];

        // Auto-post to the #shift-notes Slack channel, replacing the manual
        // copy/paste. Never throws — a Slack outage must not affect the
        // close. Skips silently if no webhook is configured (so the feature
        // captures JSON now and starts posting the moment the webhook is
        // set). The webhook itself is channel-bound to #shift-notes.
        $payload['posted_to_slack'] = $this->postShiftNoteToSlack($payload);

        $date = \Carbon::now()->format('Y-m-d');
        $dir = storage_path('app/shift-notes/' . $date);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $file = $dir . '/register-' . $register->id . '-' . \Carbon::now()->format('His') . '.json';
        file_put_contents($file, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Post a shift note to the #shift-notes Slack channel via an incoming
     * webhook. Returns true on a 2xx response, false on any failure or when
     * no webhook is configured. Never throws.
     */
    private function postShiftNoteToSlack(array $payload): bool
    {
        $webhook = $this->shiftNotesWebhook();
        if ($webhook === '') {
            return false;
        }
        try {
            $text = $this->formatShiftNoteForSlack($payload);
            $ch = curl_init($webhook);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_POSTFIELDS => json_encode(['text' => $text]),
                CURLOPT_TIMEOUT => 4,
                CURLOPT_CONNECTTIMEOUT => 3,
            ]);
            curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            return $code >= 200 && $code < 300;
        } catch (\Throwable $e) {
            \Log::warning('postShiftNoteToSlack failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Render a shift note as Slack mrkdwn in the short, scannable format
     * Sarah signed off on 2026-10-08: one bold header line, then one
     * emoji-led line per stat with the headline number in bold, then the
     * cashier's free-text note.
     */
    private function formatShiftNoteForSlack(array $payload): string
    {
        $s = $payload['summary'] ?? [];
        $tz = config('app.timezone');
        $start = \Carbon::parse($payload['shift_start'])->setTimezone($tz);
        $end = \Carbon::parse($payload['shift_end'])->setTimezone($tz);
        $money = function ($v) {
            return '$' . number_format((float) $v, 0);
        };

        // Header: first name · Store · Thu 10/8, 2:33 to 6:36 PM
        $first = trim(explode(' ', trim((string) ($payload['employee'] ?? '')))[0] ?? '');
        $head = [$first !== '' ? $first : 'Cashier'];
        if (!empty($payload['location'])) {
            $head[] = ucwords((string) $payload['location']);
        }
        $head[] = $start->format('D n/j, g:i')
            . ($start->format('A') !== $end->format('A') ? ' ' . $start->format('A') : '')
            . ' to ' . $end->format('g:i A');
        $lines = ['*' . implode(' · ', $head) . '*', ''];

        // Skip Sales entirely for staff who never ring a sale.
        if ((float) ($s['sales'] ?? 0) > 0 || !empty($s['transactions_count'])) {
            $txns = (int) ($s['transactions_count'] ?? 0);
            $sales = (float) ($s['sales'] ?? 0);
            $lines[] = ':moneybag: Sold *' . $money($sales) . '*'
                . ($txns > 0
                    ? ' (' . $txns . ' sale' . ($txns == 1 ? '' : 's')
                        . ' · $' . number_format($sales / $txns, 2) . ' avg)'
                    : '');
        }

        $cats = $s['labels_categories'] ?? [];
        $labeled = (int) ($s['labels_printed_count'] ?? 0);
        if (!empty($cats) || $labeled > 0) {
            // Roll "Vinyl - Sealed › Pop" up to its format ("Vinyl - Sealed")
            // and tally genres across formats.
            $groups = [];
            $genres = [];
            $genreLabel = [];
            foreach ($cats as $name => $cnt) {
                $bits = preg_split('/\s*›\s*/u', (string) $name);
                $format = trim($bits[0]);
                if ($format !== '') {
                    $groups[$format] = ($groups[$format] ?? 0) + (int) $cnt;
                }
                $genre = isset($bits[1]) ? trim($bits[1]) : '';
                if ($genre !== '') {
                    $key = mb_strtolower($genre);
                    if (!isset($genreLabel[$key])) {
                        $genreLabel[$key] = $genre;
                    }
                    $genres[$key] = ($genres[$key] ?? 0) + (int) $cnt;
                }
            }
            arsort($groups);
            arsort($genres);

            $count = $labeled > 0 ? $labeled : array_sum($groups);
            $extra = [];
            $value = (float) ($s['labels_value'] ?? 0);
            if ($value > 0) {
                $extra[] = $money($value) . ' worth';
            }
            $detail = [];
            if (!empty($groups)) {
                // "Vinyl - Sealed" -> "sealed vinyl", "CD - Used" -> "used CD"
                $top = (string) array_key_first($groups);
                if (preg_match('/^(.+?)\s*-\s*(Sealed|Used|New)$/i', $top, $m)) {
                    $fmt = strtoupper($m[1]) === $m[1] ? $m[1] : mb_strtolower($m[1]);
                    $top = mb_strtolower($m[2]) . ' ' . $fmt;
                } elseif (strtoupper($top) !== $top) {
                    $top = mb_strtolower($top);
                }
                $detail[] = 'mostly ' . $top;
            }
            $topGenres = [];
            foreach (array_slice($genres, 0, 3, true) as $key => $cnt) {
                $topGenres[] = $genreLabel[$key];
            }
            if (!empty($topGenres)) {
                $detail[] = implode(', ', $topGenres);
            }
            if (!empty($detail)) {
                $extra[] = implode(' · ', $detail);
            }
            $lines[] = ':package: Put out *' . $count . ' item' . ($count == 1 ? '' : 's') . '*'
                . (!empty($extra) ? ' (' . implode(', ', $extra) . ')' : '');
        }

        if (!empty($s['buys_count'])) {
            $bc = (int) $s['buys_count'];
            $lines[] = ':shopping_trolley: Bought in *' . $bc . ' purchase' . ($bc == 1 ? '' : 's') . '*'
                . ' (' . $money($s['buys_amount'] ?? 0) . ' paid out)';
        }

        $mass = (int) ($s['mass_add_count'] ?? 0);
        $bought = (int) ($s['purchase_add_count'] ?? 0);
        if ($mass + $bought > 0) {
            $how = [];
            if ($mass > 0) {
                $how[] = $mass . ' mass-added';
            }
            if ($bought > 0) {
                $how[] = $bought . ' purchased';
            }
            $n = $mass + $bought;
            $lines[] = ':memo: Entered *' . $n . ' new item' . ($n == 1 ? '' : 's') . '* in the ERP'
                . ' (' . implode(' · ', $how) . ')';
        }

        foreach (\App\Services\InventoryShiftNote::lines($s['inventory'] ?? null) as $l) {
            $lines[] = ':' . $l[0] . ': ' . $l[1];
        }

        if (!empty($s['manager']) && is_array($s['manager'])) {
            $m = $s['manager'];
            $lines[] = ':office: Managed' . ($m['store'] !== '' ? ' *' . $m['store'] . '*' : '') . ': store sales '
                . $money($m['store_sales'] ?? 0) . ' across ' . (int) ($m['store_transactions'] ?? 0) . ' sales, '
                . (int) ($m['registers_closed'] ?? 0) . ' register close' . ((int) ($m['registers_closed'] ?? 0) === 1 ? '' : 's');
        }

        if (!empty($s['customer_accounts_created'])) {
            $n = (int) $s['customer_accounts_created'];
            $lines[] = ':bust_in_silhouette: Signed up *' . $n . ' new customer' . ($n == 1 ? '' : 's') . '*';
        }

        $fulfil = [];
        if (!empty($s['packages_picked_count'])) {
            $fulfil[] = 'picked *' . (int) $s['packages_picked_count'] . '*';
        }
        if (!empty($s['packages_shipped_count'])) {
            $fulfil[] = 'shipped *' . (int) $s['packages_shipped_count'] . '*';
        }
        if (!empty($fulfil)) {
            $lines[] = ':truck: ' . ucfirst(implode(', ', $fulfil)) . ' packages';
        }

        // Always state tasks: "none" tells a manager the checklist was skipped.
        $tasksCompleted = $s['tasks_completed'] ?? [];
        $lines[] = ':white_check_mark: ' . (empty($tasksCompleted)
            ? 'Tasks completed: none'
            : 'Tasks completed (' . count($tasksCompleted) . '): ' . implode(', ', $tasksCompleted));

        $projectBits = [];
        if (!empty($s['projects_completed'])) {
            $projectBits[] = 'completed ' . implode(', ', $s['projects_completed']);
        }
        if (!empty($s['projects_started'])) {
            $projectBits[] = 'started ' . implode(', ', $s['projects_started']);
        }
        if (!empty($s['projects_joined'])) {
            $projectBits[] = 'joined ' . implode(', ', $s['projects_joined']);
        }
        if (!empty($projectBits)) {
            $lines[] = ':clipboard: Projects: ' . implode(' · ', $projectBits);
        }

        $note = trim((string) ($payload['note'] ?? ''));
        if ($note !== '') {
            $lines[] = "\n" . $note;
        }

        return implode("\n", $lines);
    }

    /**
     * Find Clover swipes during this cashier's shift whose amount
     * matched an ERP sale within 25¢ + 10min but drifted by more than
     * 5¢. These are the "you typed the wrong amount" tells: same sale,
     * but Clover charged a different number than the POS recorded.
     *
     * Returns an array of ['ts', 'clover_amount', 'erp_amount', 'diff']
     * pairs. Negative diff = Clover undercharged.
     */
    private function detectShiftKeyingErrors($business_id, $user_id, $location_id, $open_time, $close_time): array
    {
        $cps = \DB::table('clover_payments as cp')
            ->where('cp.business_id', $business_id)
            ->where(function ($q) {
                $q->whereNull('cp.result')->orWhere('cp.result', 'SUCCESS')->orWhere('cp.result', 'APPROVED');
            })
            ->where('cp.paid_at', '>=', $open_time)
            ->where('cp.paid_at', '<=', $close_time)
            ->when($location_id, function ($q) use ($location_id) {
                $q->where(function ($q2) use ($location_id) {
                    $q2->where('cp.location_id', $location_id)->orWhereNull('cp.location_id');
                });
            })
            ->orderBy('cp.paid_at')
            ->get(['cp.id', 'cp.paid_at as ts', 'cp.amount']);

        if ($cps->isEmpty()) return [];

        $sells = \DB::table('transactions as t')
            ->where('t.business_id', $business_id)
            ->where('t.type', 'sell')
            ->where('t.status', 'final')
            ->where('t.created_by', $user_id)
            ->where('t.transaction_date', '>=', $open_time)
            ->where('t.transaction_date', '<=', $close_time)
            ->when($location_id, fn($q) => $q->where('t.location_id', $location_id))
            ->get(['t.id', 't.transaction_date as ts', 't.final_total']);

        if ($sells->isEmpty()) return [];

        $toCents = function ($x) { return (int) round(((float) $x) * 100); };
        $claimed = [];
        $errors  = [];
        foreach ($cps as $cp) {
            $cpTs = strtotime((string) $cp->ts);
            $cpC  = $toCents($cp->amount);
            $bestId = null; $bestScore = PHP_INT_MAX; $bestAbs = 0; $bestERP = 0;
            foreach ($sells as $s) {
                if (isset($claimed[$s->id])) continue;
                $erpC = $toCents($s->final_total);
                $abs = abs($cpC - $erpC);
                if ($abs > 25) continue;
                $td = abs(strtotime((string) $s->ts) - $cpTs);
                if ($td > 1800) continue; // 30min window — slow typers
                $score = $abs * 1000 + $td;
                if ($score < $bestScore) {
                    $bestScore = $score; $bestId = $s->id; $bestAbs = $abs;
                    $bestERP = (float) $s->final_total;
                }
            }
            if ($bestId !== null && $bestAbs > 5) {
                $claimed[$bestId] = true;
                $errors[] = [
                    'ts' => $cp->ts,
                    'clover_amount' => round((float) $cp->amount, 2),
                    'erp_amount'    => round($bestERP, 2),
                    'diff'          => round(((float) $cp->amount) - $bestERP, 2),
                ];
            } elseif ($bestId !== null) {
                $claimed[$bestId] = true; // claim clean matches so they don't re-pair
            }
        }
        return $errors;
    }

    /**
     * Closes currently opened register.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function postCloseRegister(Request $request)
    {
        if (!auth()->user()->can('close_cash_register')) {
            abort(403, 'Unauthorized action.');
        }

        $register_closed = false;
        try {
            //Disable in demo
            if (config('app.env') == 'demo') {
                $output = ['success' => 0,
                                'msg' => 'Feature disabled in demo!!'
                            ];
                return redirect()->action('HomeController@index')->with('status', $output);
            }
            
            $input = $request->only(['closing_amount', 'total_card_slips', 'total_cheques', 'closing_note']);
            // The close screen now splits the cashier's note into "what are we
            // running out of", "weird occurrences", and free-text comments.
            // Fold the three labeled parts back into the single closing_note
            // column so register_details + the #shift-notes Slack post read
            // them as one note. No-op when only the legacy comments box is sent.
            $input['closing_note'] = $this->composeClosingNote(
                $request->input('note_running_low'),
                $request->input('note_weird'),
                $input['closing_note'] ?? null
            );
            $input['closing_amount'] = $this->cashRegisterUtil->num_uf($input['closing_amount']);
            $user_id = $request->input('user_id');
            $input['closed_at'] = \Carbon::now()->format('Y-m-d H:i:s');
            $input['status'] = 'close';
            $input['denominations'] = !empty(request()->input('denominations')) ? json_encode(request()->input('denominations')) : null;

            // The close screen counts the drawer by bill denomination and
            // computes the total client-side. Recompute it server-side from
            // the posted counts so we don't trust the hidden closing_amount
            // field; falls back to the posted total when no counts are sent.
            $closeDenoms = request()->input('denominations');
            if (is_array($closeDenoms)) {
                $denomTotal = 0.0;
                foreach ($closeDenoms as $face => $qty) {
                    $denomTotal += ((float) $face) * max(0, (int) $qty);
                }
                $input['closing_amount'] = round($denomTotal, 2);
            }

            // Capture how much cash the cashier moved to the safe at close.
            // Additive against whatever was already dropped at open
            // (Sarah 2026-05-08) so the column tracks total drops for the
            // shift — important when the cashier drops both at open
            // (drawer started heavy) and again at close. A blank/zero
            // close drop preserves the open drop instead of clobbering it.
            $rawDrop = $request->input('safe_drop_amount');
            $closeDrop = ($rawDrop === null || $rawDrop === '')
                ? 0.0
                : (float) $this->cashRegisterUtil->num_uf($rawDrop);
            if (\Schema::hasColumn('cash_registers', 'safe_drop_amount') && $closeDrop > 0) {
                $input['safe_drop_amount'] = \DB::raw(
                    'COALESCE(safe_drop_amount, 0) + ' . (float) $closeDrop
                );
                // closeDrop == 0 → no change; leave whatever the open
                // drop wrote (or NULL/0 if there was no open drop).
            }

            // Capture the register before the update so the deposit log can
            // record its store + id (status flips to 'close' below).
            $openRegister = CashRegister::where('user_id', $user_id)
                                ->where('status', 'open')
                                ->latest('id')
                                ->first();

            CashRegister::where('user_id', $user_id)
                                ->where('status', 'open')
                                ->update($input);
            $register_closed = !empty($openRegister);

            // Log the close-time safe drop as its own deposit (assigns the
            // per-store deposit number the cashier wrote on the post-it).
            if ($closeDrop > 0 && $openRegister) {
                $this->recordDeposit(
                    $request->session()->get('user.business_id'),
                    $openRegister->location_id,
                    $openRegister->id,
                    $user_id,
                    $this->cashierDisplayName(\App\User::find($user_id)),
                    $closeDrop,
                    'close'
                );
            }

            // Auto shift-notes: write the shift summary + the cashier's note
            // to storage/app/shift-notes/ (Sarah). Gated + isolated in its
            // own try/catch so a failure here can never break the close.
            if ($this->shiftNotesEnabled() && $openRegister) {
                try {
                    $this->persistShiftNote($request, $openRegister, $user_id, $input['closing_note'] ?? null);
                } catch (\Throwable $ex) {
                    \Log::warning('persistShiftNote failed: ' . $ex->getMessage());
                }
            }

            // End-of-shift task check-off ("I did it / I didn't do it").
            // Isolated — never breaks the close.
            if ($openRegister) {
                \App\Http\Controllers\TaskController::recordEndOfShift(
                    $request->session()->get('user.business_id'),
                    $user_id,
                    $openRegister->id,
                    (array) $request->input('task_end', []),
                    (array) $request->input('task_end_reason', [])
                );
            }

            // Time clock: closing the register no longer clocks the cashier
            // out (Sarah 10/29 - they keep working a few minutes). A forgotten
            // clock-out ends at this time. Never breaks the close.
            if ($openRegister) {
                try {
                    \App\Services\TimeClockService::markShiftEnded($user_id, 'register_close');
                } catch (\Throwable $ex) {
                    \Log::warning('time clock register-close hook failed: ' . $ex->getMessage());
                }
                try {
                    \App\Services\TimeClockService::notePosIp($request, $openRegister->location_id, $user_id, 0);
                } catch (\Throwable $ex) {
                    \Log::info('time clock register-close ip note failed: ' . $ex->getMessage());
                }
            }

            // Change run (Sarah 2026-10-11): when the close count shows the
            // drawer low on $1s, $5s and coins, assign the store manager a
            // change-run task. Max once a week per store. Isolated so it
            // can never break the close.
            if ($openRegister && is_array($closeDenoms)) {
                try {
                    $this->maybePostChangeRun($openRegister, $closeDenoms, !empty($request->input('low_on_coins')));
                } catch (\Throwable $ex) {
                    \Log::warning('maybePostChangeRun failed: ' . $ex->getMessage());
                }
            }

            $output = ['success' => 1,
                            'msg' => __('cash_register.close_success')
                        ];
        } catch (\Exception $e) {
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
            $output = ['success' => 0,
                            'msg' => __("messages.something_went_wrong")
                        ];
        }

        // Closing the register ends every ERP login this cashier has, on every
        // computer, so nobody else can ring on their screen (Sarah
        // 2026-12-29). A manager closing someone else's stays signed in.
        if ($register_closed) {
            try {
                \App\Services\StaffSessions::endAll((int) $user_id);
                if ((int) $user_id === (int) auth()->id()) {
                    return $this->signOutAfterClose($request, !empty($output['success']));
                }
            } catch (\Throwable $ex) {
                \Log::error('sign out after register close failed: ' . $ex->getMessage());
            }
        }

        return redirect()->back()->with('status', $output);
    }

    /** Sign this browser out and say so on the login page. */
    private function signOutAfterClose(Request $request, bool $saved_all)
    {
        $user = auth()->user();
        $still_clocked_in = false;
        try {
            app(\App\Utils\BusinessUtil::class)->activityLog($user, 'logout');
            $still_clocked_in = (bool) \App\Services\TimeClockService::openPunch((int) $user->id);
        } catch (\Throwable $ex) {
            \Log::warning('register close sign-out extras failed: ' . $ex->getMessage());
        }

        $request->session()->flush();
        \Auth::logout();

        $to = redirect('/login')->with('register_closed', $saved_all ? 'saved' : 'partly');
        return $still_clocked_in ? $to->with('clock_out_reminder', true) : $to;
    }

    // A drawer is "low on change" only when it is low on ALL of these
    // (Sarah 2026-10-11): face value => minimum bill count.
    const CHANGE_MINIMUMS = [1 => 5, 5 => 2];

    /**
     * When the close count shows the drawer low on $1s AND $5s and
     * the cashier ticked "Low on coins",
     * create a "Change run" task for the store manager (Zak at Pico, Luis
     * at Hollywood) with the $100 bank breakdown, and note it in
     * #shift-notes. Max once every 7 days per store.
     */
    private function maybePostChangeRun($register, array $denoms, bool $lowOnCoins): void
    {
        if (!$lowOnCoins) {
            return;
        }
        $counts = [];
        foreach (self::CHANGE_MINIMUMS as $face => $min) {
            $counts[$face] = max(0, (int) ($denoms[(string) $face] ?? $denoms[$face] ?? 0));
            if ($counts[$face] >= $min) {
                return;
            }
        }

        $storeKey = \App\Utils\ChangeRunUtil::storeKey($register->location_id);
        if (!$storeKey || \App\Utils\ChangeRunUtil::ranThisWeek($register->business_id, $storeKey)) {
            return;
        }
        $storeLabel = $storeKey === 'pico' ? 'Pico' : 'Hollywood';

        $countLine = "The drawer closed with {$counts[1]} \$1s and {$counts[5]} \$5s, and is low on coins.";
        $task = \App\Utils\ChangeRunUtil::createTask($register->business_id, $storeKey, $countLine, $register->user_id);
        $owner = $task->owner;

        $webhook = $this->shiftNotesWebhook();
        if ($webhook === '') {
            return;
        }
        $who = $owner ? $owner->first_name : 'the manager';
        $text = "*{$storeLabel} is low on change.* {$countLine} A change run is assigned to {$who} (POS menu > Change run).";
        try {
            $ch = curl_init($webhook);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_POSTFIELDS => json_encode(['text' => $text]),
                CURLOPT_TIMEOUT => 4,
                CURLOPT_CONNECTTIMEOUT => 3,
            ]);
            curl_exec($ch);
            curl_close($ch);
        } catch (\Throwable $e) {
            \Log::warning('change run Slack post failed: ' . $e->getMessage());
        }
    }

    /** Store key ('pico'/'hollywood') for a business location id, or null if it doesn't match either. */
    private function storeKeyForLocation($location_id)
    {
        $location = BusinessLocation::find($location_id);
        if (!$location || !$location->name) {
            return null;
        }
        if (stripos($location->name, 'pico') !== false) {
            return 'pico';
        }
        if (stripos($location->name, 'holly') !== false) {
            return 'hollywood';
        }
        return null;
    }
}
