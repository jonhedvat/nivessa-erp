<style>
.sc { max-width: 1000px; margin: 12px auto 48px; padding: 0 16px; color: #1F1B16; font-size: 15px; }
.sc *, .sc *::before, .sc *::after { box-sizing: border-box; }
.sc h1 { font-size: 26px; font-weight: 700; margin: 12px 0 4px; }
.sc h2 { font-size: 18px; font-weight: 700; margin: 0 0 4px; }
.sc .lead { font-size: 15px; color: #5A5045; margin: 0 0 16px; }
.sc .dim { color: #6B6054; font-size: 14px; }
.sc .card { background: #fff; border: 1px solid #ECE3CF; border-radius: 10px; padding: 16px; margin-bottom: 14px; }
.sc .card.is-new { border: 2px solid #C62828; }
.sc .bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 14px; }
.sc .line { display: flex; flex-wrap: wrap; gap: 8px 14px; align-items: center; justify-content: space-between; padding: 12px 0; border-top: 1px solid #F0E9DA; }
.sc .line > div:first-child { flex: 1 1 260px; min-width: 0; }
.sc .btn2 { display: inline-block; min-height: 40px; padding: 9px 16px; border-radius: 8px; border: 1px solid #CDBF9C; background: #fff; color: #1F1B16; font-weight: 600; font-size: 14px; cursor: pointer; }
.sc .btn2.on, .sc .btn2.go { background: #1F1B16; border-color: #1F1B16; color: #fff; }
.sc a.btn2 { color: #1F1B16 !important; text-decoration: none; }
.sc a.btn2.on, .sc a.btn2.go { color: #fff !important; }
.sc .btn2:disabled { opacity: .55; }
.sc .linkbtn { background: none; border: 0; padding: 4px 0; color: #1F5FA8; text-decoration: underline; font-size: 14px; cursor: pointer; }
.sc .tag { display: inline-block; padding: 2px 9px; border-radius: 6px; font-size: 13px; font-weight: 600; background: #F0E9DA; color: #4A4136; }
.sc .tag.due { background: #FFE9A8; color: #5A4410; }
.sc .tag.ok { background: #DDF0DE; color: #1E5E22; }
.sc .tag.bad, .sc .tag.new { background: #C62828; color: #fff; }
.sc .need { background: #FFF9DB; border-radius: 8px; padding: 10px 12px; margin: 10px 0; white-space: pre-line; overflow-wrap: anywhere; }
.sc .q { padding: 14px 0; border-top: 1px solid #F0E9DA; }
.sc .q-h { display: flex; flex-wrap: wrap; gap: 2px 8px; align-items: baseline; margin-bottom: 8px; font-weight: 600; }
.sc .q-h .dim { font-weight: 400; }
.sc .pick { display: grid; grid-template-columns: repeat(10, minmax(0, 1fr)); gap: 6px; max-width: 620px; }
.sc .pick.words { grid-template-columns: repeat(auto-fit, minmax(110px, 1fr)); max-width: 420px; }
.sc .pick label { position: relative; margin: 0; cursor: pointer; }
.sc .pick input { position: absolute; opacity: 0; width: 100%; height: 100%; margin: 0; cursor: pointer; }
.sc .pick span { display: block; text-align: center; padding: 10px 2px; min-height: 42px; border: 1px solid #CDBF9C; border-radius: 8px; font-weight: 600; background: #fff; }
.sc .pick input:checked + span { background: #1F1B16; border-color: #1F1B16; color: #fff; }
.sc .pick input:focus-visible + span { outline: 3px solid #1F5FA8; outline-offset: 1px; }
.sc textarea, .sc input[type=text] { width: 100%; border: 1px solid #CDBF9C; border-radius: 8px; padding: 9px 11px; font: inherit; font-size: 16px; margin-top: 8px; background: #fff; }
.sc .msg { margin-top: 10px; font-weight: 600; }
.sc .msg.err { color: #B3261E; }
.sc .msg.ok { color: #1E5E22; }
.sc .grades { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 10px 20px; margin-top: 12px; }
.sc .grades > div { border-top: 1px solid #F0E9DA; padding-top: 8px; }
.sc .grades strong { float: right; }
.sc .note { clear: both; color: #4A4136; font-size: 14px; white-space: pre-line; overflow-wrap: anywhere; }
.sc .comment { margin-top: 12px; white-space: pre-line; overflow-wrap: anywhere; }
.sc .low { color: #B3261E; }
.sc details > summary { cursor: pointer; padding: 6px 0; font-weight: 600; }
@media (max-width: 600px) { .sc .pick:not(.words) { grid-template-columns: repeat(5, minmax(0, 1fr)); } }
</style>
