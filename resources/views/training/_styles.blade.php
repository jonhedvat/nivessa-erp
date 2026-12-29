<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
/* Matches nivessa.com: Poppins, dark brown, yellow highlight, cream, our own store photos. */
.tr { --brown: #3B2E2A; --brown-deep: #2A1F1C; --yellow: #FFEE94; --cream: #FDF5E7; --tan: #E8D5B0; --green: #2D6A4F; --red: #7C3030;
      font-family: Poppins, system-ui, sans-serif; color: var(--brown); font-size: 16px; line-height: 1.55; padding-bottom: 90px; }
.tr *, .tr *::before { box-sizing: border-box; }
.content-wrapper { background: #fff !important; }
body .tr h1, body .tr h2, body .tr h3, body .tr p, body .tr li, body .tr button, body .tr td, body .tr th { font-family: Poppins, system-ui, sans-serif !important; letter-spacing: normal; }
body .tr h1 { font-size: 30px; font-weight: 700; color: var(--brown); margin: 0 0 4px; line-height: 1.2; }
body .tr h2 { font-size: 26px; font-weight: 700; color: var(--brown); margin: 0; line-height: 1.3; }
.tr p { margin: 0 0 12px; }
.tr-in { max-width: 1120px; margin: 0 auto; padding: 0 24px; }
.tr a.tr-link { color: var(--brown) !important; font-weight: 600; text-decoration: underline; text-decoration-color: #D59052; text-decoration-thickness: 2px; text-underline-offset: 3px; }
.tr-bar { height: 10px; background: var(--tan); border-radius: 6px; overflow: hidden; }
.tr-bar > i { display: block; height: 100%; background: var(--brown); border-radius: 6px; transition: width .25s ease; }
.tr .tr-btn { display: inline-flex; align-items: center; justify-content: center; min-height: 50px; padding: 11px 28px; border-radius: 999px; border: 2px solid var(--brown); background: var(--brown); color: #fff !important; font-size: 16px; font-weight: 600; text-align: center; text-decoration: none; cursor: pointer; }
.tr .tr-btn:hover { background: var(--brown-deep); }
.tr .tr-btn[disabled] { background: var(--cream); border-color: var(--tan); color: var(--brown) !important; cursor: default; }
.tr .tr-btn.plain { background: #fff; color: var(--brown) !important; }
.tr .tr-btn.plain:hover { background: var(--cream); }
.tr button:focus-visible, .tr a:focus-visible { outline: 3px solid #D59052; outline-offset: 2px; }
.tr [hidden] { display: none !important; }
.tr .tr-mark { background: var(--yellow); border-radius: 4px; padding: 1px 9px; -webkit-box-decoration-break: clone; box-decoration-break: clone; }

/* index */
.tr-hero { background: var(--brown-deep) center 45% / cover no-repeat; }
.tr-hero > div { background: linear-gradient(90deg, rgba(30,21,18,.88) 0%, rgba(30,21,18,.66) 50%, rgba(30,21,18,.25) 100%); }
.tr-hero .tr-in { padding-top: 56px; padding-bottom: 60px; }
.tr-hero img { display: block; width: 176px; height: auto; margin-bottom: 26px; }
body .tr .tr-hero h1 { font-size: 46px; color: #fff; max-width: 13em; line-height: 1.12; margin-bottom: 14px; }
body .tr .tr-hero p { color: #fff; font-size: 17px; max-width: 34em; margin-bottom: 28px; }
.tr-hero-btns { display: flex; gap: 12px; flex-wrap: wrap; }
.tr .tr-hero .tr-btn { background: #fff; color: var(--brown) !important; border-color: #fff; }
.tr .tr-hero .tr-btn:hover { background: var(--yellow); border-color: var(--yellow); }
.tr .tr-hero .tr-btn.plain { background: rgba(30,21,18,.55); color: #fff !important; }
.tr .tr-hero .tr-btn.plain:hover { background: rgba(30,21,18,.9); border-color: #fff; }
.tr-strip { background: var(--yellow); }
.tr-strip .tr-in { display: flex; align-items: center; gap: 22px; padding-top: 14px; padding-bottom: 14px; font-weight: 700; }
.tr-strip .tr-bar { flex: 1; background: #fff; }
.tr-track { padding: 52px 0; }
.tr-track:nth-of-type(even) { background: var(--cream); }
.tr-track > .tr-in { display: grid; grid-template-columns: 300px 1fr; gap: 36px; align-items: start; }
.tr-photo { width: 100%; height: 210px; object-fit: cover; border-radius: 16px; display: block; margin-bottom: 18px; }
.tr-side p { margin: 8px 0 6px; }
.tr-count { font-weight: 700; }
.tr-list { border-top: 2px solid var(--brown); }
body .tr h3.tr-part { display: flex; justify-content: space-between; align-items: baseline; gap: 20px; margin: 0; padding: 12px 14px; background: #DCEBFF; color: var(--brown); font-size: 18px; font-weight: 700; line-height: 1.4; }
.tr-part span { font-size: 14px; font-weight: 600; }
.tr a.tr-mod { display: grid; grid-template-columns: 1fr auto; gap: 4px 20px; align-items: center; padding: 20px 14px; border-bottom: 1px solid var(--tan); color: var(--brown) !important; text-decoration: none; }
.tr a.tr-mod:hover { background: var(--yellow); }
.tr-mod strong { font-size: 19px; font-weight: 600; line-height: 1.3; }
.tr-mod span { grid-column: 1; font-size: 15px; }
.tr-mod em { grid-column: 2; grid-row: 1 / span 2; font-style: normal; font-size: 14px; font-weight: 600; text-align: right; white-space: nowrap; }
.tr-mod.is-done em { color: var(--green); }
.tr-guides { background: var(--brown); color: #fff; padding: 52px 0 58px; margin-bottom: -90px; }
body .tr .tr-guides h2 { color: #fff; }
.tr-guides p { margin: 8px 0 28px; }
.tr .tr-guides a.tr-link { color: #fff !important; }
.tr-guides-cols { columns: 3 260px; column-gap: 36px; }
.tr-guides-cols section { break-inside: avoid; margin-bottom: 24px; }
body .tr .tr-guides-cols h3 { font-size: 16px; font-weight: 600; color: var(--yellow); margin: 0 0 4px; }
.tr .tr-guides-cols a { display: block; font-size: 15px; padding: 4px 0; color: #fff !important; }
.tr .tr-guides-cols a:hover { text-decoration: underline; }

/* module */
.tr-top { color: #fff; background: var(--brown); padding: 24px 0 28px; }
body .tr .tr-top h1 { color: #fff; font-size: 32px; }
.tr .tr-top a.tr-link { color: #fff !important; }
.tr-top .tr-in, .tr-one { max-width: 800px; }
.tr-one { padding-top: 28px; }
.tr-back { display: inline-block; margin-bottom: 14px; font-size: 15px; }
.tr-pos { display: flex; align-items: center; gap: 14px; margin-top: 16px; font-size: 15px; font-weight: 600; }
.tr-pos .tr-bar { flex: 1; background: #5b4a44; }
.tr-pos .tr-bar > i { background: var(--yellow); }
.tr-card { background: var(--cream); border-radius: 18px; padding: 32px 34px; min-height: 320px; }
body .tr .tr-card h2 { font-size: 25px; margin-bottom: 16px; }
.tr-card h2:focus { outline: none; }
.tr-card .tr-body, .tr-card .tr-body p { font-size: 17px; }
.tr-card .tr-body li { margin-bottom: 9px; }
.tr-card .tr-body ul, .tr-card .tr-body ol { padding-left: 24px; margin: 0 0 14px; }
.tr-card .tr-body li::marker { font-weight: 700; }
.tr-card .tr-body a { color: var(--brown) !important; font-weight: 600; text-decoration: underline; text-decoration-color: #D59052; text-decoration-thickness: 2px; text-underline-offset: 3px; }
.tr-card .tr-body .tr-key { background: var(--yellow); border-radius: 10px; padding: 15px 18px; font-size: 18px; font-weight: 600; }
.tr-card .tr-body ul.tr-never { list-style: none; padding-left: 0; }
.tr-card .tr-body small { display: block; font-size: 14px; line-height: 1.5; margin-top: 3px; }
.tr-shot { display: block; width: 100%; max-width: 640px; height: auto; margin: 6px auto 18px; border: 1px solid var(--tan); border-radius: 12px; background: #fff; }
.tr-card .tr-body ol.tr-pics { list-style: none; counter-reset: pic; padding: 0; display: grid; grid-template-columns: 1fr 1fr; gap: 18px; margin: 0 0 20px; }
.tr-card .tr-body .tr-pics li { counter-increment: pic; margin: 0; }
.tr-pics img { display: block; width: 100%; height: auto; border-radius: 12px; }
.tr-card .tr-body .tr-pics p { margin: 10px 0 0; }
.tr-pics p::before { content: counter(pic) ". "; font-weight: 700; }
@media (max-width: 600px) { .tr-card .tr-body ol.tr-pics { grid-template-columns: 1fr; } }
.tr-never li { position: relative; padding-left: 34px; }
.tr-never li::before { content: "\274C"; position: absolute; left: 0; font-size: 16px; }
.tr-dos { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin: 22px 0 4px; }
.tr-card .tr-body .tr-dos p { margin: 0; padding: 16px 18px; border-radius: 10px; background: #fff; border: 2px solid #2D6A4F; font-weight: 600; }
.tr-card .tr-body .tr-dos p.no { border-color: #A32020; }
.tr-dos strong { display: block; margin-bottom: 4px; font-size: 20px; color: #2D6A4F; }
.tr-dos .no strong { color: #A32020; }
@media (max-width: 600px) { .tr-dos { grid-template-columns: 1fr; } }
@media (max-width: 600px) { .tr-opt .tr-was { display: block; margin: 2px 0 0; } }
.tr-meme { display: grid; grid-template-columns: 1fr 1fr; max-width: 520px; margin: 22px auto 4px; border: 3px solid #161616; background: #fff; }
.tr-meme img { display: block; width: 100%; height: auto; }
.tr-card .tr-body .tr-meme p { display: flex; align-items: center; justify-content: center; margin: 0; padding: 14px; text-align: center; font-size: 23px; font-weight: 700; line-height: 1.25; }
.tr-meme img:nth-of-type(2), .tr-meme p:nth-of-type(2) { border-top: 3px solid #161616; }
@media (max-width: 600px) { .tr-card .tr-body .tr-meme p { font-size: 17px; padding: 10px; } }
.tr .tr-top .tr-rule { color: #fff; font-size: 15px; margin: 12px 0 0; }
.tr-ships { display: flex; align-items: center; gap: 7px; margin: 0; font-weight: 600; white-space: nowrap; }
.tr-ships input { margin: 0; width: 17px; height: 17px; }
.tr-say a.tr-link { color: inherit !important; }
.tr-after { margin-top: 18px; }
.tr-hint { font-size: 15px; margin-bottom: 14px; }
.tr .tr-opt { display: flex; align-items: center; gap: 12px; width: 100%; min-height: 56px; text-align: left; background: #fff; border: 2px solid var(--tan); border-radius: 12px; padding: 13px 18px; margin-bottom: 10px; font-size: 16px; font-weight: 500; line-height: 1.45; color: var(--brown); cursor: pointer; }
.tr .tr-opt:hover:not([disabled]) { border-color: var(--brown); }
.tr .tr-opt[disabled] { cursor: default; }
.tr .tr-opt.on { background: var(--yellow); border-color: var(--brown); font-weight: 600; }
.tr .tr-opt.right { background: #E6F2EA; border-color: var(--green); color: #1d4a36; font-weight: 600; }
.tr .tr-opt.wrong { background: #F8E9E6; border-color: var(--red); color: var(--red); }
.tr-num { flex: 0 0 30px; height: 30px; border-radius: 50%; border: 2px solid var(--tan); display: inline-flex; align-items: center; justify-content: center; font-size: 14px; font-weight: 700; }
.tr-was { margin-left: auto; flex: none; font-size: 14px; font-weight: 600; }
.tr .tr-opt.right .tr-num, .tr .tr-opt.wrong .tr-num { background: #fff; border-color: currentColor; }
.tr-opt.on .tr-num { background: #fff; border-color: var(--brown); }
.tr-row { display: flex; align-items: center; justify-content: space-between; gap: 14px; padding: 12px 0; border-bottom: 1px solid var(--tan); }
.tr-row > div { display: flex; gap: 8px; flex: 0 0 auto; }
.tr-row .tr-opt { width: auto; min-height: 46px; margin: 0; padding: 8px 16px; font-size: 15px; justify-content: center; }
.tr-say { border-radius: 12px; padding: 16px 18px; margin-top: 18px; color: #fff; }
.tr-say.good { background: var(--green); }
.tr-say.bad { background: var(--red); }
body .tr .tr-say p, body .tr .tr-say li { color: #fff; margin: 2px 0 0; }
.tr-say ol { margin: 6px 0; padding-left: 22px; }
.tr-foot { display: flex; justify-content: space-between; gap: 12px; margin-top: 20px; }
.tr-foot .tr-btn { min-width: 130px; }
.tr-end { text-align: center; }
.tr-end img { width: 168px; height: 168px; margin-bottom: 14px; animation: tr-spin 5s linear infinite; }
@keyframes tr-spin { to { transform: rotate(360deg); } }
.tr-end .big { display: inline-block; font-size: 44px; font-weight: 800; line-height: 1.2; margin: 2px 0 12px; }
.tr-end-btns { display: flex; gap: 10px; justify-content: center; flex-wrap: wrap; margin-top: 18px; }
.tr-more { margin-top: 30px; font-size: 15px; }
.tr-more a { display: inline-block; margin: 6px 20px 0 0; }

/* team */
.tr-scroll { overflow-x: auto; margin-top: 4px; }
.tr-table { width: 100%; border-collapse: collapse; font-size: 15px; min-width: 900px; }
.tr-table th, .tr-table td { padding: 13px 14px; text-align: left; border-bottom: 1px solid var(--tan); vertical-align: top; color: var(--brown); }
.tr-table th { background: var(--yellow); font-weight: 700; border-bottom: 0; }
.tr-table tbody tr:nth-child(even) { background: var(--cream); }
.tr-table td.full { color: var(--green); font-weight: 700; }
.tr-table summary { cursor: pointer; }
.tr-table details div { font-size: 14px; }

@media (max-width: 860px) {
    .tr-track > .tr-in { grid-template-columns: 1fr; gap: 22px; }
}
@media (max-width: 600px) {
    .tr-in { padding: 0 16px; }
    .tr-hero .tr-in { padding-top: 34px; padding-bottom: 38px; }
    body .tr .tr-hero h1 { font-size: 34px; }
    .tr-hero img { width: 140px; margin-bottom: 18px; }
    .tr-track { padding: 36px 0; }
    .tr a.tr-mod { grid-template-columns: 1fr; padding: 16px 6px; }
    .tr-mod em { grid-column: 1; grid-row: auto; text-align: left; margin-top: 4px; white-space: normal; }
    .tr-one { padding-top: 16px; }
    .tr-card { padding: 22px 18px; }
    .tr-row { flex-direction: column; align-items: stretch; }
    .tr-row > div .tr-opt { flex: 1; }
    .tr-foot .tr-btn { flex: 1; min-width: 0; }
}
@media (prefers-reduced-motion: reduce) { .tr-bar > i { transition: none; } .tr-end img { animation: none; } }
</style>
