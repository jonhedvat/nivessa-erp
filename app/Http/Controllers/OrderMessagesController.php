<?php

namespace App\Http\Controllers;

use App\Services\WebsiteBridge;
use Illuminate\Http\Request;

/**
 * Messages with website customers about their order (Sarah, 2026-12-27).
 * The website keeps the messages and emails the customer a "you have a
 * message" link; they log in on nivessa.com to read it and reply.
 */
class OrderMessagesController extends Controller
{
    protected function guard()
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }
    }

    public function index(Request $request)
    {
        $this->guard();
        $filter = $request->query('filter') === 'all' ? 'all' : 'waiting';
        $q = trim((string) $request->query('q', ''));
        $resp = WebsiteBridge::erp('GET', '/order-messages?' . http_build_query(['filter' => $filter, 'q' => $q]));
        $ok = !empty($resp['success']);

        return view('website-orders.messages', [
            'filter' => $filter,
            'q' => $q,
            'rows' => $ok ? ($resp['data'] ?? []) : [],
            'error' => $ok ? null : ($resp['message'] ?? 'Could not reach the website.'),
        ]);
    }

    /** Number on the Messages link: conversations waiting on us. */
    public function count()
    {
        $this->guard();
        $resp = WebsiteBridge::erp('GET', '/order-messages/count', null, 6);

        return response()->json(['waiting' => (int) ($resp['waiting'] ?? 0)]);
    }

    public function show(string $id)
    {
        $this->guard();
        $resp = WebsiteBridge::erp('GET', '/orders/' . $id . '/messages');
        if (empty($resp['success'])) {
            return redirect()->route('website-orders.messages')->with('error', $resp['message'] ?? 'Could not reach the website.');
        }

        return view('website-orders.message-thread', ['order' => $resp['order'], 'messages' => $resp['messages'] ?? []]);
    }

    public function send(Request $request, string $id)
    {
        $this->guard();
        $body = trim((string) $request->input('body', ''));
        if ($body === '') {
            return back()->with('error', 'Write a message first.');
        }
        $resp = WebsiteBridge::erp('POST', '/orders/' . $id . '/messages', [
            'body' => $body,
            'changedBy' => WebsiteBridge::actor(),
            'seenUntil' => (string) $request->input('seen_until', ''),
        ], 30);
        if (empty($resp['success'])) {
            return back()->withInput()->with('error', $resp['message'] ?? 'Could not send the message.');
        }
        if (empty($resp['emailed'])) {
            return back()->with('error', 'The message was saved, but the email telling the customer did not go out. Call or text them.');
        }

        return back()->with('status', 'Sent. The customer got an email with a link to read it.');
    }

    public function done(Request $request, string $id)
    {
        $this->guard();
        $resp = WebsiteBridge::erp('POST', '/orders/' . $id . '/messages/done', [
            'changedBy' => WebsiteBridge::actor(),
            'seenUntil' => (string) $request->input('seen_until', ''),
        ]);
        if (empty($resp['success'])) {
            return back()->with('error', $resp['message'] ?? 'Could not reach the website.');
        }

        return redirect()->route('website-orders.messages')->with('status', 'Done. It stays under All messages.');
    }
}
