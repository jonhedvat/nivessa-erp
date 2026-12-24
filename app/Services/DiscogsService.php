<?php

namespace App\Services;

use App\Utils\BusinessUtil;
use Illuminate\Support\Facades\Log;

class DiscogsService
{
    private $businessUtil;
    private $businessId;
    private $settings;
    private string $baseUrl = 'https://api.discogs.com/';
    private string $token;
    private string $databaseSearchUrl = 'database/search';
    private string $priceSuggestionUrl = 'marketplace/price_suggestions';

    public function __construct($businessId = null)
    {
        $this->businessUtil = new BusinessUtil();
        
        // Safely get business_id - try session first, fallback to auth user
        if ($businessId) {
            $this->businessId = $businessId;
        } else {
            try {
                $session = request()->getSession();
                if ($session && $session->has('user.business_id')) {
                    $this->businessId = $session->get('user.business_id');
                } else {
                    $this->businessId = auth()->user()->business_id ?? null;
                }
            } catch (\Exception $e) {
                $this->businessId = auth()->user()->business_id ?? null;
            }
        }
        
        if ($this->businessId) {
            $this->settings = $this->businessUtil->getApiSettings($this->businessId);
            
            $discogs = $this->settings['discogs'] ?? [];
            $primary = trim((string)($discogs['token'] ?? ''));
            $fallback = trim((string)($discogs['user_token'] ?? ''));
            // Some installs only populated User Token; marketplace orders accept either.
            $this->token = $primary !== '' ? $primary : $fallback;
        } else {
            $this->token = '';
        }
    }

    /**
     * Check if Discogs is configured with required token
     *
     * @return bool
     */
    public function isConfigured()
    {
        return !empty($this->token);
    }

    public function searchProductPrice($query, $artist = null, $title = null)
    {
        $release = $this->getRelease($query, $artist, $title);
        if (!empty($release['error'])) {
            return [
                'error' => true,
                'message' => $release['message'],
                'prices' => []
            ];
        }

        $releaseId = $release['data']->results[0]->id ?? 0;
        
        $sub_categories = $release['data']->results[0]->genre ?? '';
        $prices = [];

        if (!empty($releaseId)) {
            $priceSuggestions = $this->getPriceSuggesions($releaseId);

            if (!empty($priceSuggestions['error'])) {
                return [
                    'error' => true,
                    'message' => $priceSuggestions['message'],
                    'prices' => []
                ];
            }
        
            foreach ($priceSuggestions['data'] as $key => $price) {
                $prices[] = [
                    'condition' => $key,
                    'value' => number_format($price->value, 2),
                    'currency' => $price->currency,
                ];
            }
        }

        return [
            'error' => false,
            'message' => 'Success',
            'prices' => $prices,
            'sub_categories' => $sub_categories
        ];
    }


    public function getRelease($query, $artist = null, $title = null)
    {
        $url = $this->getReleaseApiUrl([
            'query' => $query,
            'artist' => $artist,
            'title' => $title
        ]);

        $response = $this->callApi($url);

        if (!empty($response['error'])) {
            return [
                'error' => true,
                'message' => $response['message']
            ];
        }

        return [
            'error' => false,
            'message' => 'Success',
            'data' => $response['data']
        ];
    }

    /**
     * Fetch a single release by Discogs catalog release id (GET /releases/{id}).
     * Prefer this over database/search when the id is already known.
     *
     * @param int|string $releaseId
     * @return array{error: bool, message?: string, data?: object}
     */
    public function getReleaseById($releaseId)
    {
        if (!$this->isConfigured()) {
            return [
                'error' => true,
                'message' => 'Discogs API token not configured.',
            ];
        }

        $id = (int) $releaseId;
        if ($id < 1) {
            return [
                'error' => true,
                'message' => 'Invalid release id.',
            ];
        }

        $url = $this->baseUrl . 'releases/' . $id . '?token=' . urlencode($this->token);
        $response = $this->callApi($url);

        if (!empty($response['error'])) {
            return [
                'error' => true,
                'message' => $response['message'],
            ];
        }

        return [
            'error' => false,
            'message' => 'Success',
            'data' => $response['data'],
        ];
    }

    public function getPriceSuggesions($releaseId)
    {
        $url = $this->getPriceSuggestionApiUrl($releaseId);
        $response = $this->callApi($url);

        if (!empty($response['error'])) {
            return [
                'error' => true,
                'message' => $response['message']
            ];
        }

        return $response;
    }

    /** A master's main release id (a pasted /master/ link), or null. */
    public function getMasterMainRelease($masterId)
    {
        if (!$this->isConfigured() || (int) $masterId < 1) return null;
        $res = $this->callApi($this->baseUrl . 'masters/' . (int) $masterId . '?token=' . urlencode($this->token));
        $id = (int) ($res['data']->main_release ?? 0);
        return $id > 0 ? $id : null;
    }

    /** Release search by exact barcode (type=release). */
    public function searchByBarcode($barcode)
    {
        $url = $this->baseUrl . $this->databaseSearchUrl . '?token=' . $this->token
            . '&type=release&per_page=25&barcode=' . urlencode((string) $barcode);
        return $this->callApi($url);
    }

    /** Release search by catalog number, optionally narrowed by artist (Jon 12/14, kallax camera). */
    public function searchByCatno($catno, $artist = null)
    {
        $url = $this->baseUrl . $this->databaseSearchUrl . '?token=' . $this->token
            . '&type=release&per_page=50&catno=' . urlencode((string) $catno)
            . ($artist ? '&artist=' . urlencode((string) $artist) : '');
        return $this->callApi($url);
    }

    public function getReleaseApiUrl($filter)
    {
        $query = $filter['query'] ?? '';
        $artist = $filter['artist'] ?? '';
        $title = $filter['title'] ?? '';

        $url = $this->baseUrl . $this->databaseSearchUrl . '?token=' . $this->token.'&type=release';

        if (!empty($query)) {
            $url .= '&q=' . urlencode($query);
        }
        if (!empty($artist)) {
            $url .= '&artist=' . urlencode($artist);
        }
        if (!empty($title)) {
            $url .= '&title=' . urlencode($title);
        }

        return $url;
    }

    public function getPriceSuggestionApiUrl($releaseId)
    {
        $url = $this->baseUrl . $this->priceSuggestionUrl . '/' . $releaseId . '?token=' . $this->token;
        return $url;
    }

    /**
     * Background jobs (artisan/cron/GitHub workflows) wait while staff are using
     * Discogs (list button, Mass Add set discogs-interactive-until), so the
     * person in the ERP gets the shared ~60/min budget. Web requests never wait.
     * Sarah 2026-12-16: list button stuck on "Discogs is busy" behind the genre
     * check / inventory sync workflows.
     */
    protected function yieldToStaff()
    {
        if (!app()->runningInConsole()) return;
        for ($i = 0; $i < 60; $i++) { // at most 5 min
            if ((int) \Cache::get('discogs-interactive-until', 0) <= time()) return;
            sleep(5);
        }
    }

    public function callApi($url, $method = 'GET', $data = [])
    {
        // Discogs rate-limits authenticated apps to ~60 requests/min and returns
        // HTTP 429 once that's exceeded. Verified 2026-07-08 against the live
        // API: it sends NO Retry-After header and keeps returning 429 for the
        // full ~60s window, so a long server-side wait can't clear it without
        // blowing the PHP timeout. We keep only ONE short retry here to absorb a
        // brief blip; sustained rate limits are recovered on the client, which
        // re-queues the row and waits out the ~60s window (see mass-create).
        $maxAttempts = 2;
        $attempt = 0;

        while (true) {
            $attempt++;
            try {
                $this->yieldToStaff();
                $ch = curl_init();

                curl_setopt($ch, CURLOPT_URL, $url);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                // Sarah 2026-11-22: no timeout meant a slow Discogs hung Mass Add until the page gave up.
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 6);
                curl_setopt($ch, CURLOPT_TIMEOUT, 20);

                $headers = [
                    'User-Agent: NivessaPlaylist/1.0 +https://playlist.nivessa.com',
                    'Accept: application/vnd.discogs.v2.plaintext+json',
                    'Accept-Language: en-US,en;q=0.9',
                    'Connection: keep-alive',
                    'Cache-Control: no-cache'
                ];

                // Add token to URL for GET requests, or in Authorization header for POST
                if ($method === 'POST' && !empty($this->token)) {
                    $headers[] = 'Authorization: Discogs token=' . $this->token;
                }
                // Discogs write endpoints (marketplace/listings) only accept a
                // JSON body; form-encoded POSTs get 400 "Not a JSON request".
                if ($method === 'POST') {
                    $headers[] = 'Content-Type: application/json';
                }

                curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

                // Capture the Retry-After response header so a 429 waits the
                // exact time Discogs requests instead of guessing.
                $retryAfter = null;
                curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $header) use (&$retryAfter) {
                    $parts = explode(':', $header, 2);
                    if (count($parts) === 2 && strtolower(trim($parts[0])) === 'retry-after') {
                        $retryAfter = (int) trim($parts[1]);
                    }
                    return strlen($header);
                });

                if ($method === 'POST') {
                    curl_setopt($ch, CURLOPT_POST, true);
                    if (!empty($data)) {
                        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(array_filter($data, function ($v) {
                            return $v !== null;
                        })));
                    }
                }

                $response = curl_exec($ch);
                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $error = curl_error($ch);

                curl_close($ch);

                if ($error) {
                    throw new \Exception('cURL Error: ' . $error);
                }

                // Rate limited: back off and retry unless we're out of attempts.
                if ($httpCode === 429 && $attempt < $maxAttempts) {
                    $wait = ($retryAfter && $retryAfter > 0) ? $retryAfter : (1 << $attempt); // 2s, 4s, 8s
                    if ($wait > 10) {
                        $wait = 10; // never hang a single request too long
                    }
                    sleep($wait);
                    continue;
                }

                if ($httpCode !== 200 && $httpCode !== 201) {
                    throw new \Exception('HTTP Error: ' . $httpCode . ' Response: ' . $response);
                }

                if (empty($response)) {
                    throw new \Exception('Empty Response');
                }

                return [
                    'error' => false,
                    'message' => 'Success',
                    'data' => json_decode($response)
                ];
            } catch (\Exception $e) {
                return [
                    "error" => true,
                    "message" => $e->getMessage()
                ];
            }
        }
    }

    /**
     * Create a Discogs listing for a product
     *
     * @param array $productData
     * @return array
     */
    public function createListing($productData)
    {
        if (!$this->isConfigured()) {
            return [
                'success' => false,
                'msg' => 'Discogs API token not configured. Please configure in Business Settings > Integrations.'
            ];
        }

        try {
            $url = $this->baseUrl . 'marketplace/listings';
            
            $listingData = [
                'release_id' => $productData['release_id'] ?? null,
                'price' => $productData['price'] ?? 0,
                'status' => $productData['status'] ?? 'For Sale',
                'sleeve_condition' => $productData['sleeve_condition'] ?? 'Mint (M)',
                'condition' => $productData['condition'] ?? 'Mint (M)',
                'comments' => $productData['comments'] ?? '',
                'allow_offers' => $productData['allow_offers'] ?? true,
                'external_id' => $productData['external_id'] ?? null,
                'location' => $productData['location'] ?? null
            ];

            $response = $this->callApi($url, 'POST', $listingData);

            if (!empty($response['error'])) {
                return [
                    'success' => false,
                    'msg' => $response['message']
                ];
            }

            return [
                'success' => true,
                'data' => $response['data'],
                // Discogs answers {"listing_id": ..., "resource_url": ...}; there is
                // no "id", so the listing number was never saved (fixed 2026-12-03).
                'listing_id' => $response['data']->listing_id ?? ($response['data']->id ?? null)
            ];
        } catch (\Exception $e) {
            Log::error('Discogs Listing Error: ' . $e->getMessage());
            return [
                'success' => false,
                'msg' => 'Discogs listing error: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Update a Discogs listing
     *
     * @param string $listingId
     * @param array $productData
     * @return array
     */
    public function updateListing($listingId, $productData)
    {
        if (!$this->isConfigured()) {
            return [
                'success' => false,
                'msg' => 'Discogs API token not configured.'
            ];
        }

        try {
            $url = $this->baseUrl . 'marketplace/listings/' . $listingId;
            
            $listingData = [];
            if (isset($productData['price'])) {
                $listingData['price'] = $productData['price'];
            }
            if (isset($productData['status'])) {
                $listingData['status'] = $productData['status'];
            }
            if (isset($productData['condition'])) {
                $listingData['condition'] = $productData['condition'];
            }
            if (isset($productData['comments'])) {
                $listingData['comments'] = $productData['comments'];
            }

            $response = $this->callApi($url, 'POST', $listingData);

            if (!empty($response['error'])) {
                return [
                    'success' => false,
                    'msg' => $response['message']
                ];
            }

            return [
                'success' => true,
                'data' => $response['data']
            ];
        } catch (\Exception $e) {
            Log::error('Discogs Update Listing Error: ' . $e->getMessage());
            return [
                'success' => false,
                'msg' => 'Discogs update listing error: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Raw call for the listing link (Sarah 2026-12-03). callApi() treats
     * Discogs' 204 "edited" answer as an error and doesn't send the token on
     * GETs, so these two use their own curl. Returns [http code, decoded body].
     */
    protected function listingRequest($method, $listingId, array $body = null)
    {
        $this->yieldToStaff();
        $ch = curl_init($this->baseUrl . 'marketplace/listings/' . rawurlencode((string) $listingId));
        $headers = [
            'User-Agent: NivessaPlaylist/1.0 +https://playlist.nivessa.com',
            'Accept: application/json',
            'Authorization: Discogs token=' . $this->token,
        ];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 6);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($err) {
            return [0, ['message' => 'cURL: ' . $err]];
        }
        return [$code, json_decode((string) $resp, true)];
    }

    /** Seller username for this token (GET /oauth/identity), or ''. */
    public function identityUsername()
    {
        $this->yieldToStaff();
        $ch = curl_init($this->baseUrl . 'oauth/identity');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 6);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'User-Agent: NivessaPlaylist/1.0 +https://playlist.nivessa.com',
            'Authorization: Discogs token=' . $this->token,
        ]);
        $data = json_decode((string) curl_exec($ch), true);
        curl_close($ch);
        return is_array($data) ? (string) ($data['username'] ?? '') : '';
    }

    /** GET one of our listings. Returns [http code, listing array|null]. */
    public function getListing($listingId)
    {
        return $this->listingRequest('GET', $listingId);
    }

    /**
     * Take a For Sale listing off the marketplace by setting it to Draft
     * (kept on Discogs, can be put back on sale). Discogs needs release_id,
     * condition and price on every edit, so pass the listing from getListing().
     */
    public function draftListing($listingId, array $listing)
    {
        $body = [
            'release_id' => (int) data_get($listing, 'release.id'),
            'condition' => (string) data_get($listing, 'condition'),
            'price' => (float) data_get($listing, 'price.value'),
            'status' => 'Draft',
        ];
        if (data_get($listing, 'sleeve_condition')) {
            $body['sleeve_condition'] = (string) data_get($listing, 'sleeve_condition');
        }
        [$code, $data] = $this->listingRequest('POST', $listingId, $body);
        return [$code >= 200 && $code < 300, $code, $data];
    }

    /**
     * Change only a listing's location (Jon 12/13, kallax "Keep it here").
     * Discogs edits need release_id, condition and price, and every other field
     * is sent back as it was so nothing else on the listing changes. Pass the
     * listing from getListing(). Returns [ok, http code, body].
     */
    public function setListingLocation($listingId, array $listing, string $location)
    {
        return $this->editListingKeepingRest($listingId, $listing, ['location' => $location]);
    }

    /**
     * Put a listing on sale ('For Sale') or off sale ('Draft'), everything else sent back
     * as it was (Jon 12/14, kallax Not here / found again). Returns [ok, http code, body].
     */
    public function setListingStatus($listingId, array $listing, string $status)
    {
        return $this->editListingKeepingRest($listingId, $listing, ['status' => $status]);
    }

    /** Change only a listing's price (Sarah 12/24, ERP price edits). Returns [ok, http code, body]. */
    public function setListingPrice($listingId, array $listing, float $price)
    {
        return $this->editListingKeepingRest($listingId, $listing, ['price' => $price]);
    }

    protected function editListingKeepingRest($listingId, array $listing, array $change)
    {
        $body = [
            'release_id' => (int) data_get($listing, 'release.id'),
            'condition' => (string) data_get($listing, 'condition'),
            'price' => (float) data_get($listing, 'price.value'),
            'status' => (string) data_get($listing, 'status'),
        ];
        if ((string) data_get($listing, 'location') !== '') $body['location'] = (string) data_get($listing, 'location');
        // Discogs only takes For Sale or Draft on an edit: an Expired listing is sent as Draft unless changed.
        if ($body['status'] === 'Expired') $body['status'] = 'Draft';
        $body = array_merge($body, $change);
        foreach (['sleeve_condition', 'comments', 'external_id', 'format_quantity'] as $f) {
            $v = data_get($listing, $f);
            if ($v !== null && $v !== '') $body[$f] = $v;
        }
        if (data_get($listing, 'allow_offers') !== null) $body['allow_offers'] = (bool) data_get($listing, 'allow_offers');
        $w = data_get($listing, 'weight');
        if (is_numeric($w) && (float) $w > 0) $body['weight'] = (float) $w;
        [$code, $data] = $this->listingRequest('POST', $listingId, $body);
        return [$code >= 200 && $code < 300, $code, $data];
    }

    /**
     * Pull a page of the configured seller's marketplace inventory.
     *
     * Sarah 2026-05-15: the 55k-listing nivessa store inventory dump goes
     * through here. Discogs paginates at per_page=100 max, sort=listed,desc
     * so re-runs that pick up new listings only need the first few pages.
     * Status defaults to "For Sale" — drafts and sold get filtered server
     * side so we never page through history.
     *
     * Returns the decoded response array (with 'pagination' + 'listings').
     * On error, returns ['error' => '...'] — caller decides retry/abort.
     */
    public function fetchInventoryPage($username, $page = 1, $per_page = 100, $status = 'For Sale')
    {
        if (empty($this->token)) {
            return ['error' => 'Discogs API token not configured'];
        }
        $username = trim((string) $username);
        if ($username === '') {
            return ['error' => 'Discogs username not provided'];
        }

        $params = [
            'token' => $this->token,
            'status' => $status,
            'page' => max(1, (int) $page),
            'per_page' => min(100, max(1, (int) $per_page)),
            'sort' => 'listed',
            'sort_order' => 'desc',
        ];

        $url = $this->baseUrl . 'users/' . rawurlencode($username) . '/inventory?' . http_build_query($params);

        try {
            $this->yieldToStaff();
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
            curl_setopt($ch, CURLOPT_TIMEOUT, 30);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'User-Agent: NivessaPlaylist/1.0 +https://playlist.nivessa.com',
                'Accept: application/json',
                'Authorization: Discogs token=' . $this->token,
            ]);
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);

            if ($err) {
                return ['error' => 'cURL: ' . $err];
            }
            if ($code === 429) {
                return ['error' => 'Discogs rate limit hit (HTTP 429)', 'retry' => true];
            }
            if ($code !== 200) {
                return ['error' => 'Discogs HTTP ' . $code, 'body' => substr((string) $body, 0, 500)];
            }
            $data = json_decode($body, true);
            return is_array($data) ? $data : ['error' => 'Invalid JSON from Discogs'];
        } catch (\Exception $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * Pull a page of marketplace orders from Discogs.
     *
     * Discogs paginates with ?page=N, default per_page=50 (max 100). We
     * accept date bounds so the caller can resync a window without paging
     * through the entire history. `created_after` / `created_before`
     * accept ISO-8601 timestamps.
     *
     * Returns the decoded response. Empty array on auth/transport error.
     */
    public function fetchOrders($created_after = null, $created_before = null, $page = 1, $per_page = 100, $status = null)
    {
        if (empty($this->token)) {
            return ['error' => 'Discogs API token not configured'];
        }

        $params = [
            'token' => $this->token,
            'page' => max(1, (int)$page),
            'per_page' => min(100, max(1, (int)$per_page)),
            'sort' => 'created',
            'sort_order' => 'desc',
        ];
        if (!empty($status)) {
            $params['status'] = $status;
        }
        if (!empty($created_after)) {
            $params['created_after'] = $created_after;
        }
        if (!empty($created_before)) {
            $params['created_before'] = $created_before;
        }

        $url = $this->baseUrl . 'marketplace/orders?' . http_build_query($params);

        try {
            $this->yieldToStaff();
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
            curl_setopt($ch, CURLOPT_TIMEOUT, 30);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'User-Agent: NivessaPlaylist/1.0 +https://playlist.nivessa.com',
                'Accept: application/json',
                'Authorization: Discogs token=' . $this->token,
            ]);
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);

            if ($err) {
                return ['error' => 'cURL: ' . $err];
            }
            if ($code !== 200) {
                return ['error' => 'Discogs HTTP ' . $code, 'body' => $body];
            }
            $data = json_decode($body, true);
            return is_array($data) ? $data : ['error' => 'Invalid JSON from Discogs'];
        } catch (\Exception $e) {
            return ['error' => $e->getMessage()];
        }
    }

}
