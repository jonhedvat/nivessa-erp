<?php

namespace App\Services\Ebay;

use App\Business;
use App\Category;
use App\DataTransferObjects\EbayListingDraft;
use App\Product;
use App\Services\DiscogsService;
use Illuminate\Support\Facades\Cache;
use App\Utils\BusinessUtil;
use Illuminate\Support\Facades\Schema;

class EbayProductListingMapper
{
    /** @var BusinessUtil */
    private $businessUtil;

    public function __construct(?BusinessUtil $businessUtil = null)
    {
        $this->businessUtil = $businessUtil ?: new BusinessUtil();
    }

    /**
     * Build a listing draft from product + default/first variation.
     *
     * @param int $productId
     * @param int $businessId
     * @return EbayListingDraft|null
     */
    public function fromProductId($productId, $businessId, $locationId = null)
    {
        $product = Product::where('business_id', $businessId)->find($productId);
        if (!$product) {
            return null;
        }

        return $this->fromProduct($product, $businessId, $locationId);
    }

    public function fromProduct(Product $product, $businessId, $locationId = null)
    {
        $settings = $this->businessUtil->getApiSettings($businessId);
        $ebaySettings = $settings['ebay'] ?? [];

        $product->load(['product_locations']);

        $variation = $product->variations()
            ->with(['variation_location_details'])
            ->orderBy('id')
            ->first();

        $shipFrom = $locationId
            ? $this->chosenShipFromLocation((int) $locationId, $variation, $ebaySettings, $businessId)
            : null;
        if (!$shipFrom) {
            $shipFrom = $this->resolveShipFromLocation($product, $variation, $ebaySettings);
        }

        $draft = new EbayListingDraft();
        $draft->product_id = (int) $product->id;
        $draft->sku = $this->resolveSku($variation, $product);
        $draft->title = $this->resolveTitle($product);
        $draft->description = trim((string) ($product->product_description ?: $product->name));
        // Bin goes at the end of the description (like the Discogs location) so it can be pulled when it sells.
        $bin = trim((string) ($product->bin_position ?? '')) ?: trim((string) ($product->listing_location ?? ''));
        if ($bin !== '') {
            $draft->description .= '<br><br>Bin: ' . e($bin);
        }
        $draft->price = $variation ? (float) $variation->sell_price_inc_tax : 0;
        $draft->currency = $this->resolveCurrency($businessId);
        $draft->quantity = $shipFrom['quantity'];
        $draft->erp_location_id = $shipFrom['erp_location_id'];
        $draft->erp_location_name = $shipFrom['erp_location_name'];
        $draft->merchant_location_key = $shipFrom['merchant_location_key'];
        $draft->category_id = $this->resolveCategoryId($product, $ebaySettings);
        $draft->condition = $this->resolveCondition($product, (string) $draft->category_id, $ebaySettings);
        $draft->package = $this->resolvePackage($product, (string) $draft->category_id);
        $draft->shipping_kind = $this->resolveShippingKind($product, (string) $draft->category_id, (float) $draft->price);
        $draft->image_urls = $this->resolveImageUrls($product);
        $draft->aspects = $this->resolveAspects($product, (string) $draft->category_id);
        $draft->not_for_selling = !empty($product->not_for_selling);

        if (Schema::hasColumn('products', 'ebay_listing_id')) {
            $draft->ebay_listing_id = $product->ebay_listing_id;
        }
        if (Schema::hasColumn('products', 'listing_status')) {
            $draft->listing_status = $product->listing_status;
        }

        return $draft;
    }

    private function resolveSku($variation, Product $product)
    {
        if ($variation && !empty($variation->sub_sku)) {
            return $variation->sub_sku;
        }
        if (!empty($product->sku)) {
            return $product->sku;
        }
        return 'NIV-' . $product->id;
    }

    private function resolveTitle(Product $product)
    {
        $title = trim((string) $product->name);
        $artist = trim((string) ($product->artist ?? ''));
        if ($artist !== '' && stripos($title, $artist) === false) {
            $title = $artist . ' - ' . $title;
        }
        if (mb_strlen($title) > 80) {
            $title = mb_substr($title, 0, 80);
        }
        return $title;
    }

    /**
     * Pick ERP store + eBay merchantLocationKey from product_locations and stock.
     *
     * @return array{erp_location_id: ?int, erp_location_name: ?string, merchant_location_key: string, quantity: int}
     */
    private function resolveShipFromLocation(Product $product, $variation, array $ebaySettings)
    {
        $locationMap = $ebaySettings['location_map'] ?? [];
        $assigned = $product->product_locations;
        $assignedIds = $assigned->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all();

        $qtyByLocation = [];
        if ($variation) {
            foreach ($variation->variation_location_details as $vld) {
                $lid = (int) $vld->location_id;
                if (empty($assignedIds) || in_array($lid, $assignedIds, true)) {
                    $qtyByLocation[$lid] = (int) ($qtyByLocation[$lid] ?? 0) + (int) $vld->qty_available;
                }
            }
        }

        $pick = null;
        $maxQty = -1;
        if (!empty($assignedIds)) {
            foreach ($assigned as $loc) {
                $lid = (int) $loc->id;
                $q = (int) ($qtyByLocation[$lid] ?? 0);
                if ($q > $maxQty) {
                    $maxQty = $q;
                    $pick = $loc;
                }
            }
            if ($pick === null) {
                $pick = $assigned->first();
                $maxQty = (int) ($qtyByLocation[(int) $pick->id] ?? 0);
            }
        }

        if ($pick !== null) {
            $lid = (int) $pick->id;
            $key = $locationMap[(string) $lid] ?? EbayInventoryApiClient::merchantKeyForLocationName($pick->name, $lid);
            $qty = $maxQty > 0 ? $maxQty : max(1, (int) array_sum($qtyByLocation));
            return [
                'erp_location_id' => $lid,
                'erp_location_name' => $pick->name,
                'merchant_location_key' => $key,
                'quantity' => max(1, $qty),
            ];
        }

        $fallbackKey = $this->defaultMerchantLocationKey($locationMap);
        $totalQty = $variation
            ? max(1, (int) $variation->variation_location_details->sum('qty_available'))
            : 1;

        return [
            'erp_location_id' => null,
            'erp_location_name' => null,
            'merchant_location_key' => $fallbackKey,
            'quantity' => $totalQty,
        ];
    }

    /** Store picked in the List-on-eBay popup. */
    private function chosenShipFromLocation($locationId, $variation, array $ebaySettings, $businessId)
    {
        $loc = \App\BusinessLocation::where('business_id', $businessId)->find($locationId);
        if (!$loc) {
            return null;
        }
        $locationMap = $ebaySettings['location_map'] ?? [];
        $qty = $variation
            ? (int) $variation->variation_location_details->where('location_id', $loc->id)->sum('qty_available')
            : 0;
        return [
            'erp_location_id' => (int) $loc->id,
            'erp_location_name' => $loc->name,
            'merchant_location_key' => $locationMap[(string) $loc->id] ?? EbayInventoryApiClient::merchantKeyForLocationName($loc->name, $loc->id),
            'quantity' => max(1, $qty),
        ];
    }

    private function defaultMerchantLocationKey(array $locationMap)
    {
        if (!empty($locationMap)) {
            return (string) reset($locationMap);
        }
        return 'nivessa-hollywood';
    }

    /**
     * eBay needs public https:// photo URLs. Sources, in order: the product's own
     * photo, any attached media photos, then the Discogs cover for its release id.
     * Local URLs are forced to https (APP_URL may be http) and only used when the
     * file is actually on disk.
     */
    private function resolveImageUrls(Product $product)
    {
        $urls = [];
        if (!empty($product->image) && $product->image !== 'default.png'
            && is_file(public_path('uploads/img/' . $product->image))) {
            $urls[] = $this->publicUrl('uploads/img/' . rawurlencode($product->image));
        }

        try {
            foreach ($product->media()->orderBy('id')->get() as $m) {
                if (preg_match('/\.(jpe?g|png|gif|webp)$/i', (string) $m->file_name)
                    && is_file(public_path('uploads/media/' . $m->file_name))) {
                    $urls[] = $this->publicUrl('uploads/media/' . rawurlencode($m->file_name));
                }
            }
        } catch (\Throwable $e) {
            // media table optional
        }

        $urls = array_values(array_unique(array_filter($urls)));
        if (empty($urls) && !empty($product->discogs_release_id)) {
            $cover = $this->discogsCoverUrl($product->discogs_release_id, $product->business_id);
            if ($cover) {
                $urls[] = $cover;
            }
        }

        return array_slice($urls, 0, 12);
    }

    /** Public https URL for a file under public/ (APP_URL on prod is http://localhost). */
    private function publicUrl($path)
    {
        $base = rtrim((string) env('EBAY_PUBLIC_IMAGE_BASE', 'https://playlist.nivessa.com'), '/');
        return $this->toHttps($base . '/' . ltrim($path, '/'));
    }

    private function toHttps($url)
    {
        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }
        if (stripos($url, 'http://') === 0) {
            $url = 'https://' . substr($url, 7);
        }
        if (stripos($url, 'https://') !== 0) {
            return null;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '' || $host === 'localhost' || $host === '127.0.0.1') {
            return null;
        }
        return $url;
    }

    private function discogsCoverUrl($releaseId, $businessId)
    {
        $releaseId = (int) $releaseId;
        if ($releaseId < 1) {
            return null;
        }
        $key = 'ebay-discogs-cover:' . $releaseId;
        $hit = Cache::get($key);
        if ($hit !== null) {
            return $hit ?: null;
        }
        $url = '';
        try {
            $res = (new DiscogsService($businessId))->getReleaseById($releaseId);
            if (!empty($res['error'])) {
                return null; // rate limit / outage: try again next time
            }
            if (!empty($res['data'])) {
                $data = json_decode(json_encode($res['data']), true);
                $images = $data['images'] ?? [];
                usort($images, function ($a, $b) {
                    return (($a['type'] ?? '') === 'primary' ? 0 : 1) - (($b['type'] ?? '') === 'primary' ? 0 : 1);
                });
                foreach ($images as $img) {
                    $u = $this->toHttps($img['uri'] ?? '');
                    if ($u) {
                        $url = $u;
                        break;
                    }
                }
            }
        } catch (\Throwable $e) {
            return null; // don't cache transient failures
        }
        Cache::put($key, $url, now()->addDays(30));
        return $url ?: null;
    }

    private function resolveCategoryId(Product $product, array $ebaySettings)
    {
        foreach ([$product->sub_category_id, $product->category_id] as $catId) {
            $id = $this->categoryEbayId($catId);
            if ($id !== '') {
                return $id;
            }
        }

        $parentId = null;
        if (!empty($product->sub_category_id)) {
            $parentId = Category::where('id', $product->sub_category_id)->value('parent_id');
            if (!empty($parentId)) {
                $id = $this->categoryEbayId($parentId);
                if ($id !== '') {
                    return $id;
                }
            }
        }

        $byName = $this->ebayIdFromCategoryNames($product, $parentId);
        if ($byName !== '') {
            return $byName;
        }

        $default = trim((string) ($ebaySettings['default_category_id'] ?? ''));
        if ($default !== '') {
            return $default;
        }

        return $this->suggestedCategoryId($product);
    }

    /** Last resort: ask eBay which category fits "<category> <artist> <name>". */
    private function suggestedCategoryId(Product $product)
    {
        $catName = (string) Category::where('id', $product->category_id)->value('name');
        $q = trim($catName . ' ' . ($product->artist ?? '') . ' ' . $product->name);
        $key = 'ebay-cat-suggest:' . md5(mb_strtolower($q));
        $hit = Cache::get($key);
        if ($hit !== null) {
            return $hit;
        }
        try {
            $id = (new \App\Services\EbayService($product->business_id))->suggestCategoryId($q);
        } catch (\Throwable $e) {
            return '';
        }
        if ($id !== '') {
            Cache::put($key, $id, now()->addDays(30));
        }
        return $id;
    }

    /**
     * Fallback when no eBay id is set on the category: guess the eBay US leaf
     * category from our category/subcategory names (e.g. "Vinyl - Used" -> Records).
     */
    private function ebayIdFromCategoryNames(Product $product, $parentId = null)
    {
        // Format lives on the category ("Vinyl - Used"); subcategories are usually
        // genres, so check the category (and parent) before the subcategory.
        $ids = array_values(array_unique(array_filter([$product->category_id, $parentId, $product->sub_category_id])));
        if (empty($ids)) {
            return '';
        }
        $byId = Category::whereIn('id', $ids)->pluck('name', 'id');
        foreach ($ids as $catId) {
            $guess = $this->guessEbayId(mb_strtolower((string) ($byId[$catId] ?? '')));
            if ($guess !== '') {
                return $guess;
            }
        }
        return '';
    }

    private function guessEbayId($names)
    {
        $rules = [
            '/\bvhs\b/' => '309',
            '/\b(dvds?|blu-?ray)\b/' => '617',
            '/turntable|record player/' => '48458',
            '/video ?games?|\bconsoles?\b|nintendo|playstation|xbox|sega/' => '139973',
            '/pok(e|é)mon|magic|yu-?gi|tcg|\bccg\b|digimon|one piece|lorcana/' => '183454',
            '/cards?\b/' => '261328',
            '/comic/' => '259104',
            '/magazine/' => '280',
            '/\bbooks?\b/' => '261186',
            '/shirt|\btees?\b|hoodie|apparel|clothing/' => '15687',
            '/cassette|\btapes?\b/' => '176983',
            '/\bcds?\b/' => '176984',
            '/vinyl|\blps?\b|7"|12"|\b45s?\b|\brecords?\b/' => '176985',
        ];
        foreach ($rules as $rx => $ebayId) {
            if (preg_match($rx, $names)) {
                return $ebayId;
            }
        }
        return '';
    }

    private function resolveShippingKind(Product $product, $categoryId, $price)
    {
        $catName = mb_strtolower((string) Category::where('id', $product->category_id)->value('name'));
        if (preg_match('/card/', $catName) || in_array($categoryId, ['261328', '183454'], true)) {
            return $price >= 20 ? 'card_high' : 'card_low';
        }
        if (preg_match('/turntable|record player|player|deck|receiver|speaker|amp|equipment/', $catName) || $categoryId === '48458') {
            return 'equipment';
        }
        if (preg_match('/vinyl|\blp\b|7"|\b45\b|\bcds?\b|cassette/', $catName) || in_array($categoryId, ['176985', '176984', '176983'], true)) {
            return 'media';
        }
        return 'general';
    }

    /**
     * Packed shipping weight + box by format (eBay calculated shipping needs it).
     * Weights include the mailer: LP ~1.5 lb, 7" / CD / DVD ~8 oz, cassette ~6 oz.
     * Always PACKAGE_THICK_ENVELOPE: MAILING_BOX/LETTER pass the inventory call but
     * publish rejects them for our shipping policy (err 216305 MailingBoxes).
     */
    private function resolvePackage(Product $product, $categoryId)
    {
        $catName = mb_strtolower((string) Category::where('id', $product->category_id)->value('name'));
        $box = function ($lbs, $l, $w, $h, $type = 'PACKAGE_THICK_ENVELOPE') {
            return [
                'packageType' => $type,
                'weight' => ['value' => $lbs, 'unit' => 'POUND'],
                'dimensions' => ['length' => $l, 'width' => $w, 'height' => $h, 'unit' => 'INCH'],
            ];
        };
        if (preg_match('/7"|\b45\b|7 inch/', $catName)) {
            return $box(0.5, 8, 8, 1);
        }
        if (preg_match('/vinyl|\blp\b/', $catName) || $categoryId === '176985') {
            return $box(1.5, 13, 13, 1);
        }
        if (preg_match('/cassette/', $catName) || $categoryId === '176983') {
            return $box(0.375, 6, 4, 1);
        }
        if (preg_match('/\bcds?\b|dvd|blu/', $catName) || in_array($categoryId, ['176984', '617'], true)) {
            return $box(0.5, 7, 6, 1);
        }
        if (preg_match('/vhs/', $catName) || $categoryId === '309') {
            return $box(0.75, 9, 5, 2);
        }
        if (preg_match('/card/', $catName)) {
            return $box(0.25, 6, 4, 1);
        }
        return $box(1.5, 12, 10, 3);
    }

    /**
     * Pick a condition eBay accepts for this category. Sealed items -> New;
     * used -> "Used" (3000 = USED_EXCELLENT, the only used option for Records/CDs/
     * Cassettes), else the best used grade the category allows.
     */
    private function resolveCondition(Product $product, $categoryId, array $ebaySettings)
    {
        $enum = [
            1000 => 'NEW', 1500 => 'NEW_OTHER', 1750 => 'NEW_WITH_DEFECTS', 2750 => 'LIKE_NEW',
            2990 => 'PRE_OWNED_EXCELLENT', 3000 => 'USED_EXCELLENT', 4000 => 'USED_VERY_GOOD',
            5000 => 'USED_GOOD', 6000 => 'USED_ACCEPTABLE', 3010 => 'PRE_OWNED_FAIR',
        ];
        $names = mb_strtolower(implode(' ', Category::whereIn('id', array_filter([$product->category_id, $product->sub_category_id]))->pluck('name')->all()));
        $sealed = (bool) preg_match('/sealed|\bnew\b/', $names);
        $prefer = $sealed
            ? [1000, 1500, 2750, 3000]
            : [3000, 4000, 5000, 2990, 2750, 6000, 3010, 1500];

        $allowed = [];
        if ($categoryId !== '') {
            $key = 'ebay-cond-ids:' . $categoryId;
            $allowed = Cache::get($key);
            if ($allowed === null) {
                try {
                    $allowed = (new \App\Services\EbayService($product->business_id))->allowedConditionIds($categoryId);
                } catch (\Throwable $e) {
                    $allowed = [];
                }
                if ($allowed) {
                    Cache::put($key, $allowed, now()->addDays(30));
                }
            }
        }
        foreach ($prefer as $id) {
            if (in_array($id, (array) $allowed, true)) {
                return $enum[$id];
            }
        }
        // Lookup failed: New for sealed, "Used" (3000) for music, else the setting.
        if ($sealed) {
            return 'NEW';
        }
        if (in_array($categoryId, ['176985', '176984', '176983'], true)) {
            return 'USED_EXCELLENT';
        }
        return trim((string) ($ebaySettings['default_condition'] ?? 'USED_GOOD'));
    }

    /**
     * Item specifics. eBay rejects publish when a required one (Records/CDs/Cassettes:
     * Artist) is missing, so fill what we know from the product, then give every
     * other required aspect of the category a safe value.
     */
    private function resolveAspects(Product $product, $categoryId)
    {
        $name = trim((string) $product->name);
        $artist = trim((string) ($product->artist ?? ''));
        $release = $name;
        if ($artist === '' && preg_match('/^(.+?)\s+[-–—]\s+(.+)$/u', $name, $m)) {
            $artist = trim($m[1]);
            $release = trim($m[2]);
        } elseif ($artist !== '' && stripos($name, $artist . ' - ') === 0) {
            $release = trim(mb_substr($name, mb_strlen($artist) + 3));
        }

        $catNames = Category::whereIn('id', array_filter([$product->category_id, $product->sub_category_id]))
            ->pluck('name', 'id');
        $catName = mb_strtolower((string) ($catNames[$product->category_id] ?? ''));
        $genre = trim((string) ($catNames[$product->sub_category_id] ?? ''));

        $known = [];
        $known['Artist'] = $artist !== '' ? $artist : 'Various';
        if ($release !== '') {
            $known['Release Title'] = mb_substr($release, 0, 65);
        }
        $format = trim((string) ($product->format ?? ''));
        if ($format === '') {
            if (preg_match('/vinyl|\blps?\b|7"|\b45s?\b/', $catName) || $categoryId === '176985') {
                $format = 'Record';
            } elseif (preg_match('/cassette/', $catName) || $categoryId === '176983') {
                $format = 'Cassette';
            } elseif (preg_match('/\bcds?\b/', $catName) || $categoryId === '176984') {
                $format = 'CD';
            }
        }
        if ($format !== '') {
            $known['Format'] = $format;
        }
        if ($categoryId === '176985') {
            $known['Record Size'] = preg_match('/7"|\b45s?\b|7 inch/', $catName) ? '7"' : '12"';
        }
        if ($genre !== '' && !preg_match('/vinyl|\bcds?\b|cassette|sealed|used/i', $genre)) {
            $known['Genre'] = $genre;
        }

        $schema = [];
        if ($categoryId !== '') {
            $key = 'ebay-aspects:' . $categoryId;
            $schema = Cache::get($key);
            if ($schema === null) {
                try {
                    $schema = (new \App\Services\EbayService($product->business_id))->categoryAspects($categoryId);
                } catch (\Throwable $e) {
                    $schema = [];
                }
                if ($schema) {
                    Cache::put($key, $schema, now()->addDays(7));
                }
            }
        }

        $aspects = [];
        $byLower = [];
        foreach ((array) $schema as $a) {
            $byLower[mb_strtolower($a['name'])] = $a;
        }
        $put = function ($name, $value) use (&$aspects, $byLower) {
            $a = $byLower[mb_strtolower($name)] ?? null;
            $value = mb_substr(trim((string) $value), 0, 65);
            if ($value === '') {
                return;
            }
            if ($a && $a['mode'] === 'SELECTION_ONLY' && !empty($a['values'])) {
                $hit = null;
                foreach ($a['values'] as $v) {
                    if (mb_strtolower($v) === mb_strtolower($value)) {
                        $hit = $v;
                        break;
                    }
                }
                if ($hit === null) {
                    return; // not an allowed value; let the required fill below handle it
                }
                $value = $hit;
            }
            $aspects[$a['name'] ?? $name] = [$value];
        };

        foreach ($known as $n => $v) {
            // Only send aspects the category has; if the lookup failed, send them all.
            if (empty($byLower) || isset($byLower[mb_strtolower($n)])) {
                $put($n, $v);
            }
        }

        foreach ((array) $schema as $a) {
            if (!$a['required'] || isset($aspects[$a['name']])) {
                continue;
            }
            $vals = $a['values'];
            $pick = null;
            foreach (['Unbranded', 'Does not apply', 'Unknown', 'Not Applicable', 'Other'] as $safe) {
                foreach ($vals as $v) {
                    if (strcasecmp($v, $safe) === 0) {
                        $pick = $v;
                        break 2;
                    }
                }
            }
            if ($pick === null) {
                $pick = $a['mode'] === 'SELECTION_ONLY' && !empty($vals)
                    ? $vals[0]
                    : (mb_strtolower($a['name']) === 'brand' ? 'Unbranded' : 'Does not apply');
            }
            $aspects[$a['name']] = [$pick];
        }

        return $aspects;
    }

    private function categoryEbayId($categoryId)
    {
        if (empty($categoryId) || !Schema::hasColumn('categories', 'ebay_category_ids')) {
            return '';
        }
        $raw = Category::where('id', $categoryId)->value('ebay_category_ids');
        if (empty($raw)) {
            return '';
        }
        $parts = explode(',', str_replace(' ', '', $raw));
        return trim((string) ($parts[0] ?? ''));
    }

    private function resolveCurrency($businessId)
    {
        $business = Business::find($businessId);
        if ($business && !empty($business->currency_id)) {
            $code = \App\Currency::where('id', $business->currency_id)->value('code');
            if (!empty($code)) {
                return $code;
            }
        }
        return 'USD';
    }
}
