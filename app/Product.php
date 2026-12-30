<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    /**
     * The attributes that aren't mass assignable.
     *
     * @var array
     */
    protected $guarded = ['id'];

    // Belt-and-suspenders: any save that would push created_at/updated_at into
    // the future (server clock drift, sync job in a wrong TZ, manual SQL via
    // the model) gets clamped to now(). The /products list sorts on these.
    protected static function booted()
    {
        static::saving(function ($product) {
            $now = now();
            if ($product->updated_at && $product->updated_at->gt($now)) {
                $product->updated_at = $now;
            }
            if ($product->created_at && $product->created_at->gt($now)) {
                $product->created_at = $now;
            }
        });
    }

    protected $appends = ['image_url'];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'sub_unit_ids' => 'array',
    ];
    
    /**
     * Get the products image.
     *
     * @return string
     */
    public function getImageUrlAttribute()
    {
        if (!empty($this->image)) {
            $image_url = asset('/uploads/img/' . rawurlencode($this->image));
        } else {
            $image_url = asset('/img/default.png');
        }
        return $image_url;
    }

    /**
    * Get the products image path.
    *
    * @return string
    */
    public function getImagePathAttribute()
    {
        if (!empty($this->image)) {
            $image_path = public_path('uploads') . '/' . config('constants.product_img_path') . '/' . $this->image;
        } else {
            $image_path = null;
        }
        return $image_path;
    }

    public function product_variations()
    {
        return $this->hasMany(\App\ProductVariation::class);
    }
    
    /**
     * Get the brand associated with the product.
     */
    public function brand()
    {
        return $this->belongsTo(\App\Brands::class);
    }
    
    /**
    * Get the unit associated with the product.
    */
    public function unit()
    {
        return $this->belongsTo(\App\Unit::class);
    }

    /**
    * Get the unit associated with the product.
    */
    public function second_unit()
    {
        return $this->belongsTo(\App\Unit::class, 'secondary_unit_id');
    }

    /**
     * True only when the second unit differs from the main one. Most products
     * have Pc(s) for both, which put two identical quantity boxes on the
     * purchase form; counts typed in the second never reached stock or labels.
     */
    public function hasDistinctSecondUnit()
    {
        if (empty($this->second_unit)) {
            return false;
        }

        return empty($this->unit)
            || strcasecmp(trim($this->second_unit->short_name), trim($this->unit->short_name)) !== 0;
    }

    /**
     * Get category associated with the product.
     */
    public function category()
    {
        return $this->belongsTo(\App\Category::class);
    }
    /**
     * Get sub-category associated with the product.
     */
    public function sub_category()
    {
        return $this->belongsTo(\App\Category::class, 'sub_category_id', 'id');
    }

    // Drinks and snacks are never taxed at POS — combine the explicit
    // tax_exempt flag with a category-name match so newly added beverage/
    // snack products inherit the rule without per-row toggling.
    // Exception: carbonated drinks (sodas, seltzers) ARE taxable in CA even
    // when the rest of the snacks/drinks shelf is exempt, so a name match
    // pulls them back into the taxable subtotal.
    public function isTaxExempt()
    {
        if (!empty($this->tax_exempt) && $this->tax_exempt == 1) {
            return true;
        }

        foreach ([$this->category_id, $this->sub_category_id] as $cat_id) {
            if (empty($cat_id)) {
                continue;
            }
            $name = \App\Category::where('id', $cat_id)->value('name');
            if ($name && self::categoryNameIsTaxExempt($name)) {
                if (self::nameIsCarbonatedDrink($this->name ?? '')) {
                    return false;
                }
                return true;
            }
        }
        return false;
    }

    // Narrow on purpose: only matches category names containing "drink" or
    // "snack" so vinyl/records/equipment/clothing categories cannot be
    // accidentally exempted. Sarah's category for drinks+snacks is literally
    // "Snacks & Drinks", which both stems hit.
    public static function categoryNameIsTaxExempt($name)
    {
        if (!is_string($name) || $name === '') {
            return false;
        }
        return stripos($name, 'drink') !== false
            || stripos($name, 'snack') !== false
            // Renting the basement is a room rental, not a sale of goods.
            || strcasecmp(trim($name), \App\Services\BasementEvents::CATEGORY) === 0;
    }

    // Carbonated drinks (incl. energy drinks) are taxable in CA. Detect by
    // name so newly added sodas/energy drinks in the Snacks & Drinks
    // category get taxed without per-row toggling. Keep the keyword list
    // specific to obvious carbonated brands and stems — false positives
    // only over-tax (worse than under-taxing legally, but still annoying),
    // so avoid bare words like "pop" or "mug" that collide with non-drink
    // products (popcorn, mug merch, etc.). Energy-drink brand names use
    // phrase form (e.g. "monster energy", "bang energy") where the bare
    // brand could collide with snack SKUs in the same category.
    public static function nameIsCarbonatedDrink($name)
    {
        if (!is_string($name) || $name === '') {
            return false;
        }
        $needles = [
            'carbonated', 'soda', 'sparkling', 'seltzer', 'fizzy',
            'cola', 'coke', 'coca-cola', 'pepsi',
            'sprite', 'fanta', 'dr pepper', 'dr. pepper',
            'mountain dew', 'mtn dew',
            '7up', '7-up', '7 up',
            'ginger ale', 'ginger beer', 'root beer', 'cream soda',
            'la croix', 'lacroix', 'topo chico', 'perrier',
            'pellegrino', 'schweppes', 'canada dry', 'sunkist',
            // Energy drinks — carbonated, taxable in CA.
            'energy drink',
            'red bull', 'redbull',
            'monster energy',
            'rockstar',
            'celsius',
            'bang energy',
            'reign',
            'c4 energy',
            '5-hour energy', '5 hour energy',
            'nos energy',
            'alani nu', 'alani',
            'ghost energy',
            'prime energy',
            'zoa',
        ];
        foreach ($needles as $needle) {
            if (stripos($name, $needle) !== false) {
                return true;
            }
        }
        return false;
    }
    
    /**
     * Get the brand associated with the product.
     */
    public function product_tax()
    {
        return $this->belongsTo(\App\TaxRate::class, 'tax', 'id');
    }

    /**
     * Get the variations associated with the product.
     */
    public function variations()
    {
        return $this->hasMany(\App\Variation::class);
    }

    /**
     * If product type is modifier get products associated with it.
     */
    public function modifier_products()
    {
        return $this->belongsToMany(\App\Product::class, 'res_product_modifier_sets', 'modifier_set_id', 'product_id');
    }

    /**
     * If product type is modifier get products associated with it.
     */
    public function modifier_sets()
    {
        return $this->belongsToMany(\App\Product::class, 'res_product_modifier_sets', 'product_id', 'modifier_set_id');
    }

    /**
     * Get the purchases associated with the product.
     */
    public function purchase_lines()
    {
        return $this->hasMany(\App\PurchaseLine::class);
    }

    /**
     * Scope a query to only include active products.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeActive($query)
    {
        return $query->where('products.is_inactive', 0);
    }

    /**
     * Scope a query to only include inactive products.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeInactive($query)
    {
        return $query->where('products.is_inactive', 1);
    }

    /**
     * Scope a query to only include products for sales.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeProductForSales($query)
    {
        return $query->where('not_for_selling', 0);
    }

    /**
     * Scope a query to only include products not for sales.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeProductNotForSales($query)
    {
        return $query->where('not_for_selling', 1);
    }

    public function product_locations()
    {
        return $this->belongsToMany(\App\BusinessLocation::class, 'product_locations', 'product_id', 'location_id');
    }

    /**
     * Scope a query to only include products available for a location.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeForLocation($query, $location_id)
    {
        return $query->where(function ($q) use ($location_id) {
            $q->whereHas('product_locations', function ($query) use ($location_id) {
                $query->where('product_locations.location_id', $location_id);
            });
        });
    }
    
    public function sales_person()
    {
        return $this->belongsTo(\App\User::class, 'created_by');
    }

    /**
     * Get warranty associated with the product.
     */
    public function warranty()
    {
        return $this->belongsTo(\App\Warranty::class);
    }

    public function media()
    {
        return $this->morphMany(\App\Media::class, 'model');
    }

    public function rack_details()
    {
        return $this->hasMany(\App\ProductRack::class);
    }
}
