{{-- Ids keep these rules ahead of the general form styles in salesdock.css, and work in the guest layout too. --}}
<style>
    .pay-guest { display: grid; align-content: center; min-height: 100vh; padding: 1.5rem 1rem; background: #f9fafb; }
    .pay-logo { display: flex; justify-content: center; margin-bottom: 1rem; }
    #paybox { box-sizing: border-box; width: 100%; max-width: 23.5rem; margin: 0 auto; padding: 1.25rem; border: 1px solid #e5e7eb; border-radius: 1rem; background: #fff; box-shadow: 0 1px 2px rgb(17 24 39 / .05); color: #111827; font-size: .875rem; line-height: 1.45; }
    #paybox *, #paybox *::before { box-sizing: border-box; }
    #paybox [hidden] { display: none !important; }
    #paybox header { display: grid; grid-template-columns: 1fr auto; align-items: center; gap: .25rem 1rem; margin: 0 0 1rem; padding: 0; border: 0; background: none; }
    #paybox h1 { margin: 0; font-size: .95rem; font-weight: 600; line-height: 1.3; }
    #paybox h1 span { display: block; color: #6b7280; font-size: .8rem; font-weight: 400; }
    #paybox p { margin: 0; font-size: inherit; }
    #paybox .amount { font-size: 1.5rem; font-weight: 700; letter-spacing: -.02em; }
    #paybox .note { grid-column: 1 / -1; padding: 0; border: 0; background: none; color: #6b7280; font-size: .8rem; }
    #paybox a { color: #15803d; font-size: inherit; font-weight: 500; text-decoration: none; }
    #paybox a:hover { text-decoration: underline; }
    #paybox svg { flex: none; width: 1rem; height: 1rem; fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
    #paybox .tabs { display: grid; grid-template-columns: 1fr 1fr; gap: .25rem; margin-bottom: 1rem; padding: .25rem; border-radius: .65rem; background: #f3f4f6; }
    #paybox .tabs button { display: flex; align-items: center; justify-content: center; gap: .4rem; width: auto; margin: 0; padding: .45rem .5rem; border: 0; border-radius: .45rem; background: none; box-shadow: none; color: #6b7280; font: inherit; font-size: .825rem; font-weight: 600; cursor: pointer; }
    #paybox .tabs button[aria-selected=true] { background: #fff; color: #15803d; box-shadow: 0 1px 2px rgb(17 24 39 / .12); }
    #paybox form { display: grid; grid-template-columns: 1fr 1fr; gap: .75rem; margin: 0; padding: 0; border: 0; background: none; }
    #paybox form > * { grid-column: 1 / -1; min-width: 0; }
    #paybox form > .half { grid-column: auto; }
    #paybox .field { display: grid; gap: .25rem; margin: 0; color: #374151; font-size: .8rem; font-weight: 500; }
    #paybox .field input { width: 100%; min-width: 0; height: 2.5rem; margin: 0; padding: 0 .75rem; border: 1px solid #d1d5db; border-radius: .5rem; background: #fff; color: #111827; font: inherit; font-size: .95rem; font-weight: 400; }
    #paybox .field input::placeholder { color: #9ca3af; font-weight: 400; }
    #paybox .field input:focus { border-color: #22c55e; outline: 0; box-shadow: 0 0 0 3px rgb(34 197 94 / .18); }
    #paybox .renew { padding: .65rem .75rem; border: 1px solid #e5e7eb; border-radius: .5rem; }
    #paybox .renew label { display: flex; align-items: flex-start; gap: .6rem; margin: 0; font-size: .85rem; font-weight: 600; cursor: pointer; }
    #paybox .renew input { flex: none; width: 1rem; height: 1rem; margin: .12rem 0 0; padding: 0; accent-color: #16a34a; }
    #paybox .renew small { display: block; color: #6b7280; font-size: .775rem; font-weight: 400; }
    #paybox details { margin: .3rem 0 0 1.6rem; padding: 0; border: 0; color: #6b7280; font-size: .775rem; }
    #paybox summary { color: #15803d; font-weight: 500; cursor: pointer; }
    #paybox details p { margin-top: .35rem; }
    #paybox .go { display: block; width: 100%; height: 2.6rem; margin: 0; padding: 0 1rem; border: 0; border-radius: .5rem; background: #15803d; color: #fff; font: inherit; font-size: .9rem; font-weight: 600; cursor: pointer; }
    #paybox .go:hover { background: #166534; }
    #paybox .go:disabled { opacity: .6; cursor: wait; }
    #paybox button:focus-visible, #paybox a:focus-visible, #paybox summary:focus-visible, #paybox .renew input:focus-visible { outline: 2px solid #16a34a; outline-offset: 2px; }
    #paybox .plain { width: auto; margin: 0; padding: 0; border: 0; background: none; box-shadow: none; color: #15803d; font: inherit; font-size: .8rem; font-weight: 600; cursor: pointer; }
    #paybox .problem { margin-bottom: .75rem; padding: .55rem .75rem; border: 1px solid #fecaca; border-radius: .5rem; background: #fef2f2; color: #b91c1c; font-size: .825rem; }
    #paybox .again { margin-top: .75rem; text-align: center; }
    #paybox .foot { display: flex; align-items: center; justify-content: center; gap: .3rem; margin-top: .9rem; color: #6b7280; font-size: .75rem; }
    #paybox .foot svg { width: .85rem; height: .85rem; }
    #paybox dl { display: grid; gap: .6rem; margin: 0 0 .75rem; padding: .75rem; border-radius: .5rem; background: #f0fdf4; }
    #paybox dl div { display: flex; align-items: center; justify-content: space-between; gap: 1rem; margin: 0; padding: 0; border: 0; background: none; }
    #paybox dt { margin: 0; color: #6b7280; font-size: .8rem; font-weight: 400; }
    #paybox dd { display: flex; align-items: center; gap: .6rem; margin: 0; font-size: .875rem; font-weight: 600; text-align: right; }
    #paybox dd.number { font-size: 1.1rem; font-variant-numeric: tabular-nums; letter-spacing: .02em; }
    #paybox .waiting { display: flex; align-items: center; justify-content: center; gap: .5rem; color: #374151; font-size: .825rem; }
    #paybox .waiting::before { content: ''; width: .8rem; height: .8rem; border: 2px solid #bbf7d0; border-top-color: #16a34a; border-radius: 50%; animation: pay-spin 1s linear infinite; }
    #payback { display: block; width: max-content; margin: .9rem auto 0; color: #6b7280; font-size: .8rem; text-decoration: none; }
    #payback:hover { color: #15803d; }
    @keyframes pay-spin { to { transform: rotate(360deg); } }
    @media (prefers-reduced-motion: reduce) { #paybox .waiting::before { animation: none; } }
    @media (max-width: 768px) { #paybox .field input { height: 2.75rem; font-size: 1rem; } }
</style>
