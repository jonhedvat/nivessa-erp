<?php

namespace App\Console\Commands;

use App\Services\ConsignorPortal as CP;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

/** Create/update a consignor portal login. See App\Services\ConsignorPortal. */
class ConsignorCreate extends Command
{
    protected $signature = 'consignor:create {username} {password} {contact_id} {since} {tiers : e.g. 35:20,45:30} {--business=1}';
    protected $description = 'Create or update a consignor (supplier) portal login at /consignor';

    public function handle()
    {
        $u = strtolower(trim($this->argument('username')));
        $contact = \App\Contact::where('business_id', (int) $this->option('business'))->find((int) $this->argument('contact_id'));
        $tiers = CP::parseTiers($this->argument('tiers'));
        if (!$contact || !$tiers) {
            $this->error('Contact not found or bad tiers.');
            return 1;
        }
        $data = CP::load();
        $existing = $data['accounts'][$u] ?? ['payouts' => [], 'created_at' => date('Y-m-d H:i')];
        $data['accounts'][$u] = array_merge($existing, [
            'username'      => $u,
            'password_hash' => Hash::make($this->argument('password')),
            'name'          => trim($contact->name ?: $contact->supplier_business_name),
            'business_id'   => (int) $this->option('business'),
            'contact_id'    => (int) $contact->id,
            'since'         => date('Y-m-d', strtotime($this->argument('since'))),
            'tiers'         => $tiers,
        ]);
        CP::save($data);
        $r = CP::report($data['accounts'][$u]);
        $this->info("Saved '$u' for {$data['accounts'][$u]['name']}: taken in {$r['taken_in']}, sold {$r['sold_units']}, in store {$r['in_store']}, owed \${$r['owed']}");
        foreach ($r['sales'] as $s) {
            $this->line("  sold {$s['date']} {$s['name']} \${$s['sticker']} -> \${$s['payout']} ({$s['store']})");
        }
        return 0;
    }
}
