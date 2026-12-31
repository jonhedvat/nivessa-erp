<style>
.icd-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 18px; margin: 10px 0 12px; }
.icd-pills { display: inline-flex; border: 1px solid #DFD2B3; border-radius: 8px; overflow: hidden; background: #fff; }
.icd-pills button { border: 0; background: transparent; padding: 7px 12px; font-size: 13px; font-weight: 600; color: #5A5045; }
.icd-pills button + button { border-left: 1px solid #ECE3CF; }
.icd-pills button.on { background: #FFF2B3; color: #1F1B16; }
.icd-scroll { overflow-x: auto; }
.icd-tbl { width: 100%; background: #fff; font-size: 14px; }
.icd-tbl th { font-size: 12px; color: #5A5045; padding: 8px 10px; border-bottom: 2px solid #ECE3CF; white-space: nowrap; }
.icd-tbl td { padding: 9px 10px; border-bottom: 1px solid #ECE3CF; vertical-align: top; }
.icd-tbl .num { text-align: right; font-variant-numeric: tabular-nums; }
.icd-term { font-weight: 700; color: #1F1B16; }
.icd-sub { font-size: 12px; color: #6f6457; }
.icd-zero { color: #8A3A2E; font-weight: 700; }
.icd-pick { display: flex; align-items: center; gap: 8px; margin: 0 0 5px; font-weight: 400; min-width: 300px; }
.icd-pick input[type=checkbox] { margin: 0; flex: none; }
.icd-pick input[type=number] { width: 52px; height: 26px; padding: 2px 6px; flex: none; }
.icd-fmt { flex: none; font-size: 11px; font-weight: 700; padding: 1px 6px; border-radius: 4px; background: #F7F1E3; color: #5A4410; }
.icd-ordered { color: #2e7d32; font-size: 12px; white-space: nowrap; }
.icd-msg { padding: 24px 0; text-align: center; color: #6f6457; }
.icd-note { margin: 8px 0 0; font-size: 12px; color: #6f6457; }
.icd-box { padding: 14px 15px; }
.icd-box .ica-step-title { font-size: 20px; margin: 0 0 4px; }
@media print { #ica_search_demand { display: none; } }
</style>
<div class="{{ empty($icdReorder) ? 'ica-step-card' : 'box box-solid icd-box' }}" id="ica_search_demand">
    <div class="ica-step-head">
        @if(empty($icdReorder))<span class="ica-step-badge">Before you order</span>@endif
        <h2 class="ica-step-title">What people asked for that we don't have</h2>
    </div>
    <div class="ica-step-note">Searches on nivessa.com, plus searches at the register that found nothing. {{ empty($icdReorder) ? 'Tick a title and it goes on your order list, UPC included.' : 'Tick a title and it goes into the order lists at the bottom, UPC included.' }}</div>
    <div class="icd-bar">
        <span class="icd-pills" data-icd="days">
            <button type="button" data-v="30" class="on">Last month</button>
            <button type="button" data-v="60">Last 2 months</button>
        </span>
        <span class="icd-pills" data-icd="source">
            <button type="button" data-v="all" class="on">Both</button>
            <button type="button" data-v="web">Website</button>
            <button type="button" data-v="pos">Register</button>
        </span>
        <span class="icd-pills" data-icd="stock">
            <button type="button" data-v="none" class="on">None in stock anywhere</button>
            <button type="button" data-v="store">None at this store</button>
            <button type="button" data-v="sealed">No sealed at this store</button>
        </span>
        <label style="margin:0; font-weight:400;"><input type="checkbox" id="icd_orderable" @if(!empty($icdReorder)) checked @endif> Only what a distributor has</label>
        <label style="margin:0; font-weight:400;"><input type="checkbox" id="icd_other"> Include non-music</label>
    </div>
    <div id="icd_body"><div class="icd-msg"><i class="fa fa-spinner fa-spin"></i> Checking searches against stock and distributors…</div></div>
</div>
