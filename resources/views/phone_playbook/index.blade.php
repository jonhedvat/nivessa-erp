@extends('layouts.app')
@section('title', 'Phone Playbook')

@section('content')
{{-- Cream / pastel-yellow look to match /pos/create. Scoped under .pp-shell. --}}
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter+Tight:wght@400;500;600;700;800&display=swap" media="print" onload="this.media='all'">
<noscript>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter+Tight:wght@400;500;600;700;800&display=swap">
</noscript>

<style>
.pp-shell {
    --d-bg: #FAF6EE;
    --d-surface: #FFFFFF;
    --d-surface-2: #F7F1E3;
    --d-ink: #1F1B16;
    --d-ink-2: #5A5045;
    --d-ink-3: #8E8273;
    --d-line: #ECE3CF;
    --d-line-2: #DFD2B3;
    --d-accent: #FFF2B3;
    --d-accent-deep: #E8CF68;
    --d-accent-soft: #FFF9DB;
    --d-accent-text: #5A4410;
    --d-high: #B5502E;
    --d-high-bg: #FBEBDF;
    --d-high-line: #ECCDB6;
    --d-good: #2E7D32;
    --d-good-bg: #EAF3EA;
    --d-good-line: #C4DEC6;
    --d-bad: #A5402F;
    --d-bad-bg: #FBEAE5;
    --d-bad-line: #E6C7BF;
    --d-calm: #3F6D8C;
    --d-calm-bg: #EAF0F4;
    --d-calm-line: #CBDCE6;
    --d-radius: 12px;
    --d-radius-sm: 10px;

    font-family: "Inter Tight", system-ui, sans-serif;
    color: var(--d-ink);
    -webkit-font-smoothing: antialiased;
    background: var(--d-bg);
    max-width: 860px;
    margin: 12px auto 56px;
    padding: 0 16px;
}
.pp-shell *, .pp-shell *::before, .pp-shell *::after { box-sizing: border-box; }

/* header */
.pp-shell .pp-header { margin: 12px 4px 18px; padding-bottom: 14px; border-bottom: 2px solid var(--d-ink); }
.pp-shell .pp-eyebrow { font-size: 12px; font-weight: 800; text-transform: uppercase; letter-spacing: .12em; color: var(--d-accent-text); margin: 0 0 6px; }
.pp-shell .pp-header h1 { font-size: 30px; font-weight: 800; letter-spacing: -.015em; margin: 0; line-height: 1.12; }
.pp-shell .pp-header p { font-size: 15px; color: var(--d-ink-2); margin: 8px 0 0; line-height: 1.5; max-width: 66ch; }
.pp-shell .pp-header .who { font-size: 13px; color: var(--d-ink-3); margin-top: 8px; }

/* section */
.pp-shell section { margin-top: 30px; scroll-margin-top: 14px; }
.pp-shell .sec-head { display: flex; align-items: center; gap: 12px; margin-bottom: 10px; flex-wrap: wrap; }
.pp-shell .sec-num { font-size: 15px; font-weight: 800; color: var(--d-accent-text); background: var(--d-accent); border: 1px solid var(--d-accent-deep); border-radius: 999px; width: 28px; height: 28px; display: inline-flex; align-items: center; justify-content: center; flex: 0 0 auto; }
.pp-shell .sec-head h2 { font-size: 22px; font-weight: 800; letter-spacing: -.01em; margin: 0; line-height: 1.2; }
.pp-shell .lede { font-size: 14.5px; color: var(--d-ink-2); margin: 0 0 14px; line-height: 1.5; max-width: 66ch; }
.pp-shell h3 { font-size: 12.5px; font-weight: 800; text-transform: uppercase; letter-spacing: .05em; color: var(--d-ink-3); margin: 20px 0 9px; }

/* priority badge */
.pp-shell .prio { display: inline-block; font-size: 10.5px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; padding: 3px 9px; border-radius: 999px; }
.pp-shell .prio.high { background: var(--d-high-bg); color: var(--d-high); border: 1px solid var(--d-high-line); }
.pp-shell .prio.low { background: var(--d-surface-2); color: var(--d-ink-3); border: 1px solid var(--d-line-2); }

/* card */
.pp-shell .card { background: var(--d-surface); border: 1px solid var(--d-line); border-radius: var(--d-radius); box-shadow: 0 1px 2px rgba(31,27,22,.06); padding: 16px 20px; }
.pp-shell .card[id] { scroll-margin-top: 14px; }
.pp-shell .card p { margin: 0; font-size: 14.5px; line-height: 1.55; }

/* numbered flow */
.pp-shell .flow { list-style: none; padding: 0; margin: 0; counter-reset: step; }
.pp-shell .flow > li { position: relative; padding: 13px 18px 13px 52px; background: var(--d-surface); border: 1px solid var(--d-line); border-radius: var(--d-radius-sm); box-shadow: 0 1px 2px rgba(31,27,22,.05); counter-increment: step; }
.pp-shell .flow > li + li { margin-top: 9px; }
.pp-shell .flow > li::before { content: counter(step); position: absolute; left: 13px; top: 13px; width: 27px; height: 27px; border-radius: 999px; background: var(--d-accent); border: 1px solid var(--d-accent-deep); color: var(--d-accent-text); font-weight: 800; font-size: 14px; display: flex; align-items: center; justify-content: center; }
.pp-shell .flow strong { display: block; font-size: 15px; margin-bottom: 1px; }
.pp-shell .flow .sub { color: var(--d-ink-2); font-size: 13.5px; line-height: 1.45; }

/* router / tree */
.pp-shell .pp-tree { background: var(--d-surface); border: 1px solid var(--d-line-2); border-radius: var(--d-radius); box-shadow: 0 1px 2px rgba(31,27,22,.06); padding: 18px 20px; margin: 0 0 6px; }
.pp-shell .pp-tree .tree-head h2 { font-size: 19px; font-weight: 800; margin: 0; letter-spacing: -.01em; }
.pp-shell .pp-tree .tree-head p { font-size: 13.5px; color: var(--d-ink-2); margin: 4px 0 14px; }
.pp-shell .tree-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
@media (max-width: 560px) { .pp-shell .tree-grid { grid-template-columns: 1fr; } }
.pp-shell .branch-card { display: flex; flex-direction: column; gap: 5px; padding: 12px 15px; border-radius: var(--d-radius-sm); border: 1px solid var(--d-line); text-decoration: none; color: var(--d-ink); transition: transform .1s ease, box-shadow .1s ease; }
.pp-shell .branch-card:hover { transform: translateY(-1px); box-shadow: 0 3px 10px rgba(31,27,22,.09); }
.pp-shell .branch-card.high { background: var(--d-accent-soft); border-color: var(--d-accent-deep); }
.pp-shell .branch-card.low { background: #FBF9F3; }
.pp-shell .branch-card .bc-q { font-weight: 700; font-size: 14.5px; line-height: 1.3; }
.pp-shell .branch-card .bc-go { font-size: 12px; font-weight: 800; color: var(--d-accent-text); text-transform: uppercase; letter-spacing: .03em; }
.pp-shell .branch-card.low .bc-go { color: var(--d-ink-3); }
.pp-shell .prio-legend { display: flex; flex-wrap: wrap; gap: 8px 20px; margin-top: 14px; font-size: 13px; color: var(--d-ink-2); }
.pp-shell .prio-legend span { display: inline-flex; align-items: center; gap: 8px; }
.pp-shell .tree-foot { font-size: 13.5px; color: var(--d-ink-2); margin: 14px 0 0; line-height: 1.5; }

/* script / say */
.pp-shell .script { border-left: 3px solid var(--d-accent-deep); background: var(--d-surface); border-radius: 0 var(--d-radius-sm) var(--d-radius-sm) 0; padding: 12px 18px; margin: 12px 0; box-shadow: 0 1px 2px rgba(31,27,22,.04); }
.pp-shell .script .label { display: inline-flex; align-items: center; gap: 7px; font-size: 11px; letter-spacing: .06em; text-transform: uppercase; color: var(--d-ink-3); font-weight: 800; margin-bottom: 4px; }
.pp-shell .script p { margin: 4px 0; font-size: 15.5px; line-height: 1.45; }
.pp-shell .say::before { content: "\201C"; color: var(--d-accent-text); }
.pp-shell .say::after { content: "\201D"; color: var(--d-accent-text); }
.pp-shell .chan { font-size: 10px; font-weight: 800; letter-spacing: .05em; padding: 2px 7px; border-radius: 999px; }
.pp-shell .chan.call { background: var(--d-accent); color: var(--d-accent-text); border: 1px solid var(--d-accent-deep); }
.pp-shell .chan.text { background: var(--d-calm-bg); color: var(--d-calm); border: 1px solid var(--d-calm-line); }

/* quick-answer Q/A */
.pp-shell .qa { margin: 12px 0; }
.pp-shell .qa + .qa { margin-top: 14px; padding-top: 14px; border-top: 1px solid var(--d-line); }
.pp-shell .qa .q { font-weight: 700; font-size: 14.5px; margin: 0 0 5px; }
.pp-shell .qa .say { display: block; font-size: 15.5px; line-height: 1.5; color: var(--d-ink); }
.pp-shell .qa .note { font-size: 12.5px; color: var(--d-ink-3); margin: 5px 0 0; }

/* hours + address rows */
.pp-shell .facts { display: flex; flex-direction: column; gap: 8px; margin: 0 0 12px; }
.pp-shell .facts .frow { background: var(--d-surface-2); border: 1px solid var(--d-line); border-radius: var(--d-radius-sm); padding: 9px 14px; }
.pp-shell .facts .store { font-weight: 800; font-size: 14px; margin-right: 8px; }
.pp-shell .facts .val { font-size: 14px; color: var(--d-ink-2); line-height: 1.5; }

/* branch (if / then) */
.pp-shell .branch { display: grid; gap: 9px; margin-top: 12px; }
.pp-shell .branch .brow { display: grid; grid-template-columns: 0.9fr auto 1.6fr; align-items: center; gap: 14px; background: var(--d-surface); border: 1px solid var(--d-line); border-left: 4px solid var(--d-accent-deep); border-radius: var(--d-radius-sm); padding: 11px 16px; }
.pp-shell .branch .cond { font-weight: 700; font-size: 14px; }
.pp-shell .branch .arrow { color: var(--d-accent-text); font-weight: 800; font-size: 18px; }
.pp-shell .branch .act { color: var(--d-ink-2); font-size: 14px; }
@media (max-width: 560px) { .pp-shell .branch .brow { grid-template-columns: 1fr; gap: 3px; } .pp-shell .branch .arrow { display: none; } .pp-shell .branch .act::before { content: "\2192  "; color: var(--d-accent-text); font-weight: 800; } }

/* word swap */
.pp-shell .word-swap { display: grid; grid-template-columns: 1fr 1fr; border: 1px solid var(--d-line); border-radius: var(--d-radius); overflow: hidden; box-shadow: 0 1px 2px rgba(31,27,22,.05); }
.pp-shell .word-swap .h { padding: 9px 14px; font-size: 11px; letter-spacing: .06em; text-transform: uppercase; font-weight: 800; border-bottom: 1px solid var(--d-line); }
.pp-shell .word-swap .h.no { background: var(--d-bad-bg); color: var(--d-bad); }
.pp-shell .word-swap .h.yes { background: var(--d-good-bg); color: var(--d-good); }
.pp-shell .word-swap .cell { padding: 10px 14px; font-size: 14px; border-bottom: 1px solid var(--d-line); }
.pp-shell .word-swap .cell.no { color: var(--d-ink-2); }
.pp-shell .word-swap .cell.no s { color: var(--d-ink-3); text-decoration-color: var(--d-bad); }
.pp-shell .word-swap .cell:nth-last-child(-n+2) { border-bottom: none; }

/* callout */
.pp-shell .callout { background: var(--d-accent-soft); border: 1px solid var(--d-accent-deep); border-radius: var(--d-radius-sm); padding: 13px 18px; margin: 14px 0 0; font-size: 14px; color: var(--d-ink-2); line-height: 1.5; }
.pp-shell .callout strong { color: var(--d-accent-text); }

/* do / dont */
.pp-shell .dd { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
@media (max-width: 620px) { .pp-shell .dd { grid-template-columns: 1fr; } }
.pp-shell .dd .col { border-radius: var(--d-radius); padding: 16px 20px; border: 1px solid var(--d-line); }
.pp-shell .dd .do { background: var(--d-good-bg); border-color: var(--d-good-line); }
.pp-shell .dd .dont { background: var(--d-bad-bg); border-color: var(--d-bad-line); }
.pp-shell .dd h4 { margin: 0 0 10px; font-size: 12.5px; letter-spacing: .06em; text-transform: uppercase; font-weight: 800; }
.pp-shell .dd .do h4 { color: var(--d-good); }
.pp-shell .dd .dont h4 { color: var(--d-bad); }
.pp-shell .dd ul { margin: 0; padding-left: 18px; }
.pp-shell .dd li { margin: 6px 0; font-size: 14px; }

.pp-shell a { color: var(--d-accent-text); }
.pp-shell .say a, .pp-shell .note a, .pp-shell .lede a, .pp-shell .facts a, .pp-shell .flow a, .pp-shell .dd a, .pp-shell .pp-foot a { color: var(--d-high); font-weight: 700; text-decoration: underline; text-decoration-color: var(--d-high-line); text-underline-offset: 2px; }
.pp-shell .say a:hover, .pp-shell .note a:hover, .pp-shell .lede a:hover, .pp-shell .facts a:hover, .pp-shell .flow a:hover, .pp-shell .dd a:hover, .pp-shell .pp-foot a:hover { text-decoration-color: var(--d-high); }
.pp-shell .branch-card { text-decoration: none; }
.pp-shell .pp-foot { margin-top: 36px; padding-top: 16px; border-top: 1px solid var(--d-line); font-size: 12.5px; color: var(--d-ink-3); }
/* finder: search + situation list + collapsible cards (12/01/26) */
.pp-shell .pp-find { position: sticky; top: 0; z-index: 5; background: var(--d-bg); padding: 10px 0 10px; margin: 0 0 8px; border-bottom: 1px solid var(--d-line); }
.pp-shell .pp-find input { width: 100%; font: inherit; font-size: 16px; padding: 11px 14px; border: 1px solid var(--d-line-2); border-radius: var(--d-radius-sm); background: var(--d-surface); }
.pp-shell .pp-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 10px; max-height: 128px; overflow-y: auto; }
.pp-shell .pp-chip { font: inherit; font-size: 13px; font-weight: 600; padding: 5px 11px; border-radius: 999px; border: 1px solid var(--d-line-2); background: var(--d-surface); color: var(--d-ink); cursor: pointer; }
.pp-shell .pp-chip.high { background: var(--d-accent-soft); border-color: var(--d-accent-deep); }
.pp-shell .pp-chip.on { background: #DCEBFF; border-color: #8DB6EA; }
.pp-shell .card.pp-fold > h3 { cursor: pointer; margin: 0 !important; color: var(--d-ink); font-size: 15px; text-transform: none; letter-spacing: 0; display: flex; justify-content: space-between; align-items: center; gap: 10px; }
.pp-shell .card.pp-fold > h3::after { content: "+"; font-size: 20px; font-weight: 700; color: var(--d-accent-text); }
.pp-shell .card.pp-fold.open > h3::after { content: "\2212"; }
.pp-shell .card.pp-fold:not(.open) > :not(h3) { display: none; }
.pp-shell .card.pp-fold.open > h3 { margin-bottom: 10px !important; }
.pp-shell .pp-copy { font: inherit; font-size: 12px; font-weight: 700; margin-top: 6px; padding: 4px 10px; border-radius: 999px; border: 1px solid var(--d-line-2); background: var(--d-surface-2); color: var(--d-ink); cursor: pointer; }
.pp-shell .pp-none { display: none; font-size: 14px; color: var(--d-ink-2); padding: 8px 2px; }
</style>

@php
    // Oct 2026 hours. Index 0 = Sunday. Shown as today's hours only (Sarah 10/12).
    $ppHours = [
        'hollywood' => ['9am–11pm', '10am–11pm', '10am–11pm', '10am–11pm', '10am–11pm', '10am–1am', '10am–1am'],
        'pico'      => ['10am–8pm', '11am–7pm', '11am–7pm', '11am–6pm', '11am–8pm', '11am–8pm', '10am–8pm'],
    ];
    $ppNow = \Carbon\Carbon::now('America/Los_Angeles');
    $ppDow = $ppNow->dayOfWeek;
    $ppHw = $ppHours['hollywood'][$ppDow];
    $ppPico = $ppHours['pico'][$ppDow];
    $ppHwClose = explode('–', $ppHw)[1];
    $ppPicoClose = explode('–', $ppPico)[1];
    $ppDay = $ppNow->format('l');
@endphp
<div class="pp-shell">

    <header class="pp-header">
        <p class="pp-eyebrow">Nivessa Records</p>
        <h1>Answering Phones &amp; Texts</h1>
    </header>

    <div class="pp-find" id="pp-find">
        <input type="search" id="pp-q" placeholder="Type what the customer wants, like hold, refund, shipping, sell" autocomplete="off">
        <div class="pp-chips" id="pp-chips"></div>
        <p class="pp-none" id="pp-none">No match. Try another word, or ask Sarah.</p>
    </div>

    {{-- Rewritten 10/12 for new staff (Insha): one job, one card per question, Oct hours. --}}
    <section id="job">
        <div class="sec-head"><span class="sec-num">1</span><h2>Your job</h2></div>
        <ol class="flow">
            <li><strong>Reply fast and warm.</strong><span class="sub">Calls: &ldquo;Thanks for calling Nivessa Records! How can I help you?&rdquo; Texts: &ldquo;Hi! Thanks for reaching out to Nivessa Records. What are you looking for?&rdquo;</span></li>
            <li><strong>Please provide a direct answer the same day.</strong><span class="sub">Find the answer first (check the ERP, then Slack the person on shift), then send one reply with the answer and a next step. Never leave a customer without a reply.</span></li>
            <li><strong>Invite them in.</strong><span class="sub">End with a reason to visit or buy: &ldquo;Want us to hold it for you?&rdquo; or &ldquo;See you soon!&rdquo;</span></li>
        </ol>
    </section>

    <section id="questions">
        <div class="sec-head"><span class="sec-num">2</span><h2>What do they want?</h2></div>
        <p class="lede">Find the question, send the reply (change the parts in [brackets]), then do what the note says.</p>

        <div class="card" id="record" style="margin-top:14px">
            <h3 style="margin-top:0">&ldquo;Do you have this record?&rdquo; <span class="prio high">Most important</span></h3>
            <div class="qa">
                <p class="q">Before you reply</p>
                <p class="note">Don't send a &ldquo;let me check&rdquo; text. Find the answer first, then send one reply with the real answer and a next step. Check the ERP, then have the person on shift confirm it's on the shelf, at both stores. If one store doesn't have it, the other one might. If it's only in the warehouse, only Nick can confirm it.</p>
            </div>
            <div class="qa">
                <p class="q">We have it</p>
                <span class="say">Hi [name]! It's [your name] from Nivessa. Yes, we have [title] at [store] for $[price]! Would you like us to hold it under your name?</span>
                <p class="note">If yes, tell the front desk person to put it in the hold bin, and add a pickup request in the ERP: <a href="/customer-pickups/create" target="_blank" rel="noopener">add pickup request</a>.</p>
            </div>
            <div class="qa">
                <p class="q">Only in the warehouse</p>
                <span class="say">That one is in our warehouse, so I'm having it checked first thing tomorrow morning. I'll text you by noon tomorrow either way!</span>
                <p class="note">Message Nick so he checks first thing, then text the customer his answer by noon. Only use this for warehouse records, never for order, refund or cancel questions.</p>
            </div>
            <div class="qa">
                <p class="q">We don't have it</p>
                <span class="say">We don't have [title] right now, [name], but we have [other format / other title by the artist] for $[price]. I can also special order it for you (usually 1 to 2 weeks) or text you as soon as a copy comes in. Which would you like?</span>
                <p class="note">Check every format and the other store before saying no. Never a flat &ldquo;no.&rdquo;</p>
            </div>
        </div>
        <div class="card" id="buying" style="margin-top:14px">
            <h3 style="margin-top:0">&ldquo;Do you buy records?&rdquo; / selling a collection <span class="prio high">Most important</span></h3>
            <div class="qa">
                <p class="q">Reply</p>
                <span class="say">Yes we do! Come by either store anytime and we'll give you a quote. Hollywood is at 6434 Hollywood Blvd, Los Angeles, CA 90028, open until {{ $ppHwClose }} today, and Pico is at 5770 W Pico Blvd, Los Angeles, CA 90019, open until {{ $ppPicoClose }} today.</span>
                <p class="note">Small collections: send this reply once and that's it. We don't make house calls for a few records, and we don't text back and forth asking for photos or prices.</p>
            </div>
            <div class="qa">
                <p class="q">Big collection (10+ boxes)</p>
                <span class="say">That sounds great! Can you send a few photos and tell me roughly how many and what type of music? I will have someone from the store reach out to you.</span>
                <p class="note">Get photos, a rough count and their name, then alert Jon the same day to see if he's interested. Never quote a price yourself.</p>
            </div>
        </div>
        <div class="card" id="order" style="margin-top:14px">
            <h3 style="margin-top:0">&ldquo;Where's my order?&rdquo; <span class="prio high">Most important</span></h3>
            <div class="qa">
                <p class="q">Reply</p>
                <span class="say">Hi! What's your name or order number?</span>
                <p class="note">Look it up in the ERP Orders page or ask Nick, then text them the real status the same day.</p>
            </div>
            <div class="qa">
                <p class="q">&ldquo;Do you ship?&rdquo;</p>
                <span class="say">Yes, we ship worldwide! You can order at <a href='https://nivessa.com' target='_blank' rel='noopener'>nivessa.com</a>.</span>
            </div>
        </div>
        <div class="card" id="refund" style="margin-top:14px">
            <h3 style="margin-top:0">Refund or cancel an order <span class="prio high">Most important</span></h3>
            <div class="qa">
                <p class="q">Reply</p>
                <p class="note">Don't reply until Jon or your store manager has decided. Ask them, then send one reply with the answer (see &ldquo;Something on their order sold out&rdquo; and &ldquo;Where's my refund?&rdquo; below).</p>
                <p class="note">All refunds and cancellations must be approved by Jon or your store manager. Never tell the customer yes or no until one of them approves. Saying yes and then no can upset customers. Once they answer, text the customer the same day.</p>
            </div>
        </div>
        <div class="card" id="upset" style="margin-top:14px">
            <h3 style="margin-top:0">Upset customer <span class="prio high">Most important</span></h3>
            <div class="qa">
                <p class="q">Reply right away</p>
                <span class="say">So sorry about the hassle, I'm here to help. Can you tell me what happened?</span>
            </div>
            <div class="qa">
                <p class="q">Make it right</p>
                <span class="say">Hi [name], this is [your name] from Nivessa. I'm so sorry for the trouble with your [order / visit]. I've added a $5 credit to your account for your next visit or order. We'd love to help you find something great, so just call or text us anytime if there's a record you're looking for, happy to help.</span>
                <p class="note">Add the credit in the ERP first. Don't explain whose fault it was, and don't bring up refunds.</p>
                <p class="note">Don't argue or make excuses. If you can't fix it, message Sarah the same day.</p>
            </div>
        </div>
        <div class="card" id="hours" style="margin-top:14px">
            <h3 style="margin-top:0">Hours &amp; locations <span class="prio low">Quick</span></h3>
            <div class="facts">
                <div class="frow"><span class="store">Today ({{ $ppDay }})</span><span class="val">Hollywood {{ $ppHw }} &middot; Pico {{ $ppPico }}</span></div>
                <div class="frow"><span class="store">Addresses</span><span class="val">Hollywood: 6434 Hollywood Blvd, Los Angeles, CA 90028 &middot; Pico: 5770 W Pico Blvd, Los Angeles, CA 90019</span></div>
            </div>
            <div class="qa">
                <p class="q">&ldquo;Are you open today?&rdquo;</p>
                <span class="say">Yes, we're open until {{ $ppHwClose }} today in Hollywood and {{ $ppPicoClose }} at Pico. Come by!</span>
            </div>
            <div class="qa">
                <p class="q">&ldquo;Where are you located?&rdquo;</p>
                <span class="say">Hollywood is at 6434 Hollywood Blvd, Los Angeles, CA 90028 and Pico is at 5770 W Pico Blvd, Los Angeles, CA 90019. See you soon!</span>
            </div>
        </div>
        <div class="card" id="events" style="margin-top:14px">
            <h3 style="margin-top:0">Events, performing, renting the space <span class="prio high">Most important</span></h3>
            <div class="qa">
                <p class="q">Reply</p>
                <span class="say">Hi [name], we'd love to host your event! We have turntables so people can listen before they pick their records, and you can come early to set up. I'll connect you with Sarah over email, she's in charge of our bigger events if you have any questions. You can also see our venues here: <a href='https://nivessa.com/venues' target='_blank' rel='noopener'>nivessa.com/venues</a></span>
                <p class="note">Always reply personally and warmly, then send Sarah their name, email and what they want. Never just send a link.</p>
            </div>
        </div>
        <div class="card" id="lost" style="margin-top:14px">
            <h3 style="margin-top:0">Left something at the store <span class="prio low">Quick</span></h3>
            <div class="qa">
                <p class="q">Reply</p>
                <span class="say">Sure, I'll ask someone at the store to look for it! What is it and about where did you leave it?</span>
                <p class="note">Call the person on shift, then text the customer back either way.</p>
            </div>
        </div>
        <div class="card" id="hiring" style="margin-top:14px">
            <h3 style="margin-top:0">&ldquo;Are you hiring?&rdquo; <span class="prio low">Quick</span></h3>
            <div class="qa">
                <p class="q">Reply</p>
                <span class="say">Thanks for your interest in joining us! You can apply at <a href='https://nivessa.com/careers' target='_blank' rel='noopener'>nivessa.com/careers</a>, and someone will reach out if there's a fit.</span>
                <p class="note">Most of these already get an automatic text.</p>
            </div>
        </div>
        <div class="card" id="brands" style="margin-top:14px">
            <h3 style="margin-top:0">Big brand or label wants to partner <span class="prio low">Quick</span></h3>
            <div class="qa">
                <p class="q">Reply</p>
                <span class="say">Sounds exciting! I'll pass this along to Sarah, who handles our partnerships.</span>
            </div>
        </div>
    </section>


    <section id="every-situation">
        <div class="sec-head"><span class="sec-num">2b</span><h2>More situations, word for word</h2></div>
        <p class="lede">Added 12/01/26 after reviewing every text we sent in Oct and Nov. Sign with your name, use theirs, and always give a next step. Change the parts in [brackets].</p>
        <div class="card" id="hold" style="margin-top:14px">
            <h3 style="margin-top:0">Hold a record <span class="prio high">Most important</span></h3>
            <div class="qa">
                <p class="q">Hold confirmed</p>
                <span class="say">You're all set, [name]! [Title] is on hold under your name at our [store], [address]. We're open until [time] today, and we'll hold it for 48 hours. See you soon!</span>
                <p class="note">Put it in the hold bin and add a pickup request. Never say yes and then let it sell. On RSD and Black Friday we don't hold records, so say that in the first reply.</p>
            </div>
        </div>
        <div class="card" id="otherstore" style="margin-top:14px">
            <h3 style="margin-top:0">The other store has it <span class="prio high">Most important</span></h3>
            <div class="qa">
                <p class="q">Reply</p>
                <span class="say">We don't have it at [this store], but our [other store] has it for $[price], at [address], open until [time] today. Want me to hold it there for you?</span>
            </div>
        </div>
        <div class="card" id="websiteoff" style="margin-top:14px">
            <h3 style="margin-top:0">The website showed it, but it's gone <span class="prio high">Most important</span></h3>
            <div class="qa">
                <p class="q">Reply</p>
                <span class="say">So sorry, [name], that copy just sold and our website hadn't caught up yet. We do have [alternative] for $[price], or I can text you when another copy comes in. Which would you like?</span>
                <p class="note">Report the listing with the Improve this page button so it gets fixed.</p>
            </div>
        </div>
        <div class="card" id="condition" style="margin-top:14px">
            <h3 style="margin-top:0">Condition or photos <span class="prio low">Quick</span></h3>
            <div class="qa">
                <p class="q">Reply</p>
                <span class="say">Here are photos of the front, back and the record itself. It's graded [grade], which means [plain words, for example light marks that don't affect play]. Want me to hold it for you?</span>
                <p class="note">If they ask whether it skips, have someone at the store play it and text the answer the same day. Never guess condition, and never say signatures or pressings are real unless a manager confirmed it.</p>
            </div>
        </div>
        <div class="card" id="price" style="margin-top:14px">
            <h3 style="margin-top:0">Price check <span class="prio low">Quick</span></h3>
            <div class="qa">
                <p class="q">Reply</p>
                <span class="say">[Title] is $[price] at our [store]. Want me to hold it for you?</span>
                <p class="note">Always write the price as $[price] and name the store.</p>
            </div>
        </div>
        <div class="card" id="special" style="margin-top:14px">
            <h3 style="margin-top:0">Special order <span class="prio high">Most important</span></h3>
            <div class="qa">
                <p class="q">Offer</p>
                <span class="say">I can order [title] for you, [name]. It usually takes 1 to 2 weeks and it would be $[price]. Want me to place the order under your name?</span>
            </div>
            <div class="qa">
                <p class="q">It arrived</p>
                <span class="say">Hi [name], good news, your [title] is here! It's ready for pickup at our [store], open until [time] today. Want us to ship it instead?</span>
                <p class="note">If we can't get it, text them the same day: &ldquo;So sorry, [name], our distributor can't get [title] right now. I'll keep an eye out and text you if that changes.&rdquo;</p>
            </div>
        </div>
        <div class="card" id="rsd" style="margin-top:14px">
            <h3 style="margin-top:0">Record Store Day, Black Friday and big release days <span class="prio high">Most important</span></h3>
            <div class="qa">
                <p class="q">Before the day</p>
                <span class="say">Yes, we'll have [title] on [day, date]! It's first come, first served, and our [store] opens at [time] that day. We can't hold these or sell them online, so come early!</span>
                <p class="note">Check the ERP for the title before answering. Use the real opening time for that day.</p>
            </div>
            <div class="qa">
                <p class="q">Sold out</p>
                <span class="say">So sorry, [name], [title] sold out at both stores. I'm happy to text you if a copy comes back in!</span>
                <p class="note">Never say &ldquo;we are not allowed to give numbers.&rdquo; Just say whether we have it.</p>
            </div>
        </div>
        <div class="card" id="eventinfo" style="margin-top:14px">
            <h3 style="margin-top:0">Event time or RSVP question <span class="prio low">Quick</span></h3>
            <div class="qa">
                <p class="q">Reply</p>
                <span class="say">[Event] is on [day, date] at [time] at our [store], [address]. You can RSVP here: [link]. See you there!</span>
                <p class="note">Always give the date, time, store and RSVP link in one text.</p>
            </div>
        </div>
        <div class="card" id="shipped" style="margin-top:14px">
            <h3 style="margin-top:0">Order shipped (status update) <span class="prio high">Most important</span></h3>
            <div class="qa">
                <p class="q">Shipped</p>
                <span class="say">Hi [name], your order #[number] shipped on [date]! Here's your tracking: [link].</span>
            </div>
            <div class="qa">
                <p class="q">Not shipped yet</p>
                <span class="say">Hi [name], thanks for checking! Your order #[number] is being packed and will ship by [day]. I'll text you the tracking as soon as it goes out.</span>
                <p class="note">Get the real ship day from Nick or the Orders page before you text.</p>
            </div>
            <div class="qa">
                <p class="q">Late order</p>
                <span class="say">Update! Your order was pulled from [our 2 stores and warehouse], so it took a little longer. I bumped it to the top of the queue, and it ships [day]. I'll text you the tracking as soon as it goes out.</span>
                <p class="note">Text them again on that day with the tracking. Never make them ask twice.</p>
            </div>
        </div>
        <div class="card" id="soldout" style="margin-top:14px">
            <h3 style="margin-top:0">Something on their order sold out <span class="prio high">Most important</span></h3>
            <div class="qa">
                <p class="q">Before you reply</p>
                <p class="note">Ask Jon or your store manager first (refund or swap), then send one reply with the answer.</p>
                <p class="note">Ask Jon or your store manager the same day: refund or substitute. Don't say &ldquo;refunded&rdquo; until one of them approves.</p>
            </div>
            <div class="qa">
                <p class="q">After a refund is approved</p>
                <span class="say">So sorry, that one sold out. We refunded you for [title], and it should show up in 5 to 10 business days. Can I look for something similar for you?</span>
            </div>
            <div class="qa">
                <p class="q">Offer a swap</p>
                <span class="say">We do have [alternative] for $[price]. Would you like that instead?</span>
            </div>
        </div>
        <div class="card" id="refundstatus" style="margin-top:14px">
            <h3 style="margin-top:0">&ldquo;Where's my refund?&rdquo; <span class="prio low">Quick</span></h3>
            <div class="qa">
                <p class="q">Before you reply</p>
                <p class="note">Find the refund in the ERP, or ask Jon or your store manager first, then send one reply with the date and amount.</p>
            </div>
            <div class="qa">
                <p class="q">With the answer</p>
                <span class="say">Your $[amount] refund was sent on [date]. Banks usually take 5 to 10 business days to show it. Let me know if you don't see it by [date]!</span>
                <p class="note">Get the date and amount from the order page or Jon. Never guess.</p>
            </div>
        </div>
        <div class="card" id="wrongitem" style="margin-top:14px">
            <h3 style="margin-top:0">Wrong, missing or damaged item <span class="prio high">Most important</span></h3>
            <div class="qa">
                <p class="q">Reply</p>
                <span class="say">I'm so sorry about that, [name]! Can you send a photo of what you received (and the box, if it's damaged) so we can take care of it for you?</span>
                <p class="note">Send the photo to Jon or your store manager the same day. They decide the fix (send the right one, return label, refund). Never ask the customer which employee they talked to.</p>
            </div>
        </div>
        <div class="card" id="cancel" style="margin-top:14px">
            <h3 style="margin-top:0">&ldquo;Can I cancel my order?&rdquo; <span class="prio low">Quick</span></h3>
            <div class="qa">
                <p class="q">Reply</p>
                <span class="say">Got it, thank you, [name]! I've passed this to Jon, who handles order changes, and he'll get back to you.</span>
                <p class="note">Jon or your store manager approves every cancel. Once they answer, text them the same day.</p>
            </div>
        </div>
        <div class="card" id="return" style="margin-top:14px">
            <h3 style="margin-top:0">Return or exchange in store <span class="prio low">Quick</span></h3>
            <div class="qa">
                <p class="q">Reply</p>
                <span class="say">Of course! Bring it to our [store] with your receipt and we'll take care of you. We're open until [time] today.</span>
            </div>
        </div>
        <div class="card" id="codes" style="margin-top:14px">
            <h3 style="margin-top:0">Discount or promo code <span class="prio low">Quick</span></h3>
            <div class="qa">
                <p class="q">We have one</p>
                <span class="say">Our current code is [CODE] for [what it gives], good through [date]. Enter it at checkout on nivessa.com!</span>
                <p class="note">Check the code still works before you send it.</p>
            </div>
            <div class="qa">
                <p class="q">No code right now</p>
                <span class="say">We don't have a code running right now, but if you join our email list at nivessa.com you'll be the first to hear about sales!</span>
            </div>
        </div>
        <div class="card" id="pickup" style="margin-top:14px">
            <h3 style="margin-top:0">Pickup ready <span class="prio low">Quick</span></h3>
            <div class="qa">
                <p class="q">Reply</p>
                <span class="say">Hi [name], your order #[number] is ready for pickup at our [store], [address]! We're open until [time] today.</span>
                <p class="note">Always name the store, so they don't go to the wrong one.</p>
            </div>
        </div>
        <div class="card" id="missed" style="margin-top:14px">
            <h3 style="margin-top:0">Missed call or voicemail <span class="prio high">Most important</span></h3>
            <div class="qa">
                <p class="q">Call back first. If no answer, text</p>
                <span class="say">Hi [name], it's [your name] from Nivessa returning your call. How can we help?</span>
                <p class="note">If they left a voicemail with a question, answer the question in your text. Voicemails get a reply the same day.</p>
            </div>
            <div class="qa">
                <p class="q">International customer</p>
                <span class="say">Hi [name], it's [your name] from Nivessa Records. Yes, we ship to [country]! It usually takes [1 to 3 weeks]. Order on nivessa.com or our Discogs store and we'll ship within 2 business days with tracking.</span>
                <p class="note">If texting doesn't go through to their number, call or email them.</p>
            </div>
        </div>
        <div class="card" id="whois" style="margin-top:14px">
            <h3 style="margin-top:0">&ldquo;Who is this?&rdquo; <span class="prio low">Quick</span></h3>
            <div class="qa">
                <p class="q">Reply</p>
                <span class="say">Hi! This is [your name] from Nivessa Records in [Hollywood / on Pico]. How can I help?</span>
            </div>
        </div>
        <div class="card" id="supplies" style="margin-top:14px">
            <h3 style="margin-top:0">Sleeves, needles or other supplies <span class="prio low">Quick</span></h3>
            <div class="qa">
                <p class="q">Reply</p>
                <span class="say">We don't sell [item] on its own right now, sorry! [If you know one: You can usually find them at (store).] Is there a record I can look up for you?</span>
            </div>
        </div>
        <div class="card" id="closers" style="margin-top:14px">
            <h3 style="margin-top:0">&ldquo;Ok&rdquo;, &ldquo;thanks&rdquo;, &ldquo;coming now&rdquo; <span class="prio low">Quick</span></h3>
            <div class="qa">
                <p class="q">Reply</p>
                <span class="say">Got it, thank you! See you soon!</span>
                <p class="note">Then mark it done. Never leave a customer's text with no reply.</p>
            </div>
        </div>
        <div class="card" id="mistake" style="margin-top:14px">
            <h3 style="margin-top:0">We texted the wrong person or the wrong thing <span class="prio low">Quick</span></h3>
            <div class="qa">
                <p class="q">Reply</p>
                <span class="say">Hi [name], so sorry, that text was sent to you by mistake. Please ignore it, and have a great day!</span>
                <p class="note">Fix it right away. Never say we were &ldquo;hacked.&rdquo; Tell Sarah the same day.</p>
            </div>
        </div>
        <div class="card" id="owner" style="margin-top:14px">
            <h3 style="margin-top:0">Wants the owner, a manager or a vendor contact <span class="prio low">Quick</span></h3>
            <div class="qa">
                <p class="q">Reply</p>
                <span class="say">Thanks for reaching out! I'll pass this to Sarah, who handles that, and she'll get back to you.</span>
                <p class="note">Never share anyone's personal phone number or email.</p>
            </div>
        </div>
        <div class="card" id="notavail" style="margin-top:14px">
            <h3 style="margin-top:0">We can't get it</h3>
            <div class="qa">
                <p class="q">Reply</p>
                <span class="say">Hi [name], I checked with both of our distributors, and [title] isn't available to stores since [artist] released it themselves. Your best bet is their own website. If you'd like any of their other albums, like [album], we can order those for you.</span>
            </div>
        </div>
        <div class="card" id="listingerror" style="margin-top:14px">
            <h3 style="margin-top:0">Our listing was wrong</h3>
            <div class="qa">
                <p class="q">Reply</p>
                <span class="say">You're totally right, and so sorry for the mix-up! The listing had the wrong [artist / photo / title] on it. We've fixed it, and thank you for the heads up!</span>
            </div>
        </div>
        <div class="card" id="wrongtext" style="margin-top:14px">
            <h3 style="margin-top:0">Our automatic text went to the wrong person</h3>
            <div class="qa">
                <p class="q">Reply</p>
                <span class="say">Hi [name], this is [your name] from Nivessa. I'm so sorry about those texts! Your number was added by mistake, and we've taken it off so this won't happen again. I've also added a $5 credit to your account for the trouble.</span>
                <p class="note">Add the $5 credit on their contact page in the ERP before you send this.</p>
            </div>
        </div>
        <div class="card" id="latereply" style="margin-top:14px">
            <h3 style="margin-top:0">Nobody answered them</h3>
            <div class="qa">
                <p class="q">Reply</p>
                <span class="say">Hi [name], apologies for the delay here! Are you still looking for [title]?</span>
                <p class="note">Even a late reply can win them back. Send it as soon as you find the thread.</p>
            </div>
        </div>
        <div class="card" id="never" style="margin-top:14px">
            <h3 style="margin-top:0">Never do this <span class="prio high">Most important</span></h3>
            <ul style="margin:0;padding-left:18px;font-size:14px;line-height:1.6">
                <li>Tell a customer &ldquo;refunded&rdquo; or &ldquo;cancelled&rdquo; before Jon or your store manager approves.</li>
                <li>Price records, collections or memorabilia by text.</li>
                <li>Say a record was worth more, or blame a coworker, in a text.</li>
                <li>Send a flat &ldquo;Sorry, we don't have it&rdquo; with no next step.</li>
                <li>Send &ldquo;Let me check&rdquo; or &ldquo;Looking this up&rdquo;. Get the answer first, then reply once.</li>
                <li>Share anyone's personal phone, email or a coworker's name.</li>
                <li>Text a customer before the store opens.</li>
                <li>Tell a customer how many copies we ordered. Say &ldquo;Yes, we got a lot at [store]!&rdquo;</li>
                <li>Ask them to email us as well as text.</li>
                <li>Send only a link with no message.</li>
                <li>Promise next-day pickup for anything in the warehouse.</li>
                <li>Offer a house call for a small collection.</li>
                <li>Use emojis.</li>
                <li>Send an internal note to a customer. Read it twice before you hit send.</li>
                <li>Use &ldquo;unfortunately&rdquo;, &ldquo;np&rdquo;, &ldquo;ok&rdquo; on its own, or lowercase shorthand. Write full sentences.</li>
            </ul>
        </div>
    </section>

    <section id="store">
        <div class="sec-head"><span class="sec-num">3</span><h2>When you need to reach the store</h2></div>
        <ol class="flow">
            <li><strong>Tell the customer you're checking.</strong><span class="sub">&ldquo;Checking with the staff at the store for you.&rdquo;</span></li>
            <li><strong>Message or call the person on shift at that store.</strong><span class="sub">Find who's working in Sling and call their cell. Staff are busy and often don't see Slack, so calls are good. Only call people who are working on shift.</span></li>
            <li><strong>Text the customer the answer the same day.</strong></li>
        </ol>
    </section>

    <section id="words">
        <div class="sec-head"><span class="sec-num">4</span><h2>Words to use</h2></div>
        <div class="word-swap">
            <div class="h yes">Say</div>
            <div class="h no">Don't say</div>
            <div class="cell yes">Happy to help. What are you looking for? I'll check in with the staff for you.</div>
            <div class="cell no">Please email us at hello@nivessa.com</div>
            <div class="cell yes">Would love to see it. Come by Hollywood or Pico anytime and we'll give you a quote on the spot.</div>
            <div class="cell no">Please bring it to either store and we will provide you with a quote.</div>
            <div class="cell yes">So sorry, that one sold out. We refunded you, but can I check for something similar for you if you are interested?</div>
            <div class="cell no">We issued you a full refund.</div>
            <div class="cell yes">Hi, sorry we missed you, how can we help?</div>
            <div class="cell no">We just gave you a call back, please let us know what is it about?</div>
            <div class="cell yes">Awesome, see you soon!</div>
            <div class="cell no">Great, most welcome.</div>
            <div class="cell yes">Checking in with the staff at the store for you now</div>
            <div class="cell no">Let us check and we will get back to you</div>
            <div class="cell yes">Looking into this for you, I'll reach back out to you with an update</div>
            <div class="cell no">Please give me some time</div>
            <div class="cell yes">Could you send your full address so we can take a look?</div>
            <div class="cell no">I need your complete physical address</div>
            <div class="cell yes">Got it, thank you!</div>
            <div class="cell no">Ok</div>
            <div class="cell yes">We'd love to host your event! I'll connect you with Sarah over email.</div>
            <div class="cell no">Please book our space here ref nivessa.com/events</div>
            <div class="cell yes">Your email</div>
            <div class="cell no">Your email ID</div>
            <div class="cell yes">Their name, or nothing</div>
            <div class="cell no">Buddy, bro, boss, brother</div>
        </div>
    </section>

    <div class="pp-foot">Nivessa Records &middot; Hollywood &amp; Pico &middot; <a href="https://nivessa.com" target="_blank" rel="noopener">nivessa.com</a></div>
</div>
<script>
(function () {
    var shell = document.querySelector('.pp-shell'); if (!shell) return;
    var cards = Array.prototype.slice.call(shell.querySelectorAll('.card[id]')).filter(function (c) { return c.querySelector(':scope > h3') && c.id !== 'never'; });
    var chips = document.getElementById('pp-chips'), q = document.getElementById('pp-q'), none = document.getElementById('pp-none');
    function open(c, on) { c.classList.toggle('open', on); }
    cards.forEach(function (c) {
        c.classList.add('pp-fold');
        var h = c.querySelector(':scope > h3');
        var title = h.childNodes[0] ? h.childNodes[0].textContent.trim() : h.textContent.trim();
        h.addEventListener('click', function () { open(c, !c.classList.contains('open')); });
        var b = document.createElement('button'); b.type = 'button'; b.className = 'pp-chip' + (h.querySelector('.prio.high') ? ' high' : ''); b.textContent = title;
        b.addEventListener('click', function () { q.value = ''; filter(); open(c, true); c.scrollIntoView({ behavior: 'smooth', block: 'start' }); window.scrollBy(0, -170); });
        c._chip = b; chips.appendChild(b);
        c.querySelectorAll('.say').forEach(function (s) {
            var btn = document.createElement('button'); btn.type = 'button'; btn.className = 'pp-copy'; btn.textContent = 'Copy text';
            btn.addEventListener('click', function () { if (navigator.clipboard) navigator.clipboard.writeText(s.innerText.trim()); btn.textContent = 'Copied'; setTimeout(function () { btn.textContent = 'Copy text'; }, 1500); });
            s.insertAdjacentElement('afterend', btn);
        });
    });
    function filter() {
        var t = q.value.trim().toLowerCase(), shown = 0;
        cards.forEach(function (c) {
            var hit = !t || c.textContent.toLowerCase().indexOf(t) !== -1;
            c.style.display = hit ? '' : 'none'; c._chip.style.display = hit ? '' : 'none';
            open(c, !!t && hit); if (hit) shown++;
        });
        shell.querySelectorAll('section').forEach(function (s) {
            if (!s.querySelector('.card.pp-fold')) { s.style.display = t ? 'none' : ''; return; }
            var any = Array.prototype.some.call(s.querySelectorAll('.card.pp-fold'), function (c) { return c.style.display !== 'none'; });
            s.style.display = any ? '' : 'none';
        });
        none.style.display = shown ? 'none' : 'block';
    }
    q.addEventListener('input', filter);
    var hash = location.hash.slice(1), target = hash && document.getElementById(hash);
    if (target && target.classList.contains('pp-fold')) { open(target, true); setTimeout(function () { target.scrollIntoView(); window.scrollBy(0, -170); }, 50); }
})();
</script>
@endsection
