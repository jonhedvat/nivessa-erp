<style>
.tr { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; color: #1F1B16; max-width: 1080px; margin: 0 auto; padding: 20px 16px 90px; font-size: 16px; line-height: 1.55; }
.tr *, .tr *::before { box-sizing: border-box; }
.content-wrapper { background: #FAF6EE !important; }
.tr h1 { font-size: 30px; font-weight: 800; letter-spacing: -.01em; margin: 0 0 4px; line-height: 1.2; }
.tr h2 { font-size: 21px; font-weight: 800; margin: 0; line-height: 1.25; }
.tr p { margin: 0 0 12px; }
.tr a.tr-link { color: #13507a !important; font-weight: 600; text-decoration: underline; text-underline-offset: 2px; }
.tr-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap; }
.tr-bar { height: 10px; background: #ECE3CF; border-radius: 6px; overflow: hidden; }
.tr-bar > i { display: block; height: 100%; background: #1b6ca8; border-radius: 6px; transition: width .25s ease; }
.tr .tr-btn { display: inline-flex; align-items: center; justify-content: center; min-height: 46px; padding: 10px 22px; border-radius: 9px; border: 1px solid #1b6ca8; background: #1b6ca8; color: #fff !important; font: inherit; font-weight: 700; text-decoration: none; cursor: pointer; }
.tr .tr-btn:hover { background: #13507a; }
.tr .tr-btn[disabled] { background: #E1D7C4; border-color: #E1D7C4; color: #2B2620 !important; cursor: default; }
.tr .tr-btn.plain { background: #fff; color: #1F1B16 !important; border-color: #CFC2A6; }
.tr .tr-btn.plain:hover { background: #F7F1E3; }
.tr button:focus-visible, .tr a:focus-visible { outline: 3px solid #7fb2da; outline-offset: 2px; }
.tr [hidden] { display: none !important; }

/* index */
.tr-status { margin: 18px 0 30px; background: #fff; border: 1px solid #E1D7C4; border-radius: 12px; padding: 18px 20px; display: grid; grid-template-columns: 1fr auto; gap: 18px; align-items: center; }
.tr-status b { font-size: 18px; }
.tr-status .tr-bar { margin-top: 10px; }
.tr-track { margin-top: 32px; }
.tr-track-head { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; margin-bottom: 12px; }
.tr-track-head p { margin: 2px 0 0; font-size: 15px; }
.tr-count { font-weight: 700; white-space: nowrap; font-size: 15px; }
.tr-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(290px, 1fr)); gap: 12px; }
.tr a.tr-mod { display: flex; flex-direction: column; background: #fff; border: 1px solid #E1D7C4; border-radius: 12px; padding: 16px 18px; color: #1F1B16 !important; text-decoration: none; }
.tr a.tr-mod:hover { border-color: #1b6ca8; }
.tr-mod strong { font-size: 17px; line-height: 1.3; }
.tr-mod span { font-size: 15px; margin: 5px 0 14px; }
.tr-mod em { font-style: normal; font-size: 14px; font-weight: 700; margin-top: auto; }
.tr-mod.is-done em { color: #22652a; }
.tr-guides { margin-top: 44px; }
.tr-guides > p { margin: 2px 0 14px; font-size: 15px; }
.tr-guides-cols { columns: 3 260px; column-gap: 28px; }
.tr-guides-cols section { break-inside: avoid; margin-bottom: 18px; }
.tr-guides-cols h3 { font-size: 15px; font-weight: 800; margin: 0 0 4px; }
.tr-guides-cols a { display: block; font-size: 15px; padding: 3px 0; color: #13507a !important; }

/* module */
.tr-one { max-width: 720px; }
.tr-back { display: inline-block; margin-bottom: 12px; font-size: 15px; }
.tr-pos { display: flex; align-items: center; gap: 14px; margin: 14px 0 18px; font-size: 14px; font-weight: 700; }
.tr-pos .tr-bar { flex: 1; }
.tr-card { background: #fff; border: 1px solid #E1D7C4; border-radius: 14px; padding: 26px 28px; min-height: 300px; }
.tr-card h2 { font-size: 23px; margin-bottom: 14px; }
.tr-card h2:focus { outline: none; }
.tr-card .tr-body { font-size: 17px; }
.tr-card .tr-body li { margin-bottom: 8px; }
.tr-card .tr-body ul, .tr-card .tr-body ol { padding-left: 24px; margin: 0 0 14px; }
.tr-card .tr-body a { color: #13507a !important; font-weight: 600; text-decoration: underline; }
.tr-card .tr-key { background: #FFF9DB; border: 1px solid #E8CF68; border-radius: 9px; padding: 12px 16px; font-weight: 600; }
.tr-hint { font-size: 15px; margin-bottom: 14px; }
.tr .tr-opt { display: flex; align-items: center; gap: 12px; width: 100%; min-height: 52px; text-align: left; background: #fff; border: 1px solid #CFC2A6; border-radius: 10px; padding: 12px 16px; margin-bottom: 10px; font: inherit; color: #1F1B16; cursor: pointer; }
.tr .tr-opt:hover:not([disabled]) { border-color: #1b6ca8; background: #F5F9FC; }
.tr .tr-opt[disabled] { cursor: default; }
.tr .tr-opt.on { background: #E8F0F8; border-color: #1b6ca8; color: #13507a; font-weight: 600; }
.tr .tr-opt.right { background: #E9F4EA; border-color: #2E7D32; color: #1d5523; font-weight: 600; }
.tr .tr-opt.wrong { background: #FBEAE5; border-color: #A5402F; color: #7d2c1e; }
.tr-num { flex: 0 0 28px; height: 28px; border-radius: 50%; border: 1px solid #CFC2A6; display: inline-flex; align-items: center; justify-content: center; font-size: 14px; font-weight: 700; }
.tr-opt.on .tr-num { background: #1b6ca8; border-color: #1b6ca8; color: #fff; }
.tr-row { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 11px 0; border-bottom: 1px solid #ECE3CF; }
.tr-row > div { display: flex; gap: 8px; flex: 0 0 auto; }
.tr-row .tr-opt { width: auto; min-height: 44px; margin: 0; padding: 8px 14px; font-size: 15px; }
.tr-say { border-radius: 10px; padding: 14px 16px; margin-top: 16px; border: 1px solid; }
.tr-say.good { background: #E9F4EA; border-color: #2E7D32; }
.tr-say.bad { background: #FBEAE5; border-color: #A5402F; }
.tr-say p { margin: 2px 0 0; }
.tr-say ol { margin: 6px 0 0; padding-left: 22px; }
.tr-foot { display: flex; justify-content: space-between; gap: 12px; margin-top: 16px; }
.tr-end { text-align: center; }
.tr-end .big { font-size: 46px; font-weight: 800; line-height: 1.1; margin: 8px 0; }
.tr-end-btns { display: flex; gap: 10px; justify-content: center; flex-wrap: wrap; margin-top: 18px; }
.tr-more { margin-top: 26px; font-size: 15px; }
.tr-more a { margin-right: 16px; }

/* team */
.tr-scroll { overflow-x: auto; background: #fff; border: 1px solid #E1D7C4; border-radius: 12px; margin-top: 18px; }
.tr-table { width: 100%; border-collapse: collapse; font-size: 15px; min-width: 860px; }
.tr-table th, .tr-table td { padding: 11px 14px; text-align: left; border-bottom: 1px solid #ECE3CF; vertical-align: top; color: #1F1B16; }
.tr-table th { background: #F7F1E3; font-weight: 700; }
.tr-table td.full { color: #22652a; font-weight: 700; }
.tr-table summary { cursor: pointer; }
.tr-table details div { font-size: 14px; }

@media (max-width: 600px) {
    .tr { padding: 14px 12px 90px; }
    .tr h1 { font-size: 25px; }
    .tr-status { grid-template-columns: 1fr; }
    .tr-card { padding: 20px 18px; }
    .tr-row { flex-direction: column; align-items: stretch; }
    .tr-row > div .tr-opt { flex: 1; justify-content: center; }
    .tr-foot .tr-btn { flex: 1; }
}
@media (prefers-reduced-motion: reduce) { .tr-bar > i { transition: none; } }
</style>
