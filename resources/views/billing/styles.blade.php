{{--
    Aspetto della Fatturazione: è quello del pacchetto del cliente, chiuso dentro .fatt
    perché non tocchi il resto del sito e non prenda le regole di Bootstrap.
--}}
<style>
.fatt { --bg: #fff; --panel: #f1f3f5; --ink: #212529; --muted: #565e66; --line: #ced4da; --blue: #0d6efd; --link: #0a58ca; --ok: #146c43; --bad: #b02a37; --warning: #7a5300; --in: #0d6efd; --out: #d9622b;
    background: var(--bg); color: var(--ink); font: 16px/1.5 "Segoe UI", "Open Sans", system-ui, sans-serif; overflow-x: clip; min-height: 70vh }
[data-bs-theme=dark] .fatt { --bg: #212529; --panel: #2b3035; --ink: #e9ecef; --muted: #adb5bd; --line: #495057; --link: #6ea8fe; --ok: #75d3a2; --bad: #ff8f99; --warning: #ffda6a; --in: #3d8bfd }
.fatt * { min-width: 0 }
.fatt h1 { font-size: 32px; line-height: 1.1; margin: 0; font-weight: 600 }
.fatt h2 { font-size: 20px; line-height: 1.5; margin: 0 0 12px; font-weight: 600 }
.fatt h3 { font-size: 18px; line-height: 1.5; margin: 1em 0; font-weight: 700 }
.fatt p, .fatt ul, .fatt ol { margin: 1em 0 }
.fatt > header > div, .fatt > main { max-width: 1240px; margin: auto; padding: 0 16px }
.fatt > header { background: var(--panel); border-bottom: 1px solid var(--line) }
.fatt > header > div { padding-top: 22px }
.fatt > main { padding-block: 24px 60px }
.fatt .logo { box-sizing: content-box; width: 130px; height: 80px; object-fit: contain; background: #fff; border-radius: 8px; padding: 8px 12px }

.fatt .tabs { display: flex; flex-wrap: wrap; gap: 2px; margin-top: 16px }
.fatt .tabs a { display: flex; align-items: center; min-height: 44px; padding: 8px 14px; border-bottom: 3px solid transparent; color: var(--link); text-decoration: none }
.fatt .tabs a[aria-current=page] { border-color: var(--blue); color: var(--ink); font-weight: 600 }

.fatt input, .fatt select, .fatt textarea { font: inherit; color: inherit; background-color: var(--bg); border: 1px solid var(--line); border-radius: 6px; padding: 9px 10px; width: 100%; min-height: 44px }
.fatt input:disabled, .fatt select:disabled { opacity: .7 }
.fatt input[type=checkbox] { width: 24px; min-height: 24px; height: 24px; margin: 0; accent-color: var(--blue) }
.fatt label { display: block; font-size: 14px; color: var(--muted) }
.fatt label > * { color: var(--ink); margin-top: 3px }
.fatt label.inline { display: flex }
.fatt label.inline > * { margin-top: 0 }
.fatt button, .fatt a.button { font: inherit; border: 1px solid var(--line); background: transparent; color: var(--ink); border-radius: 6px; padding: 8px 14px; min-height: 44px; cursor: pointer; text-decoration: none; display: inline-block }
.fatt button:disabled { opacity: .6; cursor: default }
.fatt button.primary, .fatt a.primary { background: var(--blue); border-color: var(--blue); color: #fff }
.fatt button.danger { color: var(--bad) }
.fatt .link { border: 0; padding: 4px 0; min-height: 36px; color: var(--link); text-decoration: underline; text-underline-offset: 4px; font-weight: 600; text-align: left }
.fatt :focus-visible { outline: 3px solid var(--link); outline-offset: 2px }

.fatt table { width: 100%; border-collapse: collapse }
.fatt th { font-size: 14px; color: var(--muted); text-align: left; font-weight: 600 }
.fatt th, .fatt td { padding: 10px 8px; border-bottom: 1px solid var(--line); vertical-align: middle }
.fatt .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap }
.fatt .inline { display: flex; flex-wrap: wrap; gap: 10px; align-items: center }
.fatt .between { justify-content: space-between }
.fatt .muted { color: var(--muted); font-size: 14px }
.fatt .negative { color: var(--bad) }
.fatt .positive { color: var(--ok) }
.fatt .warning { color: var(--warning); margin: 6px 0 }
.fatt .status { font-size: 14px; font-weight: 600 }
.fatt .scroll { overflow-x: auto }
.fatt .scroll th:first-child, .fatt .scroll td:first-child { position: sticky; left: 0; background: var(--bg); min-width: 130px }
.fatt [hidden] { display: none !important }

.fatt .notice { padding: 10px 14px; border: 1px solid var(--line); background: var(--panel); border-radius: 6px; margin-bottom: 18px; white-space: pre-line }
.fatt .notice.ok { color: var(--ok) }
.fatt .notice.bad { color: var(--bad) }

.fatt .fields { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin-bottom: 20px }
.fatt .span-2 { grid-column: span 2 }
.fatt .span-all { grid-column: 1 / -1 }

.fatt .tiles { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 1px; background: var(--line); border: 1px solid var(--line); border-radius: 8px; overflow: hidden; margin: 16px 0 8px }
.fatt .tiles > div { background: var(--panel); padding: 14px 16px }
.fatt .tiles b { display: block; font-size: 24px; font-variant-numeric: tabular-nums; font-weight: 600 }
.fatt .tiles .main { background: var(--blue); color: #fff }
.fatt .tiles .main .muted { color: #fff }
.fatt .tiles .main b { font-size: 28px }

.fatt .segmented { display: flex; flex-wrap: wrap }
.fatt .segmented button { border-radius: 0; margin-left: -1px }
.fatt .segmented button:first-child { border-radius: 6px 0 0 6px; margin: 0 }
.fatt .segmented button:last-child { border-radius: 0 6px 6px 0 }
.fatt .segmented [aria-pressed=true] { background: var(--blue); border-color: var(--blue); color: #fff }

.fatt .charts { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 36px 40px; margin-top: 28px }
.fatt .charts > .span-2 { grid-column: 1 / -1 }
.fatt .bar { width: 100%; border: 0; color: var(--ink); text-align: left; display: grid; grid-template-columns: minmax(90px, 34%) minmax(0, 1fr) auto; gap: 4px 12px; align-items: center; min-height: 38px; border-radius: 4px; padding: 0 4px }
.fatt .bar > span:first-child { text-decoration: underline; text-decoration-color: var(--line); text-underline-offset: 4px }
.fatt .bar:hover > span:first-child { text-decoration-color: currentColor }
.fatt .bar:hover, .fatt .bar:focus-visible, .fatt .column:hover, .fatt .column:focus-visible { background: var(--panel) }
.fatt .bar i { display: block; height: 18px; border-radius: 0 4px 4px 0; background: var(--in); min-width: 2px }
.fatt .bar.out i, .fatt .column .out { background: var(--out) }
.fatt .bar b { font-variant-numeric: tabular-nums; font-weight: 600; text-align: right }
.fatt .bar span { overflow-wrap: anywhere }
.fatt .columns { display: flex; gap: 6px; align-items: flex-end; height: 230px; border-bottom: 1px solid var(--line); overflow-x: auto }
.fatt .column { flex: 1 1 0; min-width: 54px; height: 100%; display: flex; flex-direction: column; justify-content: flex-end; border-radius: 4px 4px 0 0 }
.fatt button.column { border: 0; padding: 0 }
.fatt .column > div, .fatt .column > span.marks { display: flex; gap: 2px; align-items: flex-end; justify-content: center; flex: 1 }
.fatt .column i { width: 24px; border-radius: 4px 4px 0 0; background: var(--in); min-height: 2px }
.fatt .column small { text-align: center; font-size: 13px; font-variant-numeric: tabular-nums }
.fatt .column-names { display: flex; gap: 6px; overflow: hidden }
.fatt .column-names span { flex: 1 1 0; min-width: 54px; text-align: center; font-size: 13px; color: var(--muted) }
.fatt .legend { display: flex; gap: 18px; font-size: 14px; margin-bottom: 8px }
.fatt .legend i { display: inline-block; width: 12px; height: 12px; border-radius: 3px; background: var(--in); margin-right: 6px }
.fatt .legend i.out { background: var(--out) }

.fatt details { border-bottom: 1px solid var(--line) }
.fatt summary { display: flex; justify-content: space-between; gap: 12px; padding: 14px 4px; cursor: pointer; font-weight: 600 }
.fatt summary > span:first-child { overflow-wrap: anywhere }
.fatt summary > .num { flex: none }
.fatt .pair { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 18px }
.fatt .drop { border: 2px dashed var(--line); border-radius: 8px; padding: 22px; margin-bottom: 18px }
.fatt .skipped td:nth-child(n+2) :is(input, select):not([type=checkbox]) { opacity: .5 }
.fatt .recurring td:nth-child(3), .fatt .recurring td:nth-child(4) { width: 130px }
.fatt .recurring td:nth-child(1), .fatt .recurring td:nth-child(5) { width: 100px }
.fatt .transactions td:nth-child(3) { width: 240px }
.fatt .review td:nth-child(4) { width: 120px }
.fatt .review td:nth-child(6) { width: 230px }
.fatt .planned { display: grid; grid-template-columns: 52px minmax(0, 1fr) 120px 160px 44px; gap: 8px; align-items: end; margin-bottom: 10px }
.fatt .planned button { padding: 0 }
.fatt .planned input[type=checkbox] { display: block; margin: 9px 0 }

.fatt dialog { color: var(--ink); background: var(--bg); border: 1px solid var(--line); border-radius: 10px; width: min(820px, 94vw); max-height: 90vh; overflow: auto; padding: 22px }
.fatt dialog::backdrop { background: #000a }
.fatt #tip { position: fixed; z-index: 9; pointer-events: none; background: var(--ink); color: var(--bg); padding: 8px 11px; border-radius: 6px; font-size: 14px; max-width: 270px; white-space: pre-line }

.fatt #manuale { width: min(860px, 96vw); height: 92vh; max-height: 92vh; padding: 0; overflow: hidden }
.fatt #manuale[open] { display: flex; flex-direction: column }
.fatt .manual-head { padding: 16px 20px 12px; border-bottom: 1px solid var(--line); background: var(--panel) }
.fatt .manual-head input { font-size: 18px }
.fatt .manual-text { overflow: auto; padding: 4px 24px 40px; flex: 1; overscroll-behavior: contain }
.fatt .manual-text > * { max-width: 720px }
.fatt .manual-text h2 { font-size: 24px; margin: 34px 0 10px; scroll-margin-top: 12px }
.fatt .manual-text h3 { font-size: 18px; margin: 26px 0 8px; scroll-margin-top: 12px }
.fatt .manual-text li { margin: 5px 0 }
.fatt .manual-text img { max-width: 100%; height: auto; border: 1px solid var(--line); border-radius: 8px }
.fatt .manual-text td:first-child { min-width: 150px }
.fatt .manual-text .here { outline: 3px solid var(--blue); outline-offset: 6px; border-radius: 4px }
.fatt .manual-results { overflow: auto; max-height: 46vh; background: var(--bg); border-bottom: 2px solid var(--blue) }
.fatt .manual-results button { display: block; width: 100%; text-align: left; border: 0; border-bottom: 1px solid var(--line); border-radius: 0; padding: 10px 24px }
.fatt .manual-results button:hover, .fatt .manual-results button:focus-visible { background: var(--panel) }
.fatt .manual-results p { padding: 4px 24px }
.fatt .manual-results mark { background: #ffda6a; color: #212529; border-radius: 3px; padding: 0 1px }

@media (max-width: 800px) {
    .fatt .tiles { grid-template-columns: repeat(2, minmax(0, 1fr)) }
    .fatt .charts { grid-template-columns: minmax(0, 1fr) }
}
@media (max-width: 700px) {
    .fatt .fields { grid-template-columns: repeat(2, minmax(0, 1fr)) }
    .fatt .stack thead { display: none }
    .fatt .stack tr { display: grid; padding-block: 10px; border-bottom: 1px solid var(--line) }
    .fatt .stack td { display: flow-root; border: 0; padding: 3px 0 3px 8em; text-align: start; overflow-wrap: anywhere }
    .fatt .stack td::before { content: attr(data-label); float: left; width: 7.5em; margin-left: -8em; color: var(--muted) }
    .fatt .stack td:empty { display: none }
    .fatt .recurring td, .fatt .transactions td, .fatt .review td { width: auto !important }
    .fatt .detail .inline, .fatt .detail td { max-width: 100% }
    .fatt .detail .num { white-space: normal }
    .fatt .planned { grid-template-columns: 52px 1fr 44px; border-bottom: 1px solid var(--line); padding-bottom: 12px }
    .fatt .planned label:nth-child(2) { grid-column: 2 / -1 }
    .fatt .planned label:nth-child(3), .fatt .planned label:nth-child(4) { grid-column: 1 / 3 }
    .fatt .planned button { grid-column: 3 }
}
@media (prefers-reduced-motion: reduce) { .fatt * { animation: none !important; transition: none !important } }
</style>
