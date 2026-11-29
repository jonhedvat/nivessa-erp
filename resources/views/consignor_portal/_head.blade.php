<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<style>
  :root { --ink:#1f1b16; --muted:#6b6253; --line:#e6dfd2; --bg:#f7f3ea; --card:#fff; --accent:#1f1b16; --green:#2b6a2b; }
  * { box-sizing: border-box; }
  body { margin:0; background:var(--bg); color:var(--ink); font:15px/1.45 system-ui,-apple-system,"Segoe UI",sans-serif; }
  .wrap { max-width: 760px; margin: 0 auto; padding: 22px 16px 60px; }
  .brand { font-weight: 800; letter-spacing: .02em; font-size: 14px; color: var(--muted); text-transform: uppercase; }
  h1 { font-size: 24px; margin: 4px 0 4px; }
  .sub { color: var(--muted); margin: 0 0 18px; }
  .card { background: var(--card); border: 1px solid var(--line); border-radius: 14px; padding: 16px 18px; margin-bottom: 16px; }
  .stats { display: grid; grid-template-columns: repeat(2, 1fr); gap: 12px; }
  @media (min-width: 600px) { .stats { grid-template-columns: repeat(4, 1fr); } }
  .stat .k { font-size: 12px; color: var(--muted); font-weight: 600; text-transform: uppercase; letter-spacing: .04em; }
  .stat .v { font-size: 24px; font-weight: 800; }
  .owed .v { color: var(--green); font-size: 30px; }
  table { width: 100%; border-collapse: collapse; }
  th { text-align: left; font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: var(--muted); padding: 6px 6px; border-bottom: 1px solid var(--line); }
  td { padding: 9px 6px; border-bottom: 1px solid var(--line); vertical-align: top; }
  td.num, th.num { text-align: right; white-space: nowrap; }
  h2 { font-size: 17px; margin: 0 0 10px; }
  .muted { color: var(--muted); font-size: 13px; }
  .pill { display:inline-block; font-size:12px; font-weight:700; padding:1px 8px; border-radius:999px; background:#e7f3e8; color:var(--green); }
  .pill.left { background:#f0ece3; color:var(--muted); }
  input { width:100%; padding:11px 12px; border:1px solid #cfc6b6; border-radius:10px; font-size:16px; margin:4px 0 12px; }
  button, .btn { background: var(--accent); color:#fff; border:0; border-radius:10px; padding:11px 18px; font-weight:700; font-size:15px; cursor:pointer; }
  .link { background:none; color:var(--muted); padding:0; font-weight:600; font-size:14px; text-decoration:underline; }
  .err { background:#fbe9e9; border:1px solid #efc4c4; color:#9a2c2c; border-radius:10px; padding:10px 12px; margin-bottom:12px; }
  .top { display:flex; justify-content:space-between; align-items:flex-start; gap:12px; }
</style>
