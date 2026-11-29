<?php

namespace App\Http\Controllers;

use App\Services\ConsignorPortal as CP;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * /consignor: supplier login + "what sold / what we owe you" page.
 * /consignment/suppliers: staff side (accounts, payouts). See App\Services\ConsignorPortal.
 */
class ConsignorPortalController extends Controller
{
    const SESSION_KEY = 'consignor_portal_user';

    protected function noStore($resp)
    {
        return $resp->header('Cache-Control', 'no-store, private')->header('X-Robots-Tag', 'noindex');
    }

    public function page(Request $request)
    {
        $u = (string) $request->session()->get(self::SESSION_KEY, '');
        $acct = $u !== '' ? CP::account($u) : null;
        if (!$acct) {
            return $this->noStore(response()->view('consignor_portal.login', ['error' => session('cp_error')]));
        }
        return $this->noStore(response()->view('consignor_portal.dashboard', [
            'acct' => $acct,
            'r'    => CP::report($acct),
        ]));
    }

    public function login(Request $request)
    {
        $u = strtolower(trim((string) $request->input('username')));
        $p = (string) $request->input('password');
        $acct = $u !== '' ? CP::account($u) : null;
        if (!$acct || !Hash::check($p, $acct['password_hash'] ?? '')) {
            return redirect('/consignor')->with('cp_error', 'Wrong username or password.');
        }
        $request->session()->regenerate();
        $request->session()->put(self::SESSION_KEY, $acct['username']);
        return redirect('/consignor');
    }

    public function logout(Request $request)
    {
        $request->session()->forget(self::SESSION_KEY);
        return redirect('/consignor');
    }

    // ---------- staff side ----------

    protected function requireAdmin(Request $request): int
    {
        $biz = (int) $request->session()->get('user.business_id');
        if (!auth()->user()->hasRole('Admin#' . $biz)) {
            abort(403, 'Unauthorized action.');
        }
        return $biz;
    }

    public function admin(Request $request)
    {
        $biz = $this->requireAdmin($request);
        $rows = [];
        foreach (CP::load()['accounts'] as $a) {
            if ((int) $a['business_id'] !== $biz) {
                continue;
            }
            $rows[] = ['acct' => $a, 'r' => CP::report($a)];
        }
        $suppliers = \App\Contact::where('business_id', $biz)->whereIn('type', ['supplier', 'both'])
            ->orderBy('name')->get(['id', 'name', 'supplier_business_name']);
        return view('consignor_portal.admin', compact('rows', 'suppliers'));
    }

    public function adminSave(Request $request)
    {
        $biz = $this->requireAdmin($request);
        $request->validate([
            'username'   => 'required|alpha_dash|max:40',
            'contact_id' => 'required|integer',
            'since'      => 'required|date',
            'tiers'      => 'required|string|max:200',
        ]);
        $u = strtolower(trim($request->input('username')));
        $contact = \App\Contact::where('business_id', $biz)->find((int) $request->input('contact_id'));
        $tiers = CP::parseTiers((string) $request->input('tiers'));
        if (!$contact || !$tiers) {
            return back()->with('error', 'Pick the supplier and enter payouts like 35:20, 45:30.');
        }
        $data = CP::load();
        $existing = $data['accounts'][$u] ?? null;
        if ($existing && (int) $existing['contact_id'] !== (int) $contact->id) {
            return back()->with('error', 'Username "' . $u . '" is already used by ' . $existing['name'] . '.');
        }
        $pw = (string) $request->input('password');
        if (!$existing && strlen($pw) < 4) {
            return back()->with('error', 'Enter a password (4+ characters) for the new login.');
        }
        $data['accounts'][$u] = array_merge($existing ?: ['payouts' => [], 'created_at' => date('Y-m-d H:i')], [
            'username'    => $u,
            'name'        => trim($contact->name ?: $contact->supplier_business_name),
            'business_id' => $biz,
            'contact_id'  => (int) $contact->id,
            'since'       => date('Y-m-d', strtotime($request->input('since'))),
            'tiers'       => $tiers,
        ]);
        if ($pw !== '') {
            $data['accounts'][$u]['password_hash'] = Hash::make($pw);
        }
        CP::save($data);
        return back()->with('status', 'Saved login "' . $u . '" for ' . $data['accounts'][$u]['name'] . '.');
    }

    public function adminPayout(Request $request)
    {
        $biz = $this->requireAdmin($request);
        $u = strtolower(trim((string) $request->input('username')));
        $amount = round((float) $request->input('amount'), 2);
        $data = CP::load();
        if (!isset($data['accounts'][$u]) || (int) $data['accounts'][$u]['business_id'] !== $biz || $amount == 0.0) {
            return back()->with('error', 'Enter an amount to record.');
        }
        $data['accounts'][$u]['payouts'][] = [
            'date'   => date('Y-m-d H:i'),
            'amount' => $amount,
            'note'   => trim((string) $request->input('note', '')),
            'by'     => auth()->id(),
        ];
        CP::save($data);
        return back()->with('status', 'Recorded $' . number_format($amount, 2) . ' paid to ' . $data['accounts'][$u]['name'] . '.');
    }
}
