<tr class="tr product-row" data-row-index="{{ $index }}">
    <td class="td col-name">
        {{-- {!! Form::text("products[{$index}][name]", null, [
            'class' => 'form-control',
            'required' => true,
            'placeholder' => __('product.product_name')
        ]) !!} --}}

        <div style="display: flex; position: relative; gap: 8px; flex-direction: column;" data-row-index="{{ $index }}" class="product-name-select2-container">
            <input type="text" name="{{ "products[{$index}][name]" }}" class="form-control product-name-autocomplete" data-row-index="{{ $index }}" placeholder="{{ __('product.product_name') }}"/>
        </div>
        <input type="hidden" name="{{ "products[{$index}][id]" }}" class="product-id" data-row-index="{{ $index }}"/>
        <input type="hidden" name="{{ "products[{$index}][variation_id]" }}" class="variation-id" data-row-index="{{ $index }}"/>
    </td>
    {{-- Sarah 2026-05-06 (rev 2): Artist at col 2, matches header in
         mass-create.blade.php. Touching to force Blade re-compile. --}}
    <td class="td col-artist">
        <div class="mass-add-artist-wrap">
            {!! Form::text("products[{$index}][artist]", null, [
                'class' => 'form-control mass-add-artist-input',
                'placeholder' => "Artist",
                'id' => "products_{$index}_artist",
                'autocomplete' => 'off',
            ]) !!}
        </div>
    </td>
    <td class="td col-sku" data-hide-on-selection="yes" data-row-index="{{ $index }}">
        {!! Form::text("products[{$index}][sku]", null, [
            'class' => 'form-control sku-input',
            'placeholder' => __('product.sku'),
            'data-row-index' => $index,
            'id' => "products[{$index}][sku]"
        ]) !!}
    </td>
    <td class="td col-select" data-hide-on-selection="yes" data-row-index="{{ $index }}">
        <div class="form-group category-selection-container" style="display: flex; gap: 2px; align-items: center; flex-direction: column; align-items: stretch;">
            <div style="display:flex; gap:2px; align-items:center; width:100%;">
                <div style="flex: 1; min-width: 0;">
                    <select name="products[{{ $index }}][category_combo]"
                            class="form-control select2 category-combo-select"
                            data-row-index="{{ $index }}"
                            id="products_{{ $index }}_category_combo">
                        <option value="">{{ __('messages.please_select') }}</option>
                        @foreach($category_combos ?? [] as $combo)
                            <option value="{{ $combo['id'] }}"
                                    data-category-id="{{ $combo['category_id'] }}"
                                    data-sub-category-id="{{ $combo['sub_category_id'] ?? '' }}"
                                    data-graded="{{ \App\Http\Controllers\ProductController::isGradedCategoryLabel($combo['label']) ? 1 : 0 }}">
                                {{ $combo['label'] }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <button type="button"
                        class="btn btn-primary btn-xs copy-down"
                        style="padding: 4px 6px; border-radius: 0; flex-shrink: 0;"
                        data-class="category-combo-select"
                        data-row-index="{{ $index }}"
                        title="Copy Down">
                    <i class="fa fa-arrow-down"></i>
                </button>
            </div>
            {{-- Hidden fields that are actually submitted to backend --}}
            {!! Form::hidden("products[{$index}][category_id]", null, [
                'id' => "products_{$index}_category_id",
            ]) !!}
            {!! Form::hidden("products[{$index}][sub_category_id]", null, [
                'id' => "products_{$index}_sub_category_id",
            ]) !!}
            <div class="sub-category-suggestions-container" data-row-index="{{ $index }}">
                {{-- Suggestions will be added here --}}
            </div>
        </div>
    </td>
    <td class="td col-locations">
        <div class="form-group" style="display: flex; gap: 2px; align-items: center;">
            <div style="flex: 1; min-width: 0;">
                {!! Form::select("products[{$index}][business_locations][]", $business_locations, $default_location ?? [], [
                    'class' => 'form-control select2 select2_business_locations',
                    'multiple' => 'multiple',
                    'id' => "products_{$index}_locations"
                ]) !!}
            </div>
            <button type="button" class="btn btn-primary btn-xs copy-down" style="padding: 4px 6px; border-radius: 0; flex-shrink: 0;" data-class="select2_business_locations" data-row-index="{{ $index }}" title="Copy Down">
                <i class="fa fa-arrow-down"></i>
            </button>
        </div>
    </td>
    <td class="td price-col" data-hide-on-selection="yes" data-row-index="{{ $index }}">
        <div style="display:flex; gap:2px; align-items:center;">
            {!! Form::text("products[{$index}][single_dpp_inc_tax]", null, [
                'class' => 'form-control massadd_purchase_price',
                'placeholder' => __('product.purchase_price')
            ]) !!}
            <button type="button"
                    class="btn btn-primary btn-xs copy-down"
                    style="padding: 4px 6px; border-radius: 0; flex-shrink: 0;"
                    data-class="massadd_purchase_price"
                    data-row-index="{{ $index }}"
                    title="Copy Down">
                <i class="fa fa-arrow-down"></i>
            </button>
        </div>
    </td>
    <td class="td price-col product-selling-price-row" data-hide-on-selection="yes" data-row-index="{{ $index }}">
        {!! Form::text("products[{$index}][single_dsp_inc_tax]", null, [
            'class' => 'form-control',
            'placeholder' => __('product.selling_price')
        ]) !!}
        <!-- Price recommendations removed to reduce row height -->
        <div class="product-price-recommendation-container" style="display: none;" data-row-index="{{ $index }}">

        </div>
    </td>

    {{-- Record + sleeve grade, filled from "1873085 19.99 VG+/G+" in Bulk Discogs IDs (Sarah, 2026-10-26) --}}
    <td class="td col-condition" data-hide-on-selection="yes" data-row-index="{{ $index }}">
        @php
            $woGrades = ['Sealed', 'Mint (M)', 'Near Mint (NM or M-)', 'Very Good Plus (VG+)', 'Very Good (VG)', 'Good Plus (G+)', 'Good (G)', 'Fair (F)', 'Poor (P)'];
            $woSleeves = array_merge($woGrades, ['Generic', 'No Cover', 'Not Graded']);
        @endphp
        <div style="display:flex; gap:2px; align-items:center;">
            <div style="display:flex; flex-direction:column; gap:2px; flex:1; min-width:0;">
                <select name="products[{{ $index }}][condition]" class="form-control massadd_condition" title="Media Grade">
                    <option value="">Media Grade</option>
                    @foreach($woGrades as $g)<option value="{{ $g }}">{{ $g }}</option>@endforeach
                </select>
                <select name="products[{{ $index }}][sleeve_condition]" class="form-control massadd_sleeve_condition" title="Sleeve Grade">
                    <option value="">Sleeve Grade</option>
                    @foreach($woSleeves as $g)<option value="{{ $g }}">{{ $g }}</option>@endforeach
                </select>
            </div>
            <button type="button" class="btn btn-primary btn-xs copy-down" style="padding: 4px 6px; border-radius: 0; flex-shrink: 0;" data-class="massadd_condition" data-row-index="{{ $index }}" title="Copy Down">
                <i class="fa fa-arrow-down"></i>
            </button>
        </div>
        {{-- Sarah 2026-12-11: Discogs checkbox. Checked = this copy goes to the
             Discogs Warehouse, gets listed on Discogs with the Kallax # as its
             location, and the label prints DISCOGS + the Kallax #. Kallax # is
             required when checked (checked in the save handler + massStore). --}}
        <div class="massadd-discogs-wrap" style="margin-top:4px; display:flex; gap:2px; align-items:flex-start;">
            <div style="flex:1; min-width:0;">
                <label style="display:flex; align-items:center; gap:5px; margin:0; font-weight:600; cursor:pointer; white-space:nowrap;">
                    <input type="checkbox" name="products[{{ $index }}][to_discogs]" value="1" class="massadd-to-discogs" style="margin:0; width:16px; height:16px;">
                    Discogs
                </label>
                <div class="massadd-discogs-fields" style="display:none; margin-top:3px;">
                    <span class="massadd-discogs-badge" style="display:inline-block; background:#111; color:#fff; font-weight:800; letter-spacing:1px; font-size:12px; padding:1px 6px; border-radius:3px; margin-bottom:3px;">DISCOGS</span>
                    <input type="text" name="products[{{ $index }}][discogs_kallax]" class="form-control massadd-discogs-kallax" placeholder="Kallax # (required)" maxlength="40" autocomplete="off" style="text-transform:uppercase;">
                </div>
            </div>
            <button type="button" class="btn btn-primary btn-xs massadd-discogs-copy-down" style="padding: 4px 6px; border-radius: 0; flex-shrink: 0;" title="Copy Discogs + Kallax # down">
                <i class="fa fa-arrow-down"></i>
            </button>
        </div>
    </td>

    <td class="th" style="min-width: 60px; width: 60px;">-</td>

    <td class="td expandable" data-hide-on-selection="yes" data-row-index="{{ $index }}">
        {!! Form::text("products[{$index}][bin_position]", null, [
            'class' => 'form-control',
            'placeholder' => "Bin Position (e.g., A-12)",
            'id' => "products_{$index}_bin_position"
        ]) !!}
    </td>
    <td class="td expandable" data-hide-on-selection="yes" data-row-index="{{ $index }}">
        {!! Form::text("products[{$index}][listing_location]", null, [
            'class' => 'form-control',
            'placeholder' => "Listing Location (e.g., Warehouse A)",
            'id' => "products_{$index}_listing_location"
        ]) !!}
    </td>

    <!-- Add Image URL Field -->
    <td class="td expandable" data-hide-on-selection="yes" data-row-index="{{ $index }}">
        {{-- Set by the Fetch-from-Discogs flow so the created product links
             back to its Discogs release (see addRowFromDiscogsData). --}}
        {!! Form::hidden("products[{$index}][discogs_release_id]", null, ['class' => 'discogs-release-id']) !!}
        {!! Form::text("products[{$index}][image_url]", null, [
            'class' => 'form-control',
            'placeholder' => __('product.image_url'),
        ]) !!}
    </td>
    <!-- Add Product Image Upload Field -->
    <td class="td expandable" data-hide-on-selection="yes" data-row-index="{{ $index }}">
        {!! Form::file("products[{$index}][image]", [
            'class' => 'form-control',
            'accept' => 'image/*'
        ]) !!}
    </td>

    <!-- Новая колонка: Description -->
    <td class="td expandable" data-hide-on-selection="yes" data-row-index="{{ $index }}">
        {!! Form::textarea("products[{$index}][description]", null, [
            'class' => 'form-control',
            'placeholder' => __('product.description'),
            'rows' => 2
        ]) !!}
    </td>

    <td class="td col-action">
        <button type="button" class="btn btn-danger btn-xs remove_row">
            <i class="fa fa-minus"></i>
        </button>
    </td>
</tr>