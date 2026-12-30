<?php

namespace App\Services;

use App\Http\Controllers\EventsController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Basement rentals sold at the register (POS "Basement event" tile).
 *
 * The event details ride along on the cart line and are kept per sale in
 * storage/app/basement-rentals-{business}.json. reconcile() then makes the
 * outside world match the sale: a paid sale holds the slot on nivessa.com and
 * puts the event on the Events page; a voided, refunded or unpaid one takes
 * both away. It is safe to run any number of times, so basement:sync repeats
 * it for anything the website missed.
 */
class BasementEvents
{
    /** Sell-line category. Tax-exempt: see Product::categoryNameIsTaxExempt. */
    const CATEGORY = 'Venue Rental';

    const TIMEZONE = 'America/Los_Angeles';

    /** Cleaned event details, or an error message for the cashier. */
    public static function clean(array $in)
    {
        $text = function ($k, $max) use ($in) {
            return mb_substr(trim(strip_tags((string) ($in[$k] ?? ''))), 0, $max);
        };
        $date = $text('date', 10);
        $start = $text('time', 5);
        $end = $text('endTime', 5);
        $timeRe = '/^([01]\d|2[0-3]):[0-5]\d$/';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
            return 'Pick the event date.';
        }
        if ($date < now(self::TIMEZONE)->format('Y-m-d')) {
            return 'That date has already passed.';
        }
        if (!preg_match($timeRe, $start) || !preg_match($timeRe, $end) || $start === $end) {
            return 'Pick a start and end time.';
        }
        $type = $text('eventType', 60);
        $image = $text('image', 1000);
        return [
            'name'          => $text('name', 80) ?: 'Basement event',
            'eventType'     => isset(EventsController::eventTypes()[$type]) ? $type : 'general',
            'date'          => $date,
            'time'          => $start,
            'endTime'       => $end,
            'description'   => $text('description', 4000),
            'image'         => preg_match('#^https://#', $image) ? $image : '',
            'public'        => !empty($in['public']),
            'customerName'  => $text('customerName', 120),
            'customerPhone' => $text('customerPhone', 40),
            'customerEmail' => filter_var($text('customerEmail', 150), FILTER_VALIDATE_EMAIL) ?: '',
        ];
    }

    /**
     * Is the basement free? 'taken' stops the booking; 'warning' is something
     * the cashier can look at and book anyway.
     */
    public static function check(int $businessId, array $d): array
    {
        $r = WebsiteBridge::erp('POST', '/basement/check', [
            'date' => $d['date'], 'startTime' => $d['time'], 'endTime' => $d['endTime'],
        ], 8);
        if (empty($r['success'])) {
            return ['taken' => null, 'warning' => 'Could not check nivessa.com for other bookings. Look at the calendar before you book.'];
        }
        if (empty($r['available'])) {
            return ['taken' => 'The basement is already booked that day from ' . self::clock($r['booked']['start'] ?? '') . ' to ' . self::clock($r['booked']['end'] ?? '') . '. Leave 30 minutes between events.', 'warning' => null];
        }
        // Basement events typed straight into the Events page have no booking.
        list($from, $to) = self::range($d['date'], $d['time'], $d['endTime']);
        foreach (EventsController::load($businessId)['items'] as $ev) {
            if (($ev['locationDetail'] ?? '') !== 'basement' || empty($ev['date']) || empty($ev['time'])) {
                continue;
            }
            list($evFrom, $evTo) = self::range($ev['date'], $ev['time'], $ev['endTime'] ?? null);
            if ($from < $evTo && $evFrom < $to) {
                return ['taken' => null, 'warning' => 'The Events page already has "' . ($ev['name'] ?? 'an event') . '" in the basement at ' . self::clock($ev['time']) . '.'];
            }
        }
        if (!empty($r['calendarBusy'])) {
            $b = $r['calendarBusy'][0];
            return ['taken' => null, 'warning' => 'The store calendar has something from ' . self::clock($b['start'] ?? '') . ' to ' . self::clock($b['end'] ?? '') . '.'];
        }
        return ['taken' => null, 'warning' => null];
    }

    /** After a sale commits. Returns a note for the cashier, or ''. */
    public static function saleSaved($transaction, array $products): string
    {
        foreach ($products as $p) {
            if (empty($p['basement_event'])) {
                continue;
            }
            $d = self::clean((array) json_decode((string) $p['basement_event'], true));
            if (!is_array($d)) {
                return 'The basement event was not added to the website: ' . $d;
            }
            $d['price'] = round((float) str_replace(',', '', (string) ($p['unit_price_inc_tax'] ?? 0)), 2);
            $d['invoiceNo'] = (string) $transaction->invoice_no;
            $d['by'] = WebsiteBridge::actor();
            self::update((int) $transaction->business_id, (int) $transaction->id, $d);
            return self::reconcile((int) $transaction->business_id, (int) $transaction->id);
        }
        return '';
    }

    /** Void / refund hook: does nothing for sales without a basement rental. */
    public static function saleChanged(int $businessId, int $saleId): void
    {
        try {
            if (isset(self::load($businessId)[$saleId])) {
                self::reconcile($businessId, $saleId);
            }
        } catch (\Throwable $e) {
            Log::warning("basement event sale {$saleId}: " . $e->getMessage());
        }
    }

    public static function reconcile(int $businessId, int $saleId): string
    {
        $d = self::load($businessId)[$saleId] ?? null;
        if (!$d) {
            return '';
        }

        if (!self::saleIsLive($businessId, $saleId)) {
            if (empty($d['started'])) {
                return ''; // never paid, nothing out there to undo
            }
            if (!empty($d['eventId'])) {
                self::removeEvent($businessId, $d['eventId']);
            }
            $r = WebsiteBridge::erp('POST', '/basement/release', ['saleId' => (string) $saleId, 'eventId' => $d['eventId'] ?? ''], 6);
            if (!empty($r['success'])) {
                self::update($businessId, $saleId, ['started' => false, 'held' => false, 'eventId' => null]);
            }
            return '';
        }

        $note = '';
        if (empty($d['held'])) {
            // Marked first: if the answer is lost, a void still releases the slot.
            self::update($businessId, $saleId, ['started' => true]);
            $r = WebsiteBridge::erp('POST', '/basement/hold', [
                'saleId' => (string) $saleId,
                'invoiceNo' => $d['invoiceNo'] ?? '',
                'title' => $d['name'],
                'description' => $d['description'],
                'date' => $d['date'],
                'startTime' => $d['time'],
                'endTime' => $d['endTime'],
                'price' => $d['price'] ?? 0,
                'customerName' => $d['customerName'],
                'customerPhone' => $d['customerPhone'],
                'customerEmail' => $d['customerEmail'],
            ], 8);
            if (($r['error'] ?? '') === 'slot_taken') {
                return 'WARNING: someone else just booked the basement for that time. The event was NOT added. Refund this sale or pick another time.';
            }
            if (!empty($r['success'])) {
                self::update($businessId, $saleId, ['held' => true]);
            } else {
                Log::warning("basement hold sale {$saleId}: " . ($r['message'] ?? 'failed'));
                $note = 'nivessa.com did not answer, so the online booking calendar will be blocked in a few minutes.';
            }
        }

        // Added once. If staff later delete it on the Events page, it stays gone.
        if (empty($d['eventId'])) {
            self::update($businessId, $saleId, ['eventId' => self::addEvent($businessId, $saleId, $d)]);
            $note = trim(($d['public'] ? 'Event added to nivessa.com/events.' : 'Private event saved, not shown on the website.') . ' ' . $note);
        }
        return $note;
    }

    /** Upcoming rentals only: past ones no longer need syncing. */
    public static function upcomingSaleIds(int $businessId): array
    {
        $today = now(self::TIMEZONE)->format('Y-m-d');
        return array_keys(array_filter(self::load($businessId), function ($d) use ($today) {
            return ($d['date'] ?? '') >= $today;
        }));
    }

    protected static function saleIsLive(int $businessId, int $saleId): bool
    {
        $sale = DB::table('transactions')->where('id', $saleId)->where('business_id', $businessId)
            ->where('type', 'sell')->first(['status', 'is_suspend', 'payment_status']);
        if (!$sale || $sale->status !== 'final' || !empty($sale->is_suspend) || $sale->payment_status !== 'paid') {
            return false;
        }
        return DB::table('transaction_sell_lines as l')
            ->join('categories as c', 'c.id', '=', 'l.category_id')
            ->where('l.transaction_id', $saleId)
            ->where('c.name', self::CATEGORY)
            ->whereRaw('l.quantity > COALESCE(l.quantity_returned, 0)')
            ->exists();
    }

    protected static function addEvent(int $businessId, int $saleId, array $d): string
    {
        $id = 'evt_' . date('YmdHis') . '_' . substr(md5(uniqid('', true)), 0, 6);
        $data = EventsController::load($businessId);
        $data['items'][$id] = [
            'id' => $id,
            'name' => $d['name'],
            'eventType' => $d['eventType'],
            'genre' => null,
            'artistSoundsLike' => '',
            'date' => $d['date'],
            'time' => $d['time'],
            'endTime' => $d['endTime'],
            'description' => $d['description'],
            'image' => $d['image'] ?: null,
            'location' => ['hollywood'],
            'locationDetail' => 'basement',
            'preorderEnabled' => false,
            'hidePreorders' => true,
            'private' => !$d['public'],
            'posSaleId' => $saleId,
            'prepChecklist' => new \stdClass(),
            'prepDetails' => new \stdClass(),
            'createdBy' => $d['by'] ?? 'POS',
            'lastModifiedBy' => $d['by'] ?? 'POS',
            'createdAt' => date('c'),
            'updatedAt' => date('c'),
            'source' => 'erp',
        ];
        EventsController::save($businessId, $data);
        if ($d['public']) {
            WebsiteBridge::erp('POST', '/events/refresh', [], 4);
        }
        return $id;
    }

    protected static function removeEvent(int $businessId, string $eventId): void
    {
        $data = EventsController::load($businessId);
        if (isset($data['items'][$eventId])) {
            unset($data['items'][$eventId]);
            EventsController::save($businessId, $data);
        }
    }

    protected static function path(int $businessId): string
    {
        return storage_path('app/basement-rentals-' . $businessId . '.json');
    }

    protected static function load(int $businessId): array
    {
        $path = self::path($businessId);
        $json = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        return is_array($json) ? $json : [];
    }

    /** Merge fields into one sale's record, under a lock (two registers). */
    protected static function update(int $businessId, int $saleId, array $fields): void
    {
        $path = self::path($businessId);
        $lock = fopen($path . '.lock', 'c');
        flock($lock, LOCK_EX);
        try {
            $all = self::load($businessId);
            $all[$saleId] = array_merge($all[$saleId] ?? [], $fields);
            file_put_contents($path . '.tmp', json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            rename($path . '.tmp', $path);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** [start, end] timestamps; an end at or before the start is the next day. */
    protected static function range(string $date, string $start, $end): array
    {
        $from = strtotime("{$date} {$start}");
        $to = $end ? strtotime("{$date} {$end}") : $from + 3 * 3600;
        return [$from, $to <= $from ? $to + 86400 : $to];
    }

    protected static function clock(string $t): string
    {
        return $t === '' ? '?' : date('g:i A', strtotime($t));
    }
}
