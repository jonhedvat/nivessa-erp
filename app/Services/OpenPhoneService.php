<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

/**
 * Thin wrapper around the OpenPhone REST API for sending SMS. Used to notify
 * customers when a wanted record/CD comes in, plus anything else that wants
 * to text instead of email (e.g. daily register-close summary alerts).
 *
 * Config lives in config/services.php under 'openphone':
 *   - api_key        : OpenPhone API key from openphone.com/settings/api
 *   - from_number    : E.164 phone number owned on OpenPhone (e.g. +13235551234)
 *   - enabled        : false turns the whole integration off (default true)
 *
 * Failure behavior: always returns an array with 'success' bool + 'msg'.
 * Never throws; callers can log + degrade without try/catch.
 */
class OpenPhoneService
{
    const API_BASE = 'https://api.openphone.com/v1';

    /**
     * Resolved API key: server .env wins (OPENPHONE_API_KEY), else an
     * admin-pasted key stored in a gitignored file — same pattern as the
     * Quo webhook signing key, for the same reason (no SSH to hand-edit
     * .env on this box).
     */
    public function apiKey(): string
    {
        $env = trim((string) config('services.openphone.api_key', ''));
        if ($env !== '') {
            return $env;
        }
        try {
            $file = storage_path('app/openphone-key.json');
            if (is_file($file)) {
                $data = json_decode((string) file_get_contents($file), true) ?: [];
                return trim((string) ($data['api_key'] ?? ''));
            }
        } catch (\Throwable $e) {
        }
        return '';
    }

    public function maskedKey(): string
    {
        $key = $this->apiKey();
        return $key !== '' ? '…' . substr($key, -6) : '';
    }

    public function keyIsEnvLocked(): bool
    {
        return trim((string) config('services.openphone.api_key', '')) !== '';
    }

    public function saveApiKey(string $key): void
    {
        $file = storage_path('app/openphone-key.json');
        if (!is_dir(dirname($file))) {
            @mkdir(dirname($file), 0775, true);
        }
        file_put_contents($file, json_encode(['api_key' => $key], JSON_PRETTY_PRINT));
    }

    /** For sending SMS (notify()/send()) — reading the inbox doesn't need a from_number. */
    public function isConfigured(): bool
    {
        return $this->apiKey() !== ''
            && !empty(config('services.openphone.from_number'))
            && (bool) config('services.openphone.enabled', true);
    }

    /** For read-only calls (listPhoneNumbers/listRecentMessages/listRecentCalls). */
    public function isReadConfigured(): bool
    {
        return $this->apiKey() !== '' && (bool) config('services.openphone.enabled', true);
    }

    /**
     * Send an SMS.
     *
     * @param  string  $toPhone   Any reasonable US-style phone. Gets normalized
     *                            to E.164 by strip-non-digits + prepend +1 if
     *                            it looks like a 10-digit US number.
     * @param  string  $message   Body text. Keep under ~1000 chars.
     * @return array              [ 'success' => bool, 'msg' => string, 'id' => ?string ]
     */
    public function send(string $toPhone, string $message): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'msg' => 'OpenPhone is not configured (add api_key + from_number to config/services.php).'];
        }

        return $this->sendFrom((string) config('services.openphone.from_number'), $toPhone, $message);
    }

    /**
     * Send an SMS from a specific line — used by the Communications Hub's
     * reply box, which needs to reply from whichever Quo number (Pico or
     * Hollywood) the customer actually texted, not a single fixed
     * from_number. Only needs the API key, not the full isConfigured()
     * (from_number + enabled) gate that send() uses.
     */
    public function sendFrom(string $fromNumber, string $toPhone, string $message): array
    {
        if ($this->apiKey() === '') {
            return ['success' => false, 'msg' => 'Quo API key is not configured — add one under Quo Setup.', 'uncertain' => false];
        }

        $to = $this->normalize($toPhone);
        if (!$to) {
            return ['success' => false, 'msg' => 'Invalid phone number: ' . $toPhone, 'uncertain' => false];
        }
        if (self::isDoNotText($to)) {
            return ['success' => false, 'msg' => $toPhone . ' asked us not to text them. Not sent.', 'uncertain' => false];
        }

        try {
            $ch = curl_init(self::API_BASE . '/messages');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_HTTPHEADER => [
                    'Authorization: ' . $this->apiKey(),
                    'Content-Type: application/json',
                ],
                CURLOPT_POSTFIELDS => json_encode([
                    'from' => $fromNumber,
                    'to' => [$to],
                    'content' => $message,
                ]),
            ]);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            $errno = curl_errno($ch);
            curl_close($ch);

            if ($error) {
                // A timeout (or a dropped connection after the request went
                // out) means Quo may still have sent the text, so callers
                // must not retry it through another channel. Only errors
                // before anything reached Quo (DNS, refused connect) are a
                // definite "not sent".
                $definite = in_array($errno, [6, 7], true); // couldn't resolve host / couldn't connect
                Log::warning('OpenPhone send failed: cURL error ' . $errno . ': ' . $error);
                return ['success' => false, 'msg' => 'OpenPhone error: cURL error: ' . $error, 'uncertain' => !$definite];
            }
            if ($httpCode < 200 || $httpCode >= 300) {
                // 4xx = Quo refused it, nothing went out. 5xx = unknown.
                Log::warning('OpenPhone send failed: HTTP ' . $httpCode . ': ' . substr((string) $response, 0, 400));
                return [
                    'success' => false,
                    'msg' => 'OpenPhone error: HTTP ' . $httpCode . ': ' . substr((string) $response, 0, 400),
                    'uncertain' => $httpCode >= 500 || $httpCode === 0,
                ];
            }

            $data = json_decode($response, true);
            return [
                'success' => true,
                'msg' => 'sent',
                'id' => $data['data']['id'] ?? ($data['id'] ?? null),
            ];
        } catch (\Throwable $e) {
            Log::warning('OpenPhone send failed: ' . $e->getMessage());
            return ['success' => false, 'msg' => 'OpenPhone error: ' . $e->getMessage(), 'uncertain' => false];
        }
    }

    /**
     * The store's own Quo line for a location name: Pico texts from the
     * Pico line (phone_1), everything else from Hollywood (phone_2). Same
     * mapping the event check-in and shift texts use.
     */
    public static function storeLine(?string $locationName): ?string
    {
        $channel = stripos((string) $locationName, 'pico') !== false ? 'phone_1' : 'phone_2';
        $line = array_search($channel, \App\Communication::QUO_NUMBERS, true);
        return $line === false ? null : (string) $line;
    }

    /** Numbers that asked us to stop texting (sms_do_not_text). Never throws. */
    public static function isDoNotText(string $phone): bool
    {
        $d = substr(preg_replace('/\D+/', '', $phone), -10);
        if (strlen($d) < 10) return false;
        try {
            return \DB::table('sms_do_not_text')->where('phone_digits', $d)->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Send from the store's own Quo line (see storeLine()). Never throws. */
    public function sendFromStore(?string $locationName, string $toPhone, string $message): array
    {
        $line = self::storeLine($locationName);
        if ($line === null) {
            return ['success' => false, 'msg' => 'No Quo line configured for this store.', 'uncertain' => false];
        }
        return $this->sendFrom($line, $toPhone, $message);
    }

    /** GET wrapper — returns ['success'=>bool, 'data'=>array, 'msg'=>string]. Never throws. */
    private function get(string $path, array $query = []): array
    {
        if (!$this->isReadConfigured()) {
            return ['success' => false, 'data' => [], 'msg' => 'OpenPhone API key is not configured.'];
        }

        try {
            $url = self::API_BASE . $path;
            if ($query) {
                // Array values (e.g. participants) must repeat the bare key
                // ("participants=A&participants=B"), not PHP's default
                // bracketed/indexed form — the Quo API rejects that shape.
                $parts = [];
                foreach ($query as $key => $value) {
                    foreach ((array) $value as $v) {
                        $parts[] = urlencode($key) . '=' . urlencode((string) $v);
                    }
                }
                $url .= '?' . implode('&', $parts);
            }
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_HTTPHEADER => [
                    'Authorization: ' . $this->apiKey(),
                    'Content-Type: application/json',
                ],
            ]);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);

            if ($error) {
                return ['success' => false, 'data' => [], 'msg' => 'cURL error: ' . $error];
            }
            if ($httpCode < 200 || $httpCode >= 300) {
                return ['success' => false, 'data' => [], 'msg' => 'HTTP ' . $httpCode . ': ' . substr((string) $response, 0, 500)];
            }

            $decoded = json_decode((string) $response, true);
            return ['success' => true, 'data' => $decoded['data'] ?? [], 'msg' => 'ok'];
        } catch (\Throwable $e) {
            return ['success' => false, 'data' => [], 'msg' => 'OpenPhone error: ' . $e->getMessage()];
        }
    }

    /** List the workspace's phone numbers — each has an 'id' (PN...) and 'number' (E.164). */
    public function listPhoneNumbers(): array
    {
        return $this->get('/phone-numbers');
    }

    /**
     * Recent conversations (threads) on a line, most recently active first.
     * Unlike /messages and /calls, this endpoint doesn't need a participant
     * up front — it's the entry point for "what's been happening lately."
     */
    public function listRecentConversations(string $phoneNumberId, int $maxResults = 10): array
    {
        return $this->get('/conversations', ['phoneNumbers' => [$phoneNumberId], 'maxResults' => $maxResults]);
    }

    /** Messages in one thread (participant required by the API), newest first. */
    public function listRecentMessages(string $phoneNumberId, string $participant, int $maxResults = 5): array
    {
        return $this->get('/messages', ['phoneNumberId' => $phoneNumberId, 'participants' => [$participant], 'maxResults' => $maxResults]);
    }

    /** Calls in one thread (participant required by the API), newest first. */
    public function listRecentCalls(string $phoneNumberId, string $participant, int $maxResults = 5): array
    {
        return $this->get('/calls', ['phoneNumberId' => $phoneNumberId, 'participants' => [$participant], 'maxResults' => $maxResults]);
    }

    /**
     * Normalize a phone to E.164. Accepts "(323) 555-1234", "323-555-1234",
     * "+13235551234", "13235551234", etc. Returns null for anything that
     * can't be coerced into a valid-looking US/CA number.
     */
    public function normalize(string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', $phone);
        if (!$digits) return null;

        // Already E.164-ish? If it starts with a non-zero country code and
        // has 10–14 digits after, take it.
        if (strlen($digits) === 11 && $digits[0] === '1') {
            return '+' . $digits;
        }
        if (strlen($digits) === 10) {
            return '+1' . $digits;
        }
        if (strlen($digits) >= 11 && strlen($digits) <= 14) {
            return '+' . $digits;
        }
        return null;
    }
}
