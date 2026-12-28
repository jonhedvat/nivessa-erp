{{-- "Search ERP" box, top of the sidebar. Logic: public/js/erp-search.js.
     Pages + wording: App\Utils\ErpSearchIndex and resources/data/erp_search.json. --}}
@php
    $erpSearchUser = auth()->user();
    try {
        $erpSearchPages = \App\Utils\ErpSearchIndex::forUser(Menu::instance('admin-sidebar-menu'), $erpSearchUser);
    } catch (\Throwable $e) {
        \Log::warning('ERP search index failed: ' . $e->getMessage());
        $erpSearchPages = [];
    }
    try {
        $erpSearchArtists = \App\Utils\ErpSearchIndex::lookalikeArtists($erpSearchPages, $erpSearchUser->business_id);
    } catch (\Throwable $e) {
        \Log::warning('ERP search artists failed: ' . $e->getMessage());
        $erpSearchArtists = [];
    }
    $erpSearchData = [
        'pages' => $erpSearchPages,
        'artists' => $erpSearchArtists,
        'pickUrl' => url('/erp-search/pick'),
        'guessUrl' => url('/erp-search/guess'),
        'can' => [
            'stock' => $erpSearchUser->can('product.view') || $erpSearchUser->can('sell.create'),
            'customers' => $erpSearchUser->can('customer.view') || $erpSearchUser->can('customer.view_own'),
            'orders' => $erpSearchUser->can('product.create') || $erpSearchUser->can('sell.create'),
        ],
    ];
@endphp
@if(!empty($erpSearchPages))
<style>
#erp-search { position: relative; padding: 10px 12px 8px; }
#erp-search .es-wrap { position: relative; background: #fff; border-radius: 8px; height: 38px; }
#erp-search .es-wrap > i { position: absolute; left: 11px; top: 12px; color: #6B7A90; font-size: 14px; }
#erp-search-input, #erp-search-ghost {
    position: absolute; top: 0; left: 0; width: 100%; height: 38px; margin: 0; padding: 0 10px 0 33px;
    border: 2px solid transparent; border-radius: 8px; background: transparent; box-sizing: border-box;
    font-family: inherit; font-weight: 500; font-size: 14px; line-height: 34px; letter-spacing: normal;
}
#erp-search-input { color: #1B2533; outline: none; box-shadow: none; }
#erp-search-input::placeholder { color: #6B7A90; opacity: 1; }
#erp-search-input:focus { border-color: #5EAAA8; }
#erp-search-ghost { color: #A3AEBD; white-space: pre; overflow: hidden; pointer-events: none; }
#erp-search-mini { display: none; width: 100%; background: none; border: 0; padding: 12px 0; color: #fff; font-size: 16px; }
@media (min-width: 768px) {
    .sidebar-collapse #erp-search { padding: 0; }
    .sidebar-collapse #erp-search .es-wrap { display: none; }
    .sidebar-collapse #erp-search-mini { display: block; }
}
#erp-search-drop {
    display: none; position: fixed; z-index: 100000; width: 400px; max-width: calc(100vw - 16px); overflow-y: auto;
    background: #fff; border: 1px solid #D5DBE4; border-radius: 10px; box-shadow: 0 14px 40px rgba(20,30,45,.28); padding: 6px;
}
#erp-search-drop.open { display: block; }
#erp-search-drop .es-head { padding: 6px 10px; font-size: 12px; font-weight: 600; color: #6B7A90; }
#erp-search-drop .es-row { display: flex; align-items: center; gap: 11px; padding: 8px 10px; border-radius: 7px; color: #1B2533; text-decoration: none; }
#erp-search-drop .es-row > i { width: 18px; text-align: center; color: #6B7A90; flex: none; }
#erp-search-drop .es-row:hover { background: #F2F5F8; }
#erp-search-drop .es-row.on { background: #E1F0EF; }
#erp-search-drop .es-tx { min-width: 0; }
#erp-search-drop .es-t { display: block; font-size: 14px; font-weight: 600; line-height: 1.3; overflow-wrap: anywhere; }
#erp-search-drop .es-s { display: block; font-size: 12px; color: #5C6B80; line-height: 1.3; }
@media print { #erp-search-drop { display: none !important; } }
</style>
<div id="erp-search" class="no-print">
    <div class="es-wrap">
        <div id="erp-search-ghost" aria-hidden="true"></div>
        <i class="fa fas fa-search"></i>
        <input id="erp-search-input" type="text" placeholder="Search ERP" aria-label="Search ERP" title="Find any page (Ctrl+K)" autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false">
    </div>
    <button type="button" id="erp-search-mini" title="Search ERP" aria-label="Search ERP"><i class="fa fas fa-search"></i></button>
</div>
<script type="application/json" id="erp-search-data">{!! json_encode($erpSearchData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) !!}</script>
<script defer src="{{ asset('js/erp-search.js?v=' . $asset_v) }}"></script>
@endif
