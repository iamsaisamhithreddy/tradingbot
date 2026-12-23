<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"/>
<meta name="viewport" content="width=device-width, initial-scale=1.0"/>
<title>Multi-Chart Terminal</title>
<script src="https://unpkg.com/lightweight-charts@3.8.0/dist/lightweight-charts.standalone.production.js"></script>
<link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;600;700&family=Syne:wght@400;700;800&display=swap" rel="stylesheet"/>
<style>
:root {
  --bg:#0a0c0f; --surface:#111418; --border:#1e2530; --border2:#2a3340;
  --accent:#00e5a0; --accent2:#0090ff; --up:#00c896; --down:#ff4d6a;
  --alert:#ffb703; --text:#e2e8f0; --muted:#5a6a7e;
  --mono:'JetBrains Mono',monospace; --display:'Syne',sans-serif;
}
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
body{background:var(--bg);color:var(--text);font-family:var(--mono);height:100vh;overflow:hidden;display:flex;flex-direction:column}

/* HEADER */
.header{display:flex;align-items:center;justify-content:space-between;padding:8px 16px;background:var(--surface);border-bottom:1px solid var(--border);gap:12px;flex-shrink:0;height:48px}
.logo{font-family:var(--display);font-size:16px;font-weight:800;color:var(--accent);letter-spacing:-.5px;white-space:nowrap}
.logo span{color:var(--muted);font-weight:400}
.header-controls{display:flex;align-items:center;gap:10px}
.pair-add-btn{display:flex;align-items:center;gap:6px;padding:5px 12px;background:transparent;border:1px solid var(--border2);border-radius:5px;color:var(--muted);font-family:var(--mono);font-size:11px;cursor:pointer;transition:all .15s}
.pair-add-btn:hover{border-color:var(--accent);color:var(--accent)}
.intervals,.layout-btns{display:flex;gap:3px}
.iv-btn,.layout-btn{padding:4px 9px;background:transparent;border:1px solid var(--border2);border-radius:4px;color:var(--muted);font-family:var(--mono);font-size:11px;cursor:pointer;transition:all .15s}
.iv-btn:hover{border-color:var(--accent);color:var(--accent)}
.iv-btn.active{background:var(--accent);border-color:var(--accent);color:#000;font-weight:700}
.layout-btn:hover{border-color:var(--accent2);color:var(--accent2)}
.layout-btn.active{background:var(--accent2);border-color:var(--accent2);color:#fff;font-weight:700}

/* WORKSPACE */
.workspace{display:flex;flex:1;overflow:hidden}
.grid-area{flex:1;overflow:hidden}
.chart-grid{display:grid;width:100%;height:100%;gap:1px;background:var(--border)}
.layout-1x1{grid-template-columns:1fr;grid-template-rows:1fr}
.layout-1x2{grid-template-columns:1fr 1fr;grid-template-rows:1fr}
.layout-2x2{grid-template-columns:1fr 1fr;grid-template-rows:1fr 1fr}
.layout-2x3{grid-template-columns:1fr 1fr 1fr;grid-template-rows:1fr 1fr}
.layout-3x3{grid-template-columns:1fr 1fr 1fr;grid-template-rows:1fr 1fr 1fr}

/* CHART CELL */
.chart-cell{position:relative;background:var(--bg);overflow:hidden;min-height:80px;border:1.5px solid transparent;transition:border .15s}
.chart-cell:hover{border-color:var(--border2)}
.cell-header{position:absolute;top:0;left:0;right:0;z-index:10;display:flex;align-items:center;padding:5px 8px;background:rgba(10,12,15,.85);backdrop-filter:blur(4px);border-bottom:1px solid var(--border);pointer-events:none;gap:6px}
.cell-pair{font-size:11px;font-weight:700;color:var(--text)}
.cell-price{font-size:11px;font-weight:600;transition:color .3s}
.cell-price.up{color:var(--up)}.cell-price.down{color:var(--down)}
.cell-change{font-size:9px;padding:1px 5px;border-radius:3px}
.cell-change.up{color:var(--up);background:rgba(0,200,150,.12)}.cell-change.down{color:var(--down);background:rgba(255,77,106,.12)}
.cell-iv-badge{font-size:9px;color:var(--muted);padding:1px 5px;border:1px solid var(--border2);border-radius:3px;margin-left:auto}
.cell-actions{position:absolute;top:5px;right:6px;z-index:20;display:flex;align-items:center;gap:4px;opacity:0;transition:opacity .15s}
.chart-cell:hover .cell-actions{opacity:1}
.cell-btn{width:22px;height:22px;border-radius:3px;border:1px solid var(--border2);background:rgba(17,20,24,.9);color:var(--muted);cursor:pointer;display:flex;align-items:center;justify-content:center;font-size:11px;transition:all .15s;pointer-events:all}
.cell-btn:hover{border-color:var(--accent);color:var(--accent)}
.cell-btn.expand-btn{border-color:rgba(0,229,160,.4);color:var(--accent);font-size:13px}
.cell-btn.expand-btn:hover{background:rgba(0,229,160,.12)}
.cell-btn.close-btn:hover{border-color:var(--down);color:var(--down)}
.cell-chart{width:100%;height:100%;padding-top:30px}
.cell-status{position:absolute;bottom:6px;left:8px;z-index:10;display:flex;align-items:center;gap:4px;font-size:9px;color:var(--muted);pointer-events:none}
.dot{width:5px;height:5px;border-radius:50%;background:var(--muted)}
.dot.live{background:var(--accent);animation:pulse 2s infinite}
@keyframes pulse{0%,100%{opacity:1}50%{opacity:.3}}
.ohlc-box{position:absolute;top:36px;left:8px;z-index:15;background:rgba(10,12,15,.92);backdrop-filter:blur(6px);border:1px solid var(--border2);border-radius:5px;padding:7px 10px;font-size:10px;line-height:1.8;pointer-events:none;display:none;min-width:180px}
.ohlc-box .ohlc-time{color:var(--muted);font-size:9px;margin-bottom:3px}
.ohlc-row{display:flex;justify-content:space-between;gap:12px}
.ohlc-lbl{color:var(--muted)}.ohlc-val{font-weight:600}
.ohlc-val.up{color:var(--up)}.ohlc-val.down{color:var(--down)}
.candle-timer-badge{position:absolute;bottom:6px;right:6px;z-index:10;background:rgba(10,12,15,.85);border:1px solid var(--border2);color:var(--accent2);padding:3px 7px;border-radius:3px;font-size:10px;font-weight:700;pointer-events:none}

/* TV SIDEBAR */
.tv-sidebar{width:0;overflow:hidden;background:var(--surface);border-left:1px solid var(--border);transition:width .3s ease;display:flex;flex-direction:column;flex-shrink:0}
.tv-sidebar.open{width:480px}
.tv-header{display:flex;align-items:center;justify-content:space-between;padding:8px 12px;border-bottom:1px solid var(--border);flex-shrink:0;height:36px}
.tv-header-label{font-size:10px;color:var(--accent2);text-transform:uppercase;letter-spacing:1px;font-weight:700}
.tv-close-btn{background:none;border:none;color:var(--muted);cursor:pointer;font-size:14px;padding:2px 6px;border-radius:3px}
.tv-close-btn:hover{color:var(--down)}
.tv-pair-label{font-size:11px;color:var(--text);font-weight:600}
.tv-iframe-wrap{flex:1;overflow:hidden;position:relative}
.tv-iframe-wrap iframe{width:100%;height:100%;border:none}
.tv-loading{position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:10px;background:var(--bg);transition:opacity .3s}
.tv-loading.hidden{opacity:0;pointer-events:none}
.spinner{width:28px;height:28px;border:2px solid var(--border2);border-top-color:var(--accent2);border-radius:50%;animation:spin .7s linear infinite}
@keyframes spin{to{transform:rotate(360deg)}}
.tv-loading-text{font-size:10px;color:var(--muted)}

/* FULLSCREEN OVERLAY */
#fullscreen-overlay{display:none;position:fixed;top:48px;left:0;right:0;bottom:0;z-index:500;background:var(--bg);flex-direction:row}
#fullscreen-overlay.open{display:flex}
#fs-chart-wrap{flex:1;position:relative;border-right:1px solid var(--border);overflow:hidden;min-width:0;display:flex;flex-direction:column}
#fs-topbar{position:absolute;top:0;left:0;right:0;z-index:20;display:flex;align-items:center;gap:10px;padding:6px 10px;background:rgba(10,12,15,.92);backdrop-filter:blur(6px);border-bottom:1px solid var(--border);height:44px}
#fs-pair-label{font-size:13px;font-weight:700;color:var(--text)}
#fs-price{font-size:13px;font-weight:700}
#fs-price.up{color:var(--up)}#fs-price.down{color:var(--down)}
#fs-change{font-size:11px;padding:2px 6px;border-radius:3px}
#fs-change.up{color:var(--up);background:rgba(0,200,150,.12)}
#fs-change.down{color:var(--down);background:rgba(255,77,106,.12)}
.fs-topbar-btn{background:transparent;border:1px solid var(--border2);color:var(--muted);cursor:pointer;border-radius:4px;padding:3px 9px;font-family:var(--mono);font-size:11px;transition:all .15s;white-space:nowrap}
.fs-topbar-btn:hover{border-color:var(--accent);color:var(--accent)}
.fs-topbar-btn.active{border-color:#a78bfa;color:#a78bfa;background:rgba(167,139,250,.1)}
#fs-close-btn:hover{border-color:var(--down)!important;color:var(--down)!important}

/* CANDLE CLOCK */
#fs-candle-clock{display:flex;align-items:center;gap:10px;padding:0 12px;border-left:1px solid var(--border2);border-right:1px solid var(--border2)}
.clock-ring{position:relative;width:38px;height:38px;flex-shrink:0}
.clock-ring svg{transform:rotate(-90deg)}
.clock-ring-bg{fill:none;stroke:var(--border2);stroke-width:3.5}
.clock-ring-fill{fill:none;stroke-width:3.5;stroke-linecap:round;stroke-dasharray:100.5;stroke-dashoffset:0;transition:stroke-dashoffset 1s linear,stroke .5s}
.clock-center{position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;justify-content:center}
.clock-mm{font-size:12px;font-weight:800;line-height:1;font-family:var(--display)}
.clock-ss{font-size:8px;font-weight:600;line-height:1;color:var(--muted)}
.clock-meta{display:flex;flex-direction:column;gap:1px}
.clock-label{font-size:9px;color:var(--muted);text-transform:uppercase;letter-spacing:1px}
.clock-interval-txt{font-size:11px;font-weight:700;color:var(--text)}
.clk-green .clock-ring-fill{stroke:var(--accent)}.clk-green .clock-mm{color:var(--accent)}
.clk-orange .clock-ring-fill{stroke:#ffb703}.clk-orange .clock-mm{color:#ffb703}
.clk-red .clock-ring-fill{stroke:var(--down)}.clk-red .clock-mm{color:var(--down)}

/* FS INNER CHART AREA */
#fs-chart-inner{display:flex;flex-direction:column;flex:1;margin-top:44px;overflow:hidden;min-height:0}
#fs-chart-container{flex:1;min-height:0;width:100%}

/* RSI PANEL */
#fs-rsi-panel{height:160px;flex-shrink:0;border-top:2px solid var(--border2);position:relative;background:var(--bg);overflow:hidden;display:none}
#fs-rsi-panel.rsi-open{display:block}
#fs-rsi-container{width:100%;height:100%;padding-top:24px}
#fs-rsi-header{position:absolute;top:0;left:0;right:0;z-index:10;display:flex;align-items:center;gap:8px;padding:3px 10px;background:rgba(10,12,15,.85);border-bottom:1px solid var(--border);height:24px}
.rsi-badge{font-size:10px;font-weight:700;color:#a78bfa}
.rsi-period-badge{font-size:9px;color:var(--muted);border:1px solid var(--border2);border-radius:3px;padding:1px 5px}
#rsi-live-val{font-size:11px;font-weight:700}
#rsi-live-val.ob{color:var(--down)}#rsi-live-val.os{color:var(--up)}#rsi-live-val.mid{color:var(--text)}
.rsi-level-hint{font-size:9px;color:#333;margin-left:4px}
#rsi-settings-btn{margin-left:auto;background:transparent;border:1px solid var(--border2);color:var(--muted);cursor:pointer;border-radius:3px;padding:1px 7px;font-family:var(--mono);font-size:9px;transition:all .15s;pointer-events:all}
#rsi-settings-btn:hover{border-color:var(--accent2);color:var(--accent2)}

/* RSI SETTINGS */
#rsi-settings-dialog{
  display:none;position:fixed;z-index:900;
  top:140px;left:calc(50% - 150px);
  background:var(--surface);border:1px solid var(--border2);
  border-radius:10px;width:300px;
  box-shadow:0 20px 60px rgba(0,0,0,.8);
}
#rsi-settings-dialog.dlg-open{display:block}
#rsi-dlg-titlebar{
  display:flex;align-items:center;justify-content:space-between;
  padding:10px 14px;background:rgba(255,255,255,.04);
  border-bottom:1px solid var(--border2);border-radius:10px 10px 0 0;
  cursor:grab;
}
#rsi-dlg-titlebar:active{cursor:grabbing}
.dlg-title{font-size:12px;font-weight:700;color:var(--text);letter-spacing:.5px}
.dlg-title-sub{font-size:10px;color:var(--muted);font-weight:400;margin-left:6px}
.dlg-close-btn{background:none;border:none;color:var(--muted);cursor:pointer;font-size:18px;line-height:1;padding:0 2px;transition:color .15s}
.dlg-close-btn:hover{color:var(--down)}
#rsi-dlg-body{padding:16px 14px;display:flex;flex-direction:column;gap:12px}
.dlg-section{font-size:9px;text-transform:uppercase;letter-spacing:1.5px;color:var(--muted);margin-bottom:-4px}
.dlg-row{display:flex;align-items:center;justify-content:space-between;gap:12px}
.dlg-label{font-size:12px;color:var(--text);display:flex;align-items:center;gap:8px}
.swatch{width:10px;height:10px;border-radius:50%;flex-shrink:0}
.swatch-purple{background:#a78bfa}
.swatch-yellow{background:#eab308}
.swatch-red{background:var(--down)}
.swatch-green{background:var(--up)}
.dlg-input{
  width:76px;background:var(--bg);border:1px solid var(--border2);
  border-radius:5px;color:var(--text);font-family:var(--mono);
  font-size:12px;padding:6px 8px;outline:none;text-align:center;
  transition:border-color .15s;
}
.dlg-input:focus{border-color:var(--accent2)}
.dlg-divider{height:1px;background:var(--border)}
#rsi-dlg-footer{
  padding:10px 14px;border-top:1px solid var(--border);
  display:flex;gap:8px;justify-content:flex-end;border-radius:0 0 10px 10px;
}
.dlg-btn{padding:5px 16px;border-radius:5px;font-family:var(--mono);font-size:11px;font-weight:700;cursor:pointer;transition:all .15s;border:1px solid var(--border2);background:transparent;color:var(--muted)}
.dlg-btn:hover{border-color:var(--muted);color:var(--text)}
.dlg-btn.primary{background:var(--accent2);border-color:var(--accent2);color:#fff}
.dlg-btn.primary:hover{background:#0080ee}

/* FS OHLC */
#fs-ohlc{position:absolute;top:50px;left:8px;z-index:15;background:rgba(10,12,15,.92);backdrop-filter:blur(6px);border:1px solid var(--border2);border-radius:5px;padding:7px 10px;font-size:10px;line-height:1.8;pointer-events:none;display:none;min-width:180px}
#fs-ohlc .ohlc-time{color:var(--muted);font-size:9px;margin-bottom:3px}

/* FS TV */
#fs-resizer{width:4px;cursor:col-resize;background:var(--border);flex-shrink:0;transition:background .15s}
#fs-resizer:hover,#fs-resizer.dragging{background:var(--accent)}
#fs-tv-wrap{width:42%;position:relative;overflow:hidden;min-width:200px;flex-shrink:0}
#fs-tv-iframe{width:100%;height:100%;border:none;display:block}
#fs-tv-loading{position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:10px;background:var(--bg);transition:opacity .3s}
#fs-tv-loading.hidden{opacity:0;pointer-events:none}
#fs-tv-label{position:absolute;top:6px;left:10px;z-index:5;font-size:10px;color:var(--accent2);text-transform:uppercase;letter-spacing:1px;font-weight:700;pointer-events:none}

/* MODAL */
.modal-overlay{position:fixed;inset:0;background:rgba(0,0,0,.7);display:none;align-items:center;justify-content:center;z-index:600;backdrop-filter:blur(4px)}
.modal-overlay.open{display:flex}
.modal{background:var(--surface);border:1px solid var(--border2);border-radius:10px;padding:20px;min-width:320px;max-width:90vw}
.modal-title{font-size:13px;font-weight:700;color:var(--text);margin-bottom:14px}
.modal-search{width:100%;background:var(--bg);border:1px solid var(--border2);border-radius:5px;color:var(--text);font-family:var(--mono);font-size:12px;padding:7px 10px;outline:none;margin-bottom:10px}
.modal-search:focus{border-color:var(--accent)}
.modal-pairs{display:grid;grid-template-columns:1fr 1fr 1fr;gap:5px;max-height:260px;overflow-y:auto}
.modal-pair-btn{padding:6px 8px;background:var(--bg);border:1px solid var(--border2);border-radius:4px;color:var(--muted);font-family:var(--mono);font-size:10px;cursor:pointer;text-align:center;transition:all .15s}
.modal-pair-btn:hover{border-color:var(--accent);color:var(--accent)}
.modal-pair-btn.selected{border-color:var(--accent);color:var(--accent);background:rgba(0,229,160,.08)}
.modal-actions{display:flex;justify-content:flex-end;gap:8px;margin-top:14px}
.modal-btn{padding:6px 14px;border-radius:4px;font-family:var(--mono);font-size:11px;cursor:pointer;border:1px solid var(--border2);color:var(--muted);background:transparent}
.modal-btn.primary{background:var(--accent);border-color:var(--accent);color:#000;font-weight:700}

/* ═══════════════ DRAWING TOOLS (Live Chart) ═══════════════ */
#fs-chart-wrap #fs-chart-inner{position:relative;margin-left:44px}
#fs-ohlc{left:52px}
#dt-toolbar{position:absolute;left:0;top:44px;bottom:0;width:44px;z-index:22;background:var(--surface);border-right:1px solid var(--border);display:flex;flex-direction:column;align-items:center;padding:6px 0;gap:2px;overflow-y:auto;overflow-x:hidden;scrollbar-width:none}
#dt-toolbar::-webkit-scrollbar{display:none}
.dt-btn{width:34px;height:32px;flex-shrink:0;display:flex;align-items:center;justify-content:center;background:transparent;border:1px solid transparent;border-radius:5px;color:var(--muted);cursor:pointer;transition:all .15s;padding:0}
.dt-btn:hover{color:var(--accent);border-color:var(--border2)}
.dt-btn.active{color:#000;background:var(--accent);border-color:var(--accent)}
.dt-btn.on{color:var(--accent2);background:rgba(0,144,255,.12);border-color:var(--accent2)}
.dt-btn.dim{opacity:.35}
.dt-btn svg{width:20px;height:20px;pointer-events:none}
.dt-group{display:flex;align-items:center;width:42px;flex-shrink:0}
.dt-group .dt-btn{width:28px;border-radius:5px 0 0 5px}
.dt-caret{width:13px;height:32px;display:flex;align-items:center;justify-content:center;background:transparent;border:1px solid transparent;border-left:none;border-radius:0 5px 5px 0;color:var(--muted);cursor:pointer;padding:0;font-size:7px;line-height:1}
.dt-caret:hover{color:var(--accent);border-color:var(--border2)}
.dt-group.open .dt-caret{color:var(--accent);background:rgba(0,229,160,.1)}
.dt-sep{width:26px;height:1px;background:var(--border2);margin:4px 0;flex-shrink:0}
.dt-flyout{display:none;position:absolute;left:46px;z-index:40;min-width:250px;background:var(--surface);border:1px solid var(--border2);border-radius:8px;box-shadow:0 12px 40px rgba(0,0,0,.7);padding:6px 0}
.dt-flyout.open{display:block}
.dt-fly-head{font-size:9px;letter-spacing:1.5px;text-transform:uppercase;color:var(--muted);padding:6px 12px 4px}
.dt-fly-item{display:flex;align-items:center;gap:10px;padding:6px 12px;font-size:11px;color:var(--text);cursor:pointer;user-select:none}
.dt-fly-item:hover{background:rgba(255,255,255,.05)}
.dt-fly-item.sel{color:var(--accent)}
.dt-fly-item svg{width:18px;height:18px;flex-shrink:0}
.dt-fly-item .k{margin-left:auto;color:var(--muted);font-size:10px}
#fs-chart-container.dt-cur-draw,#fs-chart-container.dt-cur-draw *{cursor:crosshair!important}
#fs-chart-container.dt-cur-ptr,#fs-chart-container.dt-cur-ptr *{cursor:pointer!important}
#fs-chart-container.dt-cur-move,#fs-chart-container.dt-cur-move *{cursor:move!important}
#dt-props{display:none;position:absolute;top:52px;left:50%;transform:translateX(-50%);z-index:25;max-width:calc(100% - 140px);flex-wrap:wrap;align-items:center;gap:8px 10px;padding:6px 10px;background:var(--surface);border:1px solid var(--border2);border-radius:8px;box-shadow:0 10px 30px rgba(0,0,0,.6);font-size:11px;color:var(--text)}
#dt-props .dt-title{font-size:10px;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:1px;white-space:nowrap}
#dt-props input[type=color]{width:26px;height:22px;padding:0;border:1px solid var(--border2);border-radius:4px;background:var(--bg);cursor:pointer}
.dt-sw{display:flex;gap:4px}
.dt-sw i{width:14px;height:14px;border-radius:50%;cursor:pointer;border:1px solid var(--border2);display:block}
.dt-sw i.cur{outline:2px solid var(--text);outline-offset:1px}
.dt-seg{display:flex;border:1px solid var(--border2);border-radius:5px;overflow:hidden}
.dt-seg button{background:transparent;border:none;border-right:1px solid var(--border2);color:var(--muted);font-family:var(--mono);font-size:10px;padding:4px 8px;cursor:pointer;min-width:26px}
.dt-seg button:last-child{border-right:none}
.dt-seg button:hover{color:var(--accent)}
.dt-seg button.cur{background:rgba(0,229,160,.14);color:var(--accent)}
.dt-seg svg{width:30px;height:10px;display:block;margin:auto}
#dt-props .dt-text{width:150px;background:var(--bg);border:1px solid var(--border2);border-radius:4px;color:var(--text);font-family:var(--mono);font-size:11px;padding:4px 7px;outline:none}
#dt-props .dt-text:focus{border-color:var(--accent2)}
#dt-props select{background:var(--bg);border:1px solid var(--border2);border-radius:4px;color:var(--text);font-family:var(--mono);font-size:11px;padding:3px 4px;outline:none}
#dt-del{background:transparent;border:1px solid var(--border2);border-radius:4px;color:var(--muted);cursor:pointer;padding:3px 7px;display:flex;align-items:center}
#dt-del:hover{border-color:var(--down);color:var(--down)}
#dt-del svg{width:15px;height:15px}
#dt-toast{position:absolute;left:50%;bottom:34px;transform:translateX(-50%);z-index:30;background:rgba(17,20,24,.96);border:1px solid var(--border2);border-radius:6px;padding:6px 12px;font-size:11px;color:var(--text);pointer-events:none;opacity:0;transition:opacity .2s;white-space:nowrap}
#dt-toast.show{opacity:1}
.dt-text-input{position:absolute;z-index:30;background:rgba(10,12,15,.95);border:1px solid var(--accent2);border-radius:3px;font-family:var(--mono);outline:none;padding:3px 5px;min-width:120px}

::-webkit-scrollbar{width:3px}
::-webkit-scrollbar-track{background:var(--bg)}
::-webkit-scrollbar-thumb{background:var(--border2);border-radius:2px}
</style>
</head>
<body>

<div class="header">
  <div class="logo">CHART<span>TERMINAL</span></div>
  <div class="header-controls">
    <div class="layout-btns" id="layout-btns">
      <button class="layout-btn" data-layout="1x1" title="1 chart">▣</button>
      <button class="layout-btn" data-layout="1x2" title="2 charts">⊞</button>
      <button class="layout-btn active" data-layout="2x2" title="4 charts">⊟</button>
      <button class="layout-btn" data-layout="2x3" title="6 charts">⊠</button>
      <button class="layout-btn" data-layout="3x3" title="9 charts">⊡</button>
    </div>
    <div style="width:1px;height:20px;background:var(--border2)"></div>
    <div class="intervals" id="global-intervals">
      <button class="iv-btn active" data-limit="4000" data-tv="5" data-label="M5">M5</button>
      <button class="iv-btn" data-limit="500" data-tv="60" data-label="1H">1H</button>
      <button class="iv-btn" data-limit="200" data-tv="240" data-label="4H">4H</button>
    </div>
    <div style="width:1px;height:20px;background:var(--border2)"></div>
    <button class="pair-add-btn" id="add-pair-btn">＋ Add Pair</button>
    <div style="display:flex;align-items:center;gap:6px;font-size:10px;color:var(--muted)">
      ⏱ <span id="header-timer" style="color:var(--accent);font-weight:700">--:--</span>
    </div>
  </div>
</div>

<div class="workspace" id="workspace">
  <div class="grid-area" id="grid-area">
    <div class="chart-grid layout-2x2" id="chart-grid"></div>
  </div>
  <div class="tv-sidebar" id="tv-sidebar">
    <div class="tv-header">
      <span class="tv-header-label">📺 TradingView</span>
      <span class="tv-pair-label" id="tv-pair-label">—</span>
      <button class="tv-close-btn" id="tv-close-btn">✕</button>
    </div>
    <div class="tv-iframe-wrap">
      <iframe id="tv-iframe" src="" title="TradingView"></iframe>
      <div class="tv-loading" id="tv-loading">
        <div class="spinner"></div>
        <div class="tv-loading-text">Loading TradingView...</div>
      </div>
    </div>
  </div>
</div>

<!-- FULLSCREEN OVERLAY -->
<div id="fullscreen-overlay">
  <div id="fs-chart-wrap">
    <div id="fs-topbar">
      <span id="fs-pair-label">—</span>
      <span id="fs-price">—</span>
      <span id="fs-change">—</span>

      <!-- CANDLE CLOCK -->
      <div id="fs-candle-clock" class="clk-green">
        <div class="clock-ring">
          <svg width="38" height="38" viewBox="0 0 38 38">
            <circle class="clock-ring-bg" cx="19" cy="19" r="16"/>
            <circle class="clock-ring-fill" id="clock-ring-fill" cx="19" cy="19" r="16"/>
          </svg>
          <div class="clock-center">
            <span class="clock-mm" id="clock-mm">05</span>
            <span class="clock-ss" id="clock-ss">00</span>
          </div>
        </div>
        <div class="clock-meta">
          <span class="clock-label">Candle closes</span>
          <span class="clock-interval-txt" id="clock-interval-txt">M5</span>
        </div>
      </div>

      <button class="fs-topbar-btn" id="rsi-toggle-btn">RSI</button>
      <button class="fs-topbar-btn" id="fs-close-btn" style="margin-left:auto">✕ Exit</button>
    </div>

    <div id="fs-chart-inner">
      <div id="fs-chart-container"></div>
      <div id="fs-rsi-panel">
        <div id="fs-rsi-header">
          <span class="rsi-badge">RSI</span>
          <span class="rsi-period-badge" id="rsi-period-badge">14/14</span>
          <span id="rsi-live-val" class="mid">RSI:—</span>
          <span id="rsi-ma-val" style="font-size:11px;font-weight:700;color:#eab308;margin-left:4px">MA:—</span>
          <span class="rsi-level-hint">▸70 OB &nbsp; ▾30 OS</span>
          <button id="rsi-settings-btn">⚙ Settings</button>
        </div>
        <div id="fs-rsi-container"></div>
        <div id="rsi-settings-popup" style="display:none"></div>
      </div>
    </div>

    <div id="fs-ohlc">
      <div class="ohlc-time" id="fs-ohlc-time">—</div>
      <div class="ohlc-row"><span class="ohlc-lbl">O</span><span class="ohlc-val" id="fs-ohlc-o">—</span></div>
      <div class="ohlc-row"><span class="ohlc-lbl">H</span><span class="ohlc-val up" id="fs-ohlc-h">—</span></div>
      <div class="ohlc-row"><span class="ohlc-lbl">L</span><span class="ohlc-val down" id="fs-ohlc-l">—</span></div>
      <div class="ohlc-row"><span class="ohlc-lbl">C</span><span class="ohlc-val" id="fs-ohlc-c">—</span></div>
    </div>
  </div>

  <div id="fs-resizer"></div>

  <div id="fs-tv-wrap">
    <div id="fs-tv-label">📺 TRADINGVIEW</div>
    <iframe id="fs-tv-iframe" src="" title="TradingView"></iframe>
    <div id="fs-tv-loading">
      <div class="spinner"></div>
      <div class="tv-loading-text">Loading TradingView...</div>
    </div>
  </div>
</div>

<!-- RSI SETTINGS DIALOG (draggable) -->
<div id="rsi-settings-dialog">
  <div id="rsi-dlg-titlebar">
    <span class="dlg-title">RSI Settings <span class="dlg-title-sub">drag to move</span></span>
    <button class="dlg-close-btn" id="rsi-dlg-close">×</button>
  </div>
  <div id="rsi-dlg-body">
    <span class="dlg-section">RSI</span>
    <div class="dlg-row">
      <span class="dlg-label"><span class="swatch swatch-purple"></span>RSI Length</span>
      <input class="dlg-input" id="rsi-len-input" type="number" value="14" min="2" max="200"/>
    </div>
    <div class="dlg-divider"></div>
    <span class="dlg-section">RSI-based MA</span>
    <div class="dlg-row">
      <span class="dlg-label"><span class="swatch swatch-yellow"></span>MA Length</span>
      <input class="dlg-input" id="rsi-ma-input" type="number" value="14" min="1" max="200"/>
    </div>
    <div class="dlg-divider"></div>
    <span class="dlg-section">Levels</span>
    <div class="dlg-row">
      <span class="dlg-label"><span class="swatch swatch-red"></span>Overbought</span>
      <input class="dlg-input" id="rsi-ob-input" type="number" value="70" min="50" max="99"/>
    </div>
    <div class="dlg-row">
      <span class="dlg-label"><span class="swatch swatch-green"></span>Oversold</span>
      <input class="dlg-input" id="rsi-os-input" type="number" value="30" min="1" max="50"/>
    </div>
  </div>
  <div id="rsi-dlg-footer">
    <button class="dlg-btn" id="rsi-dlg-cancel">Cancel</button>
    <button class="dlg-btn primary" id="rsi-apply-btn">Apply</button>
  </div>
</div>

<script>
// ── DRAGGABLE RSI DIALOG ─────────────────────
(function(){
  const dlg  = document.getElementById('rsi-settings-dialog');
  const bar  = document.getElementById('rsi-dlg-titlebar');
  let dragging=false, ox=0, oy=0, startL=0, startT=0;

  bar.addEventListener('mousedown', e=>{
    dragging=true;
    ox=e.clientX; oy=e.clientY;
    const r=dlg.getBoundingClientRect();
    startL=r.left; startT=r.top;
    dlg.style.transform='none';
    dlg.style.left=startL+'px'; dlg.style.top=startT+'px';
    document.body.style.userSelect='none';
  });
  document.addEventListener('mousemove', e=>{
    if(!dragging) return;
    const dx=e.clientX-ox, dy=e.clientY-oy;
    dlg.style.left=Math.max(0,startL+dx)+'px';
    dlg.style.top= Math.max(0,startT+dy)+'px';
  });
  document.addEventListener('mouseup',()=>{ if(!dragging)return; dragging=false; document.body.style.userSelect=''; });

  bar.addEventListener('touchstart',e=>{
    const t=e.touches[0];
    ox=t.clientX; oy=t.clientY;
    const r=dlg.getBoundingClientRect();
    startL=r.left; startT=r.top;
    dlg.style.transform='none';
    dlg.style.left=startL+'px'; dlg.style.top=startT+'px';
  },{passive:true});
  document.addEventListener('touchmove',e=>{
    if(!e.target.closest('#rsi-dlg-titlebar')) return;
    const t=e.touches[0];
    dlg.style.left=Math.max(0,startL+(t.clientX-ox))+'px';
    dlg.style.top= Math.max(0,startT+(t.clientY-oy))+'px';
  },{passive:true});
})();
</script>

<div class="modal-overlay" id="modal-overlay">
  <div class="modal">
    <div class="modal-title">Add Chart Pair</div>
    <input class="modal-search" id="modal-search" placeholder="Search... EUR, GBP, BTC" type="text"/>
    <div class="modal-pairs" id="modal-pairs"></div>
    <div class="modal-actions">
      <button class="modal-btn" id="modal-cancel">Cancel</button>
      <button class="modal-btn primary" id="modal-add">Add Selected</button>
    </div>
  </div>
</div>

<script>
// ═══════════════════════════════════════
// CONFIG
// ═══════════════════════════════════════
const POLL_MS = 5000;

const ALL_PAIRS = [
  'BTC/USD','ETH/USD','LTC/USD',
  'AUD/CAD','AUD/CHF','AUD/JPY','AUD/USD','CAD/JPY','CHF/JPY',
  'EUR/AUD','EUR/CAD','EUR/CHF','EUR/GBP','EUR/JPY','EUR/USD',
  'GBP/AUD','GBP/CAD','GBP/CHF','GBP/JPY','GBP/USD',
  'USD/CAD','USD/CHF','USD/JPY','XAU/USD','XAG/USD','WTI/USD'
];

// ═══════════════════════════════════════
// READ ?symbol= FROM URL
// ═══════════════════════════════════════
function getURLSymbol() {
  const params = new URLSearchParams(window.location.search);
  const raw    = params.get('symbol'); // e.g. "USDCHF"
  if (!raw) return null;
  // Try to match against ALL_PAIRS (with slash) — e.g. USDCHF → USD/CHF
  const upper = raw.toUpperCase();
  // Direct match with slash
  if (ALL_PAIRS.includes(upper)) return upper;
  // Try inserting slash at position 3
  const withSlash = upper.slice(0,3) + '/' + upper.slice(3);
  if (ALL_PAIRS.includes(withSlash)) return withSlash;
  // Return as-is with slash if 6 chars
  if (upper.length === 6) return withSlash;
  return null;
}

const URL_SYMBOL = getURLSymbol(); // e.g. "USD/CHF" or null

let activePairs     = URL_SYMBOL ? [URL_SYMBOL] : ['AUD/CAD','EUR/USD','GBP/JPY','USD/JPY'];
let currentInterval = { limit:4000, tv:'5', label:'M5' };
let currentLayout   = '2x2';
let focusedPair     = null;
let tvOpenPair      = null;
const pairState     = {};

// ═══════════════════════════════════════
// HEADER TIMER
// ═══════════════════════════════════════
function updateHeaderTimer() {
  const ms   = parseInt(currentInterval.tv) * 60000;
  const now  = Date.now();
  const diff = Math.max(0, Math.ceil(now/ms)*ms - now);
  const m    = Math.floor((diff%3600000)/60000);
  const s    = Math.floor((diff%60000)/1000);
  const el   = document.getElementById('header-timer');
  if (el) el.textContent = String(m).padStart(2,'0')+':'+String(s).padStart(2,'0');
}
setInterval(updateHeaderTimer, 1000);
updateHeaderTimer();

// ═══════════════════════════════════════
// CANDLE CLOCK
// ═══════════════════════════════════════
const CIRC = 2 * Math.PI * 16;

function tickCandleClock() {
  const ms       = parseInt(currentInterval.tv) * 60000;
  const totalSec = ms / 1000;
  const now      = Date.now();
  const diff     = Math.max(0, Math.ceil(now/ms)*ms - now);
  const diffSec  = Math.ceil(diff/1000);
  const m = Math.floor(diffSec/60);
  const s = diffSec % 60;
  const progress = diffSec / totalSec;
  const offset   = CIRC * (1 - progress);

  const ringEl = document.getElementById('clock-ring-fill');
  const mmEl   = document.getElementById('clock-mm');
  const ssEl   = document.getElementById('clock-ss');
  const wrap   = document.getElementById('fs-candle-clock');
  if (!ringEl) return;

  ringEl.style.strokeDashoffset = offset;
  mmEl.textContent = String(m).padStart(2,'0');
  ssEl.textContent = String(s).padStart(2,'0');
  wrap.className   = progress > 0.4 ? 'clk-green' : progress > 0.15 ? 'clk-orange' : 'clk-red';
  ringEl.style.filter = diffSec <= 30 ? 'drop-shadow(0 0 3px currentColor)' : '';
}
setInterval(tickCandleClock, 1000);
tickCandleClock();

function updateClockLabel() {
  const el = document.getElementById('clock-interval-txt');
  if (el) el.textContent = currentInterval.label;
}

// ═══════════════════════════════════════
// STATE
// ═══════════════════════════════════════
function ensurePairState(sym) {
  if (!pairState[sym]) pairState[sym] = { chart:null, series:null, allCandles:[], latestTime:0, pollTimer:null };
  return pairState[sym];
}
function idKey(sym) { return sym.replace('/','_'); }

// ═══════════════════════════════════════
// BUILD GRID
// ═══════════════════════════════════════
function buildGrid() {
  const grid = document.getElementById('chart-grid');
  grid.className = 'chart-grid layout-' + currentLayout;

  const max = getMaxCells(currentLayout);
  while (activePairs.length > max) activePairs.pop();

  grid.querySelectorAll('.chart-cell').forEach(cell => {
    if (!activePairs.includes(cell.dataset.symbol)) {
      destroyCell(cell.dataset.symbol);
      cell.remove();
    }
  });

  activePairs.forEach(sym => {
    if (!grid.querySelector(`.chart-cell[data-symbol="${sym}"]`)) {
      const cell = createCellEl(sym);
      grid.appendChild(cell);
      requestAnimationFrame(() => initCellChart(sym));
    }
  });

  setTimeout(resizeAllCharts, 50);
}

function getMaxCells(layout) {
  return {'1x1':1,'1x2':2,'2x2':4,'2x3':6,'3x3':9}[layout] || 4;
}

function createCellEl(sym) {
  const k   = idKey(sym);
  const div = document.createElement('div');
  div.className    = 'chart-cell';
  div.dataset.symbol = sym;
  div.innerHTML = `
    <div class="cell-header">
      <span class="cell-pair">${sym}</span>
      <span class="cell-price" id="price-${k}">—</span>
      <span class="cell-change" id="change-${k}">—</span>
      <span class="cell-iv-badge" id="iv-${k}">${currentInterval.label}</span>
    </div>
    <div class="cell-actions">
      <button class="cell-btn" title="TradingView" onclick="event.stopPropagation();openTV('${sym}')">📺</button>
      <button class="cell-btn expand-btn" title="Fullscreen + TV" onclick="event.stopPropagation();openFSOverlay('${sym}')">⛶</button>
      <button class="cell-btn close-btn" title="Remove" onclick="event.stopPropagation();removePair('${sym}')">✕</button>
    </div>
    <div class="cell-chart" id="cell-chart-${k}"></div>
    <div class="ohlc-box" id="ohlc-${k}">
      <div class="ohlc-time" id="ohlc-time-${k}">—</div>
      <div class="ohlc-row"><span class="ohlc-lbl">O</span><span class="ohlc-val" id="ohlc-o-${k}">—</span></div>
      <div class="ohlc-row"><span class="ohlc-lbl">H</span><span class="ohlc-val up" id="ohlc-h-${k}">—</span></div>
      <div class="ohlc-row"><span class="ohlc-lbl">L</span><span class="ohlc-val down" id="ohlc-l-${k}">—</span></div>
      <div class="ohlc-row"><span class="ohlc-lbl">C</span><span class="ohlc-val" id="ohlc-c-${k}">—</span></div>
    </div>
    <div class="candle-timer-badge" id="ctimer-${k}">⏱ --:--</div>
    <div class="cell-status">
      <div class="dot" id="dot-${k}"></div>
      <span id="status-${k}" style="font-size:9px;color:var(--muted)">Loading...</span>
    </div>`;
  return div;
}

// ═══════════════════════════════════════
// CELL CHART
// ═══════════════════════════════════════
function initCellChart(sym) {
  const k   = idKey(sym);
  const el  = document.getElementById('cell-chart-' + k);
  if (!el) return;
  const st  = ensurePairState(sym);
  if (st.chart) { st.chart.remove(); st.chart = null; }

  st.chart = LightweightCharts.createChart(el, {
    width: el.clientWidth, height: el.clientHeight,
    layout:{ backgroundColor:'#0a0c0f', textColor:'#5a6a7e' },
    grid:{ vertLines:{ color:'#1e2530' }, horzLines:{ color:'#1e2530' } },
    crosshair:{ mode: LightweightCharts.CrosshairMode.Normal },
    localization:{ timeFormatter: t => fmtTime(t) },
    timeScale:{ borderColor:'#1e2530', timeVisible:true, secondsVisible:false, tickMarkFormatter:(t,tp) => tp<3?fmtDate(t):fmtTime(t) },
    rightPriceScale:{ borderColor:'#1e2530' },
    handleScroll:true, handleScale:true,
  });

  st.series = st.chart.addCandlestickSeries({
    upColor:'#00c896', downColor:'#ff4d6a',
    borderUpColor:'#00c896', borderDownColor:'#ff4d6a',
    wickUpColor:'#00c896', wickDownColor:'#ff4d6a',
    priceFormat:{ type:'custom', formatter: p => p.toFixed(5) },
  });

  const ohlcBox = document.getElementById('ohlc-'+k);
  st.chart.subscribeCrosshairMove(param => {
    if (!param.time || !param.seriesPrices?.size) { ohlcBox && (ohlcBox.style.display='none'); return; }
    const d = param.seriesPrices.get(st.series);
    if (!d || !ohlcBox) return;
    ohlcBox.style.display = 'block';
    document.getElementById('ohlc-time-'+k).textContent = fmtDateTime(param.time);
    document.getElementById('ohlc-o-'+k).textContent = d.open.toFixed(5);
    document.getElementById('ohlc-h-'+k).textContent = d.high.toFixed(5);
    document.getElementById('ohlc-l-'+k).textContent = d.low.toFixed(5);
    const cc = document.getElementById('ohlc-c-'+k);
    if (cc) { cc.textContent=d.close.toFixed(5); cc.className='ohlc-val '+(d.close>=d.open?'up':'down'); }
  });

  new ResizeObserver(() => { if(st.chart) st.chart.applyOptions({width:el.clientWidth,height:el.clientHeight}); }).observe(el);
  fetchFull(sym);
}

// ═══════════════════════════════════════
// TIME HELPERS
// ═══════════════════════════════════════
function toDate(t) { return typeof t==='object' ? new Date(t.year,t.month-1,t.day) : new Date(t*1000); }
function fmtTime(t) { return toDate(t).toLocaleTimeString('en-IN',{hour:'2-digit',minute:'2-digit',hour12:false,timeZone:'Asia/Kolkata'}); }
function fmtDate(t) { return toDate(t).toLocaleDateString('en-IN',{day:'numeric',month:'short',timeZone:'Asia/Kolkata'}); }
function fmtDateTime(t) { return fmtDate(t) + ' • ' + fmtTime(t) + ' IST'; }

// ═══════════════════════════════════════
// DATA FETCH (GRID)
// ═══════════════════════════════════════
async function fetchFull(sym) {
  const st = ensurePairState(sym);
  stopPolling(sym);
  setDot(sym,'loading');
  try {
    const r = await fetch(`fetch_live_data.php?symbol=${encodeURIComponent(sym)}&mode=full&limit=${currentInterval.limit}&_=${Date.now()}`);
    if (!r.ok) throw new Error('HTTP '+r.status);
    const d = await r.json();
    if (d.error) throw new Error(d.error);
    st.allCandles = d.candlesticks || [];
    st.latestTime = st.allCandles.length>=2 ? st.allCandles[st.allCandles.length-2].time : 0;
    st.series.setData(st.allCandles);
    setMarkers(sym);
    zoomToLast(sym,80);
    updateCellPrice(sym);
    setDot(sym,'live');
    startPolling(sym);
  } catch(e) { setDot(sym,'error'); setTimeout(()=>fetchFull(sym),5000); }
}

async function fetchDelta(sym) {
  const st = ensurePairState(sym);
  try {
    const r = await fetch(`fetch_live_data.php?symbol=${encodeURIComponent(sym)}&mode=delta&since=${st.latestTime}&_=${Date.now()}`);
    if (!r.ok) throw new Error('HTTP '+r.status);
    const d = await r.json();
    if (d.error) throw new Error(d.error);
    if (Array.isArray(d.candles) && d.candles.length) {
      d.candles.forEach(c => {
        const i = st.allCandles.findIndex(x=>x.time===c.time);
        if (i>=0) st.allCandles[i]=c; else st.allCandles.push(c);
        st.series.update(c);
      });
      setMarkers(sym);
      if (st.allCandles.length>=2) st.latestTime = st.allCandles[st.allCandles.length-2].time;
      updateCellPrice(sym);
    }
    setDot(sym,'live');
  } catch(e) { setDot(sym,'error'); }
}

function startPolling(sym) { const st=ensurePairState(sym); stopPolling(sym); st.pollTimer=setInterval(()=>fetchDelta(sym),POLL_MS); }
function stopPolling(sym)  { const st=ensurePairState(sym); if(st.pollTimer){clearInterval(st.pollTimer);st.pollTimer=null;} }
function stopAllPolling()  { activePairs.forEach(stopPolling); }

function setMarkers(sym) {
  const st = ensurePairState(sym);
  if (!st.series) return;
  st.series.setMarkers(st.allCandles.filter(c=>c.alert).map(c=>({
    time:c.time,
    position: c.alert_dir===1?'belowBar':'aboveBar',
    color:    c.alert_dir===1?'#00c896':c.alert_dir===-1?'#ff4d6a':'#ffb703',
    shape:    c.alert_dir===1?'arrowUp':'arrowDown',
    text:     c.alert_dir===1?'BUY':c.alert_dir===-1?'SELL':'ALERT',
  })));
}

// ═══════════════════════════════════════
// UI HELPERS
// ═══════════════════════════════════════
function updateCellPrice(sym) {
  const st = ensurePairState(sym), k = idKey(sym), cs = st.allCandles;
  if (!cs.length) return;
  const last=cs[cs.length-1], prev=cs[cs.length-2]||last;
  const ch=last.close-prev.close, pct=prev.close?(ch/prev.close*100):0, up=ch>=0;
  const pe=document.getElementById('price-'+k), ce=document.getElementById('change-'+k);
  if(pe){pe.textContent=last.close.toFixed(5);pe.className='cell-price '+(up?'up':'down');}
  if(ce){ce.textContent=(up?'+':'')+pct.toFixed(2)+'%';ce.className='cell-change '+(up?'up':'down');}
}

function zoomToLast(sym,n) {
  const st=ensurePairState(sym); if(!st.chart||!st.allCandles.length) return;
  const total=st.allCandles.length;
  if(total>n) st.chart.timeScale().setVisibleLogicalRange({from:total-n,to:total-1});
  else st.chart.timeScale().fitContent();
}

function setDot(sym,type) {
  const k=idKey(sym), dot=document.getElementById('dot-'+k), stat=document.getElementById('status-'+k);
  if(!dot) return;
  dot.className='dot '+(type==='live'?'live':'');
  if(stat) stat.textContent=type==='live'?'LIVE':type==='error'?'ERR':'Loading...';
}

function resizeAllCharts() {
  activePairs.forEach(sym=>{
    const st=ensurePairState(sym), el=document.getElementById('cell-chart-'+idKey(sym));
    if(st.chart&&el) st.chart.applyOptions({width:el.clientWidth,height:el.clientHeight});
  });
}

// ═══════════════════════════════════════
// FULLSCREEN OVERLAY
// ═══════════════════════════════════════
let fsChart=null, fsSeries=null, fsSymbol=null, fsPollTimer=null;
let fsAllCandles=[], fsLatestTime=0;

function openFSOverlay(sym) {
  closeFSOverlay();
  focusedPair = sym;

  document.getElementById('fullscreen-overlay').classList.add('open');
  document.getElementById('fs-pair-label').textContent = sym;
  document.getElementById('fs-price').textContent = '—';
  document.getElementById('fs-change').textContent = '—';
  tickCandleClock();

  initFSChart(sym);

  if (!rsiOpen) {
    rsiOpen = true;
    document.getElementById('fs-rsi-panel').classList.add('rsi-open');
    document.getElementById('rsi-toggle-btn').classList.add('active');
    if (!rsiChart) initRSIChart();
  }

  const tvSym = sym.replace('/','');
  const tvUrl = `https://s.tradingview.com/widgetembed/?frameElementId=tv_fs&symbol=FX:${tvSym}&interval=${currentInterval.tv}&hidesidetoolbar=1&symboledit=0&saveimage=1&toolbarbg=0a0c0f&studies=%5B%5D&theme=dark&style=1&timezone=Asia%2FKolkata`;
  const iframe  = document.getElementById('fs-tv-iframe');
  const loading = document.getElementById('fs-tv-loading');
  loading.classList.remove('hidden');
  iframe.onload = () => loading.classList.add('hidden');
  iframe.src = tvUrl;
}

function closeFSOverlay() {
  if (!focusedPair) return;
  focusedPair = null;
  fsSymbol    = null;

  try { if (window.DT) DT.detach(); } catch(e) { console.error('[drawtools] detach', e); }
  if (fsPollTimer) { clearInterval(fsPollTimer); fsPollTimer=null; }
  if (fsChart)     { fsChart.remove(); fsChart=null; fsSeries=null; }
  destroyRSIChart();
  fsAllCandles=[]; fsLatestTime=0;

  document.getElementById('fs-tv-iframe').src='';
  document.getElementById('fs-tv-loading').classList.remove('hidden');
  document.getElementById('fullscreen-overlay').classList.remove('open');
}

function initFSChart(sym) {
  fsSymbol = sym;
  if (fsChart) { fsChart.remove(); fsChart=null; fsSeries=null; }
  fsAllCandles=[]; fsLatestTime=0;

  const el = document.getElementById('fs-chart-container');
  fsChart = LightweightCharts.createChart(el, {
    width:el.clientWidth, height:el.clientHeight,
    layout:{ backgroundColor:'#0a0c0f', textColor:'#5a6a7e' },
    grid:{ vertLines:{color:'#1e2530'}, horzLines:{color:'#1e2530'} },
    crosshair:{ mode:LightweightCharts.CrosshairMode.Normal },
    localization:{ timeFormatter:t=>fmtTime(t) },
    timeScale:{ borderColor:'#1e2530', timeVisible:true, secondsVisible:false, tickMarkFormatter:(t,tp)=>tp<3?fmtDate(t):fmtTime(t) },
    rightPriceScale:{ borderColor:'#1e2530' },
    handleScroll:true, handleScale:true,
  });

  fsSeries = fsChart.addCandlestickSeries({
    upColor:'#00c896', downColor:'#ff4d6a',
    borderUpColor:'#00c896', borderDownColor:'#ff4d6a',
    wickUpColor:'#00c896', wickDownColor:'#ff4d6a',
    priceFormat:{ type:'custom', formatter:p=>p.toFixed(5) },
  });

  try { if (window.DT) DT.attach(sym); } catch(e) { console.error('[drawtools] attach', e); }

  fsChart.subscribeCrosshairMove(param => {
    const box = document.getElementById('fs-ohlc');

    if (!syncingXhair && rsiChart && rsiSeries) {
      syncingXhair = true;
      if (param.time !== undefined) {
        const t = normalizeTime(param.time);
        const rsiVal = rsiTimeMap.get(t);
        if (rsiVal !== undefined) {
          rsiChart.setCrosshairPosition(rsiVal, t, rsiSeries);
        } else {
          rsiChart.clearCrosshairPosition();
        }
        const rsiEl = document.getElementById('rsi-live-val');
        if (rsiEl && rsiVal !== undefined) {
          rsiEl.textContent = 'RSI:' + rsiVal.toFixed(1);
          rsiEl.className = rsiVal >= rsiOB ? 'ob' : rsiVal <= rsiOS ? 'os' : 'mid';
        }
        const maVal = (() => {
          if (!rsiMaDataCache.length) return undefined;
          const entry = rsiMaDataCache.find(d => d.time === t);
          return entry ? entry.value : undefined;
        })();
        const maEl = document.getElementById('rsi-ma-val');
        if (maEl && maVal !== undefined) maEl.textContent = 'MA:' + maVal.toFixed(1);
      } else {
        rsiChart.clearCrosshairPosition();
      }
      clearXhairSync();
    }

    if (!param.time||!param.seriesPrices?.size) { box.style.display='none'; return; }
    const d = param.seriesPrices.get(fsSeries);
    if (!d) return;
    box.style.display='block';
    document.getElementById('fs-ohlc-time').textContent = fmtDateTime(param.time);
    document.getElementById('fs-ohlc-o').textContent = d.open.toFixed(5);
    document.getElementById('fs-ohlc-h').textContent = d.high.toFixed(5);
    document.getElementById('fs-ohlc-l').textContent = d.low.toFixed(5);
    const cc=document.getElementById('fs-ohlc-c');
    if(cc){cc.textContent=d.close.toFixed(5);cc.className='ohlc-val '+(d.close>=d.open?'up':'down');}
  });

  new ResizeObserver(()=>{ if(fsChart){const e=document.getElementById('fs-chart-container');fsChart.applyOptions({width:e.clientWidth,height:e.clientHeight});} }).observe(el);
  fetchFSFull(sym);
}

async function fetchFSFull(sym) {
  if (fsSymbol!==sym) return;
  if (fsPollTimer) { clearInterval(fsPollTimer); fsPollTimer=null; }
  try {
    const r = await fetch(`fetch_live_data.php?symbol=${encodeURIComponent(sym)}&mode=full&limit=${currentInterval.limit}&_=${Date.now()}`);
    if (!r.ok) throw new Error('HTTP '+r.status);
    const d = await r.json();
    if (d.error) throw new Error(d.error);
    if (fsSymbol!==sym) return;
    fsAllCandles = d.candlesticks||[];
    fsLatestTime = fsAllCandles.length>=2 ? fsAllCandles[fsAllCandles.length-2].time : 0;
    fsSeries.setData(fsAllCandles);
    setFSMarkers();
    const tot=fsAllCandles.length;
    if(tot>80) fsChart.timeScale().setVisibleLogicalRange({from:tot-80,to:tot-1});
    else fsChart.timeScale().fitContent();
    updateFSPrice();
    if (rsiOpen) renderRSI();
    fsPollTimer = setInterval(()=>fetchFSDelta(sym), POLL_MS);
  } catch(e) { setTimeout(()=>fetchFSFull(sym),5000); }
}

async function fetchFSDelta(sym) {
  if (fsSymbol!==sym) return;
  try {
    const r = await fetch(`fetch_live_data.php?symbol=${encodeURIComponent(sym)}&mode=delta&since=${fsLatestTime}&_=${Date.now()}`);
    if (!r.ok) throw new Error('HTTP '+r.status);
    const d = await r.json();
    if (d.error||fsSymbol!==sym) return;
    if (Array.isArray(d.candles)&&d.candles.length) {
      d.candles.forEach(c=>{
        const i=fsAllCandles.findIndex(x=>x.time===c.time);
        if(i>=0) fsAllCandles[i]=c; else fsAllCandles.push(c);
        fsSeries.update(c);
      });
      setFSMarkers();
      if(fsAllCandles.length>=2) fsLatestTime=fsAllCandles[fsAllCandles.length-2].time;
      updateFSPrice();
      if(rsiOpen) renderRSI();
    }
  } catch(e) {}
}

function setFSMarkers() {
  if (!fsSeries) return;
  fsSeries.setMarkers(fsAllCandles.filter(c=>c.alert).map(c=>({
    time:c.time,
    position:c.alert_dir===1?'belowBar':'aboveBar',
    color:c.alert_dir===1?'#00c896':c.alert_dir===-1?'#ff4d6a':'#ffb703',
    shape:c.alert_dir===1?'arrowUp':'arrowDown',
    text:c.alert_dir===1?'BUY':c.alert_dir===-1?'SELL':'ALERT',
  })));
}

function updateFSPrice() {
  if (!fsAllCandles.length) return;
  const last=fsAllCandles[fsAllCandles.length-1], prev=fsAllCandles[fsAllCandles.length-2]||last;
  const ch=last.close-prev.close, pct=prev.close?(ch/prev.close*100):0, up=ch>=0;
  const pe=document.getElementById('fs-price'), ce=document.getElementById('fs-change');
  pe.textContent=last.close.toFixed(5); pe.className=up?'up':'down';
  ce.textContent=(up?'+':'')+pct.toFixed(2)+'%'; ce.className=up?'up':'down';
}

// ═══════════════════════════════════════
// RSI
// ═══════════════════════════════════════
let rsiOpen=false, rsiChart=null, rsiSeries=null, rsiMaSeries=null, rsiOBLine=null, rsiOSLine=null, rsiMidLine=null;
let rsiPeriod=14, rsiOB=70, rsiOS=30, rsiMaPeriod=14;
let rsiDataCache=[], rsiMaDataCache=[];
let rsiTimeMap=new Map();
let candleTimeMap=new Map();
let syncingXhair=false;
let syncingRange=false;
let _fsSyncHandler=null;
let _xhairRaf=null;
function clearXhairSync() {
  if (_xhairRaf) cancelAnimationFrame(_xhairRaf);
  _xhairRaf = requestAnimationFrame(() => { syncingXhair=false; _xhairRaf=null; });
}

function normalizeTime(t) {
  if (typeof t === 'number') return t;
  if (t && typeof t === 'object' && t.year) return Date.UTC(t.year, t.month-1, t.day)/1000;
  return 0;
}

function calcRSI(candles, period) {
  const out=[]; if(candles.length<period+1) return out;
  let ag=0, al=0;
  for(let i=1;i<=period;i++){
    const d=candles[i].close-candles[i-1].close;
    if(d>0) ag+=d; else al+=Math.abs(d);
  }
  ag/=period; al/=period;
  out.push({time:candles[period].time, value:parseFloat((al===0?100:100-100/(1+ag/al)).toFixed(2))});
  for(let i=period+1;i<candles.length;i++){
    const d=candles[i].close-candles[i-1].close;
    const g=d>0?d:0, l=d<0?-d:0;
    ag=(ag*(period-1)+g)/period;
    al=(al*(period-1)+l)/period;
    out.push({time:candles[i].time, value:parseFloat((al===0?100:100-100/(1+ag/al)).toFixed(2))});
  }
  return out;
}

function calcSMAofRSI(rsiData, maPeriod) {
  const out=[];
  for(let i=maPeriod-1;i<rsiData.length;i++){
    let sum=0;
    for(let j=i-maPeriod+1;j<=i;j++) sum+=rsiData[j].value;
    out.push({time:rsiData[i].time, value:parseFloat((sum/maPeriod).toFixed(2))});
  }
  return out;
}

function initRSIChart() {
  destroyRSIChart();
  const el = document.getElementById('fs-rsi-container');
  if (!el) return;

  rsiChart = LightweightCharts.createChart(el, {
    width:el.clientWidth, height:el.clientHeight,
    layout:{ backgroundColor:'#0a0c0f', textColor:'#5a6a7e' },
    grid:{ vertLines:{color:'#1a1f28'}, horzLines:{color:'#1a1f28'} },
    crosshair:{ mode:LightweightCharts.CrosshairMode.Normal },
    rightPriceScale:{ borderColor:'#1e2530', scaleMargins:{top:0.05,bottom:0.05} },
    timeScale:{ borderColor:'#1e2530', timeVisible:false, secondsVisible:false, visible:false },
    localization:{ timeFormatter:t=>fmtTime(t) },
    handleScroll:true, handleScale:true,
  });

  rsiSeries  = rsiChart.addLineSeries({ color:'#a78bfa', lineWidth:1.5, priceFormat:{type:'custom',formatter:v=>v.toFixed(1)}, lastValueVisible:true, priceLineVisible:false });
  rsiMaSeries= rsiChart.addLineSeries({ color:'#eab308', lineWidth:1.5, priceFormat:{type:'custom',formatter:v=>v.toFixed(1)}, lastValueVisible:true, priceLineVisible:false });
  rsiOBLine  = rsiChart.addLineSeries({ color:'rgba(255,77,106,.5)', lineWidth:1, lineStyle:LightweightCharts.LineStyle.Dashed, lastValueVisible:false, priceLineVisible:false, crosshairMarkerVisible:false });
  rsiOSLine  = rsiChart.addLineSeries({ color:'rgba(0,200,150,.5)',  lineWidth:1, lineStyle:LightweightCharts.LineStyle.Dashed, lastValueVisible:false, priceLineVisible:false, crosshairMarkerVisible:false });
  rsiMidLine = rsiChart.addLineSeries({ color:'rgba(90,106,126,.3)', lineWidth:1, lineStyle:LightweightCharts.LineStyle.Dotted, lastValueVisible:false, priceLineVisible:false, crosshairMarkerVisible:false });

  _fsSyncHandler = (range) => {
    if (syncingRange || !range || !rsiChart) return;
    syncingRange = true;
    rsiChart.timeScale().setVisibleLogicalRange({
      from: range.from - rsiPeriod,
      to:   range.to   - rsiPeriod,
    });
    syncingRange = false;
  };
  fsChart.timeScale().subscribeVisibleLogicalRangeChange(_fsSyncHandler);

  rsiChart.timeScale().subscribeVisibleLogicalRangeChange((range) => {
    if (syncingRange || !range || !fsChart) return;
    syncingRange = true;
    fsChart.timeScale().setVisibleLogicalRange({
      from: range.from + rsiPeriod,
      to:   range.to   + rsiPeriod,
    });
    syncingRange = false;
  });

  rsiChart.subscribeCrosshairMove(param => {
    if (syncingXhair || !fsChart || !fsSeries) return;
    syncingXhair = true;
    if (param.time !== undefined) {
      const t = normalizeTime(param.time);
      const closeVal = candleTimeMap.get(t);
      if (closeVal !== undefined) {
        fsChart.setCrosshairPosition(closeVal, t, fsSeries);
        const box = document.getElementById('fs-ohlc');
        const candle = fsAllCandles.find(c => c.time === t);
        if (candle && box) {
          box.style.display = 'block';
          document.getElementById('fs-ohlc-time').textContent = fmtDateTime(t);
          document.getElementById('fs-ohlc-o').textContent = candle.open.toFixed(5);
          document.getElementById('fs-ohlc-h').textContent = candle.high.toFixed(5);
          document.getElementById('fs-ohlc-l').textContent = candle.low.toFixed(5);
          const cc = document.getElementById('fs-ohlc-c');
          if (cc) { cc.textContent = candle.close.toFixed(5); cc.className = 'ohlc-val ' + (candle.close >= candle.open ? 'up' : 'down'); }
        }
        const rsiEntry = rsiDataCache.find(d => d.time === t);
        if (rsiEntry) {
          const rsiEl = document.getElementById('rsi-live-val');
          if (rsiEl) { rsiEl.textContent = 'RSI:' + rsiEntry.value.toFixed(1); rsiEl.className = rsiEntry.value >= rsiOB ? 'ob' : rsiEntry.value <= rsiOS ? 'os' : 'mid'; }
        }
        const maEntry = rsiMaDataCache.find(d => d.time === t);
        if (maEntry) {
          const maEl = document.getElementById('rsi-ma-val');
          if (maEl) maEl.textContent = 'MA:' + maEntry.value.toFixed(1);
        }
      } else {
        fsChart.clearCrosshairPosition();
      }
    } else {
      fsChart.clearCrosshairPosition();
      document.getElementById('fs-ohlc').style.display = 'none';
    }
    clearXhairSync();
  });

  new ResizeObserver(()=>{ if(rsiChart){const e=document.getElementById('fs-rsi-container');rsiChart.applyOptions({width:e.clientWidth,height:e.clientHeight});} }).observe(el);
}

function destroyRSIChart() {
  if (_fsSyncHandler && fsChart) {
    fsChart.timeScale().unsubscribeVisibleLogicalRangeChange(_fsSyncHandler);
    _fsSyncHandler = null;
  }
  if(rsiChart){rsiChart.remove();rsiChart=null;rsiSeries=null;rsiMaSeries=null;rsiOBLine=null;rsiOSLine=null;rsiMidLine=null;}
}

function renderRSI() {
  if (!rsiSeries||!fsAllCandles.length) return;
  rsiDataCache = calcRSI(fsAllCandles, rsiPeriod);
  rsiSeries.setData(rsiDataCache);

  rsiTimeMap.clear();
  rsiDataCache.forEach(d => rsiTimeMap.set(d.time, d.value));
  candleTimeMap.clear();
  fsAllCandles.forEach(c => candleTimeMap.set(c.time, c.close));

  rsiMaDataCache = [];
  if (rsiMaSeries && rsiDataCache.length) {
    rsiMaDataCache = calcSMAofRSI(rsiDataCache, rsiMaPeriod);
    rsiMaSeries.setData(rsiMaDataCache);
    const maEl = document.getElementById('rsi-ma-val');
    if (maEl && rsiMaDataCache.length) maEl.textContent = 'MA:'+rsiMaDataCache[rsiMaDataCache.length-1].value.toFixed(1);
  }

  if (rsiDataCache.length<2) return;
  const f=rsiDataCache[0].time, l=rsiDataCache[rsiDataCache.length-1].time;
  const flat=(v)=>[{time:f,value:v},{time:l,value:v}];
  rsiOBLine.setData(flat(rsiOB));
  rsiOSLine.setData(flat(rsiOS));
  rsiMidLine.setData(flat(50));

  const live=rsiDataCache[rsiDataCache.length-1].value;
  const el=document.getElementById('rsi-live-val');
  if(el){el.textContent='RSI:'+live.toFixed(1);el.className=live>=rsiOB?'ob':live<=rsiOS?'os':'mid';}
  document.getElementById('rsi-period-badge').textContent=rsiPeriod+'/'+rsiMaPeriod;

  if (!syncingRange && fsChart && rsiChart) {
    const range = fsChart.timeScale().getVisibleLogicalRange();
    if (range) {
      syncingRange = true;
      rsiChart.timeScale().setVisibleLogicalRange({
        from: range.from - rsiPeriod,
        to:   range.to   - rsiPeriod,
      });
      syncingRange = false;
    }
  }
}

function toggleRSI() {
  rsiOpen = !rsiOpen;
  const panel = document.getElementById('fs-rsi-panel');
  const btn   = document.getElementById('rsi-toggle-btn');
  if (rsiOpen) {
    panel.classList.add('rsi-open');
    btn.classList.add('active');
    if (!rsiChart) initRSIChart();
    if (fsAllCandles.length) renderRSI();
    setTimeout(()=>{
      const cel=document.getElementById('fs-chart-container');
      if(fsChart&&cel) fsChart.applyOptions({width:cel.clientWidth,height:cel.clientHeight});
      const rel=document.getElementById('fs-rsi-container');
      if(rsiChart&&rel) rsiChart.applyOptions({width:rel.clientWidth,height:rel.clientHeight});
    },60);
  } else {
    panel.classList.remove('rsi-open');
    btn.classList.remove('active');
    setTimeout(()=>{
      const cel=document.getElementById('fs-chart-container');
      if(fsChart&&cel) fsChart.applyOptions({width:cel.clientWidth,height:cel.clientHeight});
    },60);
  }
}

document.getElementById('rsi-toggle-btn').addEventListener('click', toggleRSI);

document.getElementById('rsi-settings-btn').addEventListener('click', e=>{
  e.stopPropagation();
  document.getElementById('rsi-settings-dialog').classList.toggle('dlg-open');
});

document.getElementById('rsi-dlg-close').addEventListener('click', ()=>{
  document.getElementById('rsi-settings-dialog').classList.remove('dlg-open');
});
document.getElementById('rsi-dlg-cancel').addEventListener('click', ()=>{
  document.getElementById('rsi-settings-dialog').classList.remove('dlg-open');
});

document.getElementById('rsi-apply-btn').addEventListener('click', ()=>{
  rsiPeriod   = Math.max(2, parseInt(document.getElementById('rsi-len-input').value)||14);
  rsiOB       = Math.max(51,parseInt(document.getElementById('rsi-ob-input').value)||70);
  rsiOS       = Math.min(49,parseInt(document.getElementById('rsi-os-input').value)||30);
  rsiMaPeriod = Math.max(1, parseInt(document.getElementById('rsi-ma-input').value)||14);
  document.getElementById('rsi-settings-dialog').classList.remove('dlg-open');
  if (rsiOpen&&fsAllCandles.length) renderRSI();
});

// ═══════════════════════════════════════
// DRAG RESIZER
// ═══════════════════════════════════════
(function(){
  const resizer=document.getElementById('fs-resizer');
  const tvWrap=document.getElementById('fs-tv-wrap');
  let dragging=false, startX=0, startW=0;
  resizer.addEventListener('mousedown',e=>{dragging=true;startX=e.clientX;startW=tvWrap.offsetWidth;resizer.classList.add('dragging');document.body.style.cursor='col-resize';document.body.style.userSelect='none';});
  document.addEventListener('mousemove',e=>{
    if(!dragging) return;
    const newW=Math.min(Math.max(startW+(startX-e.clientX),200),window.innerWidth-300);
    tvWrap.style.width=newW+'px';
    const ce=document.getElementById('fs-chart-container');
    if(fsChart&&ce) fsChart.applyOptions({width:ce.clientWidth,height:ce.clientHeight});
  });
  document.addEventListener('mouseup',()=>{if(!dragging)return;dragging=false;resizer.classList.remove('dragging');document.body.style.cursor='';document.body.style.userSelect='';});
})();

// ═══════════════════════════════════════
// TV SIDEBAR
// ═══════════════════════════════════════
function openTV(sym) {
  tvOpenPair = sym;
  const tvSym = sym.replace('/','');
  document.getElementById('tv-pair-label').textContent = sym;
  const loading = document.getElementById('tv-loading');
  const iframe  = document.getElementById('tv-iframe');
  loading.classList.remove('hidden');
  document.getElementById('tv-sidebar').classList.add('open');
  const url=`https://s.tradingview.com/widgetembed/?frameElementId=tv_side&symbol=FX:${tvSym}&interval=${currentInterval.tv}&hidesidetoolbar=1&symboledit=0&saveimage=1&toolbarbg=111418&studies=%5B%5D&theme=dark&style=1&timezone=Asia%2FKolkata`;
  iframe.onload=()=>loading.classList.add('hidden');
  iframe.src=url;
  setTimeout(resizeAllCharts,400);
}

function closeTV() {
  tvOpenPair=null;
  document.getElementById('tv-sidebar').classList.remove('open');
  document.getElementById('tv-iframe').src='';
  setTimeout(resizeAllCharts,400);
}
document.getElementById('tv-close-btn').addEventListener('click',closeTV);

// ═══════════════════════════════════════
// REMOVE PAIR
// ═══════════════════════════════════════
function removePair(sym) {
  if (activePairs.length<=1) return;
  if (focusedPair===sym) closeFSOverlay();
  if (tvOpenPair===sym)  closeTV();
  destroyCell(sym);
  activePairs=activePairs.filter(s=>s!==sym);
  const c=document.querySelector(`.chart-cell[data-symbol="${sym}"]`);
  if(c) c.remove();
  setTimeout(resizeAllCharts,50);
}

function destroyCell(sym) {
  stopPolling(sym);
  const st=pairState[sym];
  if(st){if(st.chart){st.chart.remove();st.chart=null;}delete pairState[sym];}
}

// ═══════════════════════════════════════
// LAYOUT BUTTONS
// ═══════════════════════════════════════
document.getElementById('layout-btns').addEventListener('click',e=>{
  const btn=e.target.closest('.layout-btn');
  if(!btn) return;
  currentLayout=btn.dataset.layout;
  document.querySelectorAll('.layout-btn').forEach(b=>b.classList.remove('active'));
  btn.classList.add('active');
  closeFSOverlay();
  buildGrid();
});

// ═══════════════════════════════════════
// INTERVAL BUTTONS
// ═══════════════════════════════════════
document.getElementById('global-intervals').addEventListener('click',e=>{
  const btn=e.target.closest('.iv-btn');
  if(!btn) return;
  document.querySelectorAll('.iv-btn').forEach(b=>b.classList.remove('active'));
  btn.classList.add('active');
  currentInterval={limit:parseInt(btn.dataset.limit),tv:btn.dataset.tv,label:btn.dataset.label};
  activePairs.forEach(sym=>{
    const el=document.getElementById('iv-'+idKey(sym));
    if(el) el.textContent=currentInterval.label;
  });
  stopAllPolling();
  activePairs.forEach(sym=>{const st=ensurePairState(sym);st.allCandles=[];st.latestTime=0;fetchFull(sym);});
  updateClockLabel();
  tickCandleClock();
  if(tvOpenPair) openTV(tvOpenPair);
});

// ═══════════════════════════════════════
// ADD PAIR MODAL
// ═══════════════════════════════════════
let selectedModalPair=null;

function renderModalPairs(filter) {
  const c=document.getElementById('modal-pairs');
  const list=filter?ALL_PAIRS.filter(p=>p.toLowerCase().includes(filter.toLowerCase())):ALL_PAIRS;
  c.innerHTML=list.map(p=>`<button class="modal-pair-btn ${p===selectedModalPair?'selected':''}" data-pair="${p}" ${activePairs.includes(p)?'disabled style="opacity:.3;cursor:not-allowed"':''}>${p}</button>`).join('');
  c.querySelectorAll('.modal-pair-btn:not([disabled])').forEach(btn=>{
    btn.addEventListener('click',()=>{selectedModalPair=btn.dataset.pair;renderModalPairs(document.getElementById('modal-search').value);});
  });
}

document.getElementById('add-pair-btn').addEventListener('click',()=>{selectedModalPair=null;renderModalPairs('');document.getElementById('modal-overlay').classList.add('open');});
document.getElementById('modal-search').addEventListener('input',e=>renderModalPairs(e.target.value));
document.getElementById('modal-cancel').addEventListener('click',()=>document.getElementById('modal-overlay').classList.remove('open'));
document.getElementById('modal-overlay').addEventListener('click',e=>{if(e.target.id==='modal-overlay')document.getElementById('modal-overlay').classList.remove('open');});
document.getElementById('modal-add').addEventListener('click',()=>{
  if(!selectedModalPair) return;
  const max=getMaxCells(currentLayout);
  if(activePairs.length>=max){
    const layouts=['1x1','1x2','2x2','2x3','3x3'];
    const idx=layouts.indexOf(currentLayout);
    if(idx<layouts.length-1){currentLayout=layouts[idx+1];document.querySelectorAll('.layout-btn').forEach(b=>b.classList.toggle('active',b.dataset.layout===currentLayout));}
    else return;
  }
  activePairs.push(selectedModalPair);
  document.getElementById('modal-overlay').classList.remove('open');
  buildGrid();
});

// ═══════════════════════════════════════
// CLOSE / ESCAPE
// ═══════════════════════════════════════
document.getElementById('fs-close-btn').addEventListener('click',closeFSOverlay);
document.addEventListener('keydown',e=>{if(e.key==='Escape'){let used=false;try{used=!!(window.DT&&DT.onEscape());}catch(err){}if(!used)closeFSOverlay();}});

// ═══════════════════════════════════════
// VISIBILITY
// ═══════════════════════════════════════
document.addEventListener('visibilitychange',()=>{
  if(document.hidden) stopAllPolling();
  else activePairs.forEach(sym=>{fetchDelta(sym);startPolling(sym);});
});

window.addEventListener('resize',resizeAllCharts);

// ═══════════════════════════════════════
// BOOT
// ═══════════════════════════════════════
buildGrid();

// ✅ AUTO-OPEN FULLSCREEN IF ?symbol= IS IN URL
if (URL_SYMBOL) {
  // Wait for grid + chart to initialise before opening fullscreen
  setTimeout(() => {
    openFSOverlay(URL_SYMBOL);
  }, 800);
}
</script>

<script>
// ═══════════════════════════════════════════════════════════════
// DRAWING TOOLS — Live Chart (full-screen price chart only)
// Core  = pure logic (geometry, hit-testing, undo/redo, save/load, rendering)
// UI    = toolbar, settings popup, canvas overlay, mouse + keyboard wiring
// Drawings are stored as {time, price} anchors, never screen pixels.
// ═══════════════════════════════════════════════════════════════
/*DT-CORE-START*/
const DTCore = (function () {
  'use strict';

  const TYPES = {
    trendline: { n: 2, label: 'Trend line',      ext: 'both' },
    ray:       { n: 2, label: 'Ray',             ext: 'left' },
    info:      { n: 2, label: 'Info line',       ext: 'both' },
    extended:  { n: 2, label: 'Extended line',   ext: 'none' },
    hline:     { n: 1, label: 'Horizontal line', ext: 'none' },
    hray:      { n: 1, label: 'Horizontal ray',  ext: 'none' },
    vline:     { n: 1, label: 'Vertical line',   ext: 'none' },
    cross:     { n: 1, label: 'Cross line',      ext: 'none' },
    text:      { n: 1, label: 'Text',            ext: 'none' },
    dprange:   { n: 2, label: 'Date and price range', ext: 'none' },
    drange:    { n: 2, label: 'Date range',      ext: 'none' }
  };
  const DEFAULTS   = { color: '#0090ff', width: 2, style: 'solid' };
  const TEXT_COLOR = '#e2e8f0';
  const FONT       = "'JetBrains Mono',monospace";
  const HANDLE_R = 5, HANDLE_HIT = 9, MAGNET_PX = 40, MAX_HIST = 100, MIN_DRAW_PX = 3, KEY_PREFIX = 'lc_drawings_v1:';

  const clamp = (v, a, b) => Math.max(a, Math.min(b, v));
  const dist  = (x1, y1, x2, y2) => Math.hypot(x2 - x1, y2 - y1);
  const isHex = s => typeof s === 'string' && /^#[0-9a-f]{6}$/i.test(s);

  function distToSeg(px, py, x1, y1, x2, y2) {
    const dx = x2 - x1, dy = y2 - y1, l2 = dx * dx + dy * dy;
    if (l2 === 0) return dist(px, py, x1, y1);
    const t = clamp(((px - x1) * dx + (py - y1) * dy) / l2, 0, 1);
    return dist(px, py, x1 + t * dx, y1 + t * dy);
  }

  // Liang–Barsky: clip the parametric line a + t*(b-a), t in [t0,t1], to rect r. Returns [x1,y1,x2,y2] or null.
  function clipLine(ax, ay, bx, by, extL, extR, r) {
    const dx = bx - ax, dy = by - ay;
    if (dx === 0 && dy === 0) return null;
    let t0 = extL ? -1e5 : 0, t1 = extR ? 1e5 : 1;
    const p = [-dx, dx, -dy, dy], q = [ax - r.l, r.r - ax, ay - r.t, r.b - ay];
    for (let i = 0; i < 4; i++) {
      if (p[i] === 0) { if (q[i] < 0) return null; continue; }
      const t = q[i] / p[i];
      if (p[i] < 0) { if (t > t1) return null; if (t > t0) t0 = t; }
      else          { if (t < t0) return null; if (t < t1) t1 = t; }
    }
    return [ax + t0 * dx, ay + t0 * dy, ax + t1 * dx, ay + t1 * dy];
  }

  function fmtDur(s) {
    s = Math.abs(Math.round(s));
    const d = Math.floor(s / 86400), h = Math.floor((s % 86400) / 3600), m = Math.floor((s % 3600) / 60), a = [];
    if (d) a.push(d + 'd'); if (h) a.push(h + 'h'); if (m || !a.length) a.push(m + 'm');
    return a.join(' ');
  }
  function hexA(hex, a) {
    if (!isHex(hex)) return 'rgba(0,144,255,' + a + ')';
    const n = parseInt(hex.slice(1), 16);
    return 'rgba(' + (n >> 16) + ',' + ((n >> 8) & 255) + ',' + (n & 255) + ',' + a + ')';
  }
  function fmtVol(v) {
    return v >= 1e6 ? (v / 1e6).toFixed(2) + 'M' : v >= 1e3 ? (v / 1e3).toFixed(2) + 'K' : String(Math.round(v));
  }
  function contrast(hex) {
    if (!isHex(hex)) return '#fff';
    const n = parseInt(hex.slice(1), 16), r = n >> 16, g = (n >> 8) & 255, b = n & 255;
    return (0.299 * r + 0.587 * g + 0.114 * b) > 150 ? '#0a0c0f' : '#ffffff';
  }

  function create(host) {
    let sym = null, drawings = [], sel = null, tool = 'cursor';
    let pending = null, drag = null, ruler = null;
    let magnet = false, locked = false, hidden = false;
    let hist = [], hix = -1, G = null;

    const fmtP  = p => host.fmtPrice ? host.fmtPrice(p) : p.toFixed(5);
    const newId = () => 'd' + Date.now().toString(36) + Math.random().toString(36).slice(2, 7);
    const byId  = id => drawings.find(d => d.id === id) || null;
    const isDrawTool = t => t === 'ruler' || !!TYPES[t];

    try { const pr = host.loadPrefs && host.loadPrefs(); if (pr && pr.magnet) magnet = true; } catch (e) {}

    // ───────── geometry: time/price <-> screen ─────────
    // timeToCoordinate() only answers for exact candle times, so we locate any time as a fractional
    // candle index (interpolating between candles, extrapolating past the ends) and map the index
    // linearly using the first and last candle's real coordinates.
    function refreshG() {
      G = null;
      const c = host.candles(), n = c ? c.length : 0;
      if (n < 2) return null;
      const xa = host.timeToX(c[0].time), xb = host.timeToX(c[n - 1].time);
      if (xa == null || xb == null || !isFinite(xa) || !isFinite(xb) || xa === xb) return null;
      let step = Infinity;
      for (let i = Math.max(1, n - 30); i < n; i++) { const d = c[i].time - c[i - 1].time; if (d > 0 && d < step) step = d; }
      if (!isFinite(step)) step = 60;
      G = { c, n, x0: xa, sp: (xb - xa) / (n - 1), step };
      return G;
    }
    function timeToIdx(t) {
      const c = G.c, n = G.n;
      if (t <= c[0].time) return (t - c[0].time) / G.step;
      if (t >= c[n - 1].time) return n - 1 + (t - c[n - 1].time) / G.step;
      let lo = 0, hi = n - 1;
      while (hi - lo > 1) { const m = (lo + hi) >> 1; if (c[m].time <= t) lo = m; else hi = m; }
      if (c[lo].time === t) return lo;
      return lo + (t - c[lo].time) / (c[lo + 1].time - c[lo].time);
    }
    function idxToTime(i) {
      const c = G.c, n = G.n;
      if (i <= 0) return c[0].time + i * G.step;
      if (i >= n - 1) return c[n - 1].time + (i - (n - 1)) * G.step;
      const k = Math.floor(i), f = i - k;
      return c[k].time + f * (c[k + 1].time - c[k].time);
    }
    function toScreen(pt) {
      if (!G) return null;
      const y = host.priceToY(pt.p);
      if (y == null || !isFinite(y)) return null;
      return { x: G.x0 + timeToIdx(pt.t) * G.sp, y };
    }
    function fromScreen(x, y) {
      if (!G) return null;
      const p = host.yToPrice(y);
      if (p == null || !isFinite(p)) return null;
      return { t: Math.round(idxToTime((x - G.x0) / G.sp)), p };
    }
    function snap(x, y) {
      if (!G && !refreshG()) return null;
      const idx = (x - G.x0) / G.sp, price = host.yToPrice(y);
      if (price == null || !isFinite(price)) return null;
      if (magnet && idx >= -0.5 && idx <= G.n - 0.5) {
        const i = clamp(Math.round(idx), 0, G.n - 1), c = G.c[i];
        let best = null;
        [c.open, c.high, c.low, c.close].forEach(v => {
          const yy = host.priceToY(v); if (yy == null) return;
          const dd = Math.abs(yy - y); if (!best || dd < best.dd) best = { v, dd };
        });
        if (best && best.dd <= MAGNET_PX) return { t: c.time, p: best.v };
      }
      return { t: Math.round(idxToTime(idx)), p: price };
    }
    const inPlot = (x, y) => { const r = host.plot(); return x >= r.l && x <= r.r && y >= r.t && y <= r.b; };

    // ───────── drawing model ─────────
    function makeDrawing(type, pts) {
      return {
        id: newId(), type, pts: pts.map(p => ({ t: p.t, p: p.p })),
        color: type === 'text' ? TEXT_COLOR : DEFAULTS.color, width: DEFAULTS.width, style: DEFAULTS.style,
        extL: false, extR: false, text: '', size: 14
      };
    }
    function sanitize(arr) {
      const out = [];
      if (!Array.isArray(arr)) return out;
      arr.forEach(o => {
        if (!o || !TYPES[o.type] || !Array.isArray(o.pts) || o.pts.length < TYPES[o.type].n) return;
        const pts = o.pts.slice(0, TYPES[o.type].n).map(p => ({ t: +(p && p.t), p: +(p && p.p) }));
        if (pts.some(p => !isFinite(p.t) || !isFinite(p.p))) return;
        out.push({
          id: String(o.id || newId()), type: o.type, pts,
          color: isHex(o.color) ? o.color : (o.type === 'text' ? TEXT_COLOR : DEFAULTS.color),
          width: clamp(Math.round(+o.width || DEFAULTS.width), 1, 4),
          style: ['solid', 'dashed', 'dotted'].indexOf(o.style) >= 0 ? o.style : 'solid',
          extL: !!o.extL, extR: !!o.extR,
          text: o.text ? String(o.text).slice(0, 200) : '', size: clamp(Math.round(+o.size || 14), 8, 48)
        });
      });
      return out;
    }
    const ext = d => d.type === 'extended' ? [true, true] : d.type === 'ray' ? [!!d.extL, true] : [!!d.extL, !!d.extR];

    // ───────── persistence + history ─────────
    function load(s) {
      try { const raw = host.storage.getItem(KEY_PREFIX + s); if (!raw) return []; return sanitize(JSON.parse(raw).drawings); }
      catch (e) { return []; }
    }
    function save() {
      if (!sym) return;
      try { host.storage.setItem(KEY_PREFIX + sym, JSON.stringify({ v: 1, drawings })); } catch (e) {}
    }
    const snapshot = () => JSON.stringify(drawings);
    function pushHistory() {
      hist = hist.slice(0, hix + 1); hist.push(snapshot());
      if (hist.length > MAX_HIST) hist.shift();
      hix = hist.length - 1;
    }
    function commitIfChanged() {
      if (snapshot() !== hist[hix]) { pushHistory(); save(); }
    }
    function restore(s) {
      drawings = JSON.parse(s);
      if (sel && !byId(sel)) sel = null;
      pending = null; drag = null;
      save(); host.redraw(); host.changed();
    }
    function undo() { if (hix <= 0) return false; hix--; restore(hist[hix]); return true; }
    function redo() { if (hix >= hist.length - 1) return false; hix++; restore(hist[hix]); return true; }

    // ───────── selection / tools ─────────
    function select(id) {
      if (sel === id) return;
      sel = id; host.redraw(); host.changed();
    }
    function setTool(t) {
      if (t !== 'cursor' && !isDrawTool(t)) return;
      if (t !== 'cursor' && locked) { host.toast('Drawings are locked – click the lock to unlock'); return; }
      pending = null; drag = null;
      if (t !== 'cursor') { if (hidden) hidden = false; sel = null; }
      if (t === 'ruler') ruler = null;
      tool = t; host.redraw(); host.changed();
    }
    function commitNew(d) {
      drawings.push(d); sel = d.id; commitIfChanged(); host.redraw(); host.changed();
    }
    function setMagnet(v) {
      magnet = v === undefined ? !magnet : !!v;
      try { host.savePrefs && host.savePrefs({ magnet }); } catch (e) {}
      host.changed();
    }
    function setLocked(v) {
      locked = v === undefined ? !locked : !!v;
      if (locked) { pending = null; drag = null; sel = null; if (tool !== 'cursor') tool = 'cursor'; }
      host.redraw(); host.changed();
    }
    function setHidden(v) {
      hidden = v === undefined ? !hidden : !!v;
      if (hidden) { pending = null; drag = null; sel = null; }
      host.redraw(); host.changed();
    }
    function deleteSelected() {
      if (locked || !sel) return false;
      drawings = drawings.filter(d => d.id !== sel); sel = null;
      commitIfChanged(); host.redraw(); host.changed(); return true;
    }
    function clearAll() {
      if (locked) { host.toast('Drawings are locked – unlock first'); return false; }
      if (!drawings.length) { host.toast('No drawings to remove'); return false; }
      drawings = []; sel = null; pending = null; drag = null;
      commitIfChanged(); host.redraw(); host.changed();
      host.toast('All drawings removed – Ctrl+Z to undo'); return true;
    }
    function style(patch, commit) {
      const d = byId(sel); if (!d || locked) return;
      if ('color' in patch && isHex(patch.color)) d.color = patch.color;
      if ('width' in patch) d.width = clamp(Math.round(+patch.width || 1), 1, 4);
      if ('style' in patch && ['solid', 'dashed', 'dotted'].indexOf(patch.style) >= 0) d.style = patch.style;
      if ('extL' in patch) d.extL = !!patch.extL;
      if ('extR' in patch) d.extR = !!patch.extR;
      if ('text' in patch) d.text = String(patch.text).slice(0, 200);
      if ('size' in patch) d.size = clamp(Math.round(+patch.size || 14), 8, 48);
      if (commit !== false) commitIfChanged();
      host.redraw(); host.changed();
    }

    // ───────── hit testing ─────────
    function textBox(d, s0) {
      return { x: s0.x, y: s0.y, w: host.measureText(d.text || ' ', d.size) + 12, h: d.size + 10 };
    }
    function handlePos(d) {
      const s = d.pts.map(toScreen); if (s.some(p => !p)) return [];
      const r = host.plot();
      if (d.type === 'hline') return [{ x: (r.l + r.r) / 2, y: s[0].y }];
      if (d.type === 'vline') return [{ x: s[0].x, y: (r.t + r.b) / 2 }];
      if (d.type === 'drange') { const my = (r.t + r.b) / 2; return [{ x: s[0].x, y: my }, { x: s[1].x, y: my }]; }
      return s;
    }
    function hitBody(d, x, y) {
      const s = d.pts.map(toScreen); if (s.some(p => !p)) return false;
      const r = host.plot(), tol = Math.max(6, (d.width || 1) / 2 + 4);
      switch (d.type) {
        case 'trendline': case 'ray': case 'extended': case 'info': {
          const e = ext(d), seg = clipLine(s[0].x, s[0].y, s[1].x, s[1].y, e[0], e[1], r);
          return !!seg && distToSeg(x, y, seg[0], seg[1], seg[2], seg[3]) <= tol;
        }
        case 'hline': return Math.abs(y - s[0].y) <= tol && x >= r.l && x <= r.r;
        case 'hray':  return distToSeg(x, y, s[0].x, s[0].y, Math.max(r.r, s[0].x), s[0].y) <= tol;
        case 'vline': return Math.abs(x - s[0].x) <= tol && y >= r.t && y <= r.b;
        case 'cross': return Math.abs(y - s[0].y) <= tol || Math.abs(x - s[0].x) <= tol;
        case 'dprange': {
          const x1 = Math.min(s[0].x, s[1].x), x2 = Math.max(s[0].x, s[1].x), y1 = Math.min(s[0].y, s[1].y), y2 = Math.max(s[0].y, s[1].y);
          return x >= x1 - tol && x <= x2 + tol && y >= y1 - tol && y <= y2 + tol;
        }
        case 'drange': {
          const x1 = Math.min(s[0].x, s[1].x), x2 = Math.max(s[0].x, s[1].x);
          return x >= x1 - tol && x <= x2 + tol && y >= r.t && y <= r.b;
        }
        case 'text': { const b = textBox(d, s[0]); return x >= b.x - 2 && x <= b.x + b.w + 2 && y >= b.y - 2 && y <= b.y + b.h + 2; }
      }
      return false;
    }
    function hitTest(x, y) {
      if (!G && !refreshG()) return null;
      if (sel) {
        const d = byId(sel);
        if (d) { const hs = handlePos(d); for (let i = 0; i < hs.length; i++) if (dist(x, y, hs[i].x, hs[i].y) <= HANDLE_HIT) return { d, handle: i }; }
      }
      for (let i = drawings.length - 1; i >= 0; i--) if (hitBody(drawings[i], x, y)) return { d: drawings[i], handle: -1 };
      return null;
    }

    // ───────── interaction (called by the UI with plot-local coordinates) ─────────
    function startText(pt, x, y) {
      tool = 'cursor'; host.changed();
      host.editText(x, y, '', 14, TEXT_COLOR, txt => {
        if (!txt || !txt.trim()) return;
        const d = makeDrawing('text', [pt]); d.text = txt.slice(0, 200); commitNew(d);
      });
    }
    function editText(d) {
      const s = toScreen(d.pts[0]); if (!s) return;
      host.editText(s.x, s.y, d.text, d.size, d.color, txt => {
        if (!txt || !txt.trim() || txt === d.text) return;
        d.text = txt.slice(0, 200); commitIfChanged(); host.redraw(); host.changed();
      });
    }
    function finishPending(pt) {
      if (pending.kind === 'ruler') {
        ruler = { pts: [pending.pts[0], pt], done: true }; pending = null; tool = 'cursor';
        host.redraw(); host.changed(); return;
      }
      const d = pending.d; d.pts[1] = pt; pending = null; tool = 'cursor'; commitNew(d);
    }
    function onDown(x, y) {
      if (!refreshG() || !inPlot(x, y)) return false;
      if (ruler && ruler.done) { ruler = null; host.redraw(); }
      if (isDrawTool(tool)) {
        const pt = snap(x, y); if (!pt) return true;
        if (pending) {
          if (dist(pending.sx, pending.sy, x, y) < MIN_DRAW_PX) return true;
          finishPending(pt); return true;
        }
        if (tool === 'text') { startText(pt, x, y); return true; }
        if (tool === 'ruler') pending = { kind: 'ruler', pts: [pt, { t: pt.t, p: pt.p }], sx: x, sy: y, down: true, moved: false };
        else if (TYPES[tool].n === 1) { commitNew(makeDrawing(tool, [pt])); tool = 'cursor'; host.changed(); return true; }
        else pending = { kind: 'draw', d: makeDrawing(tool, [pt, { t: pt.t, p: pt.p }]), sx: x, sy: y, down: true, moved: false };
        host.redraw(); return true;
      }
      if (locked || hidden) return false;
      const h = hitTest(x, y);
      if (h) {
        select(h.d.id);
        drag = { id: h.d.id, handle: h.handle, sx: x, sy: y, orig: h.d.pts.map(p => ({ t: p.t, p: p.p })), origS: h.d.pts.map(toScreen), moved: false };
        host.setCursor('move'); return true;
      }
      if (sel) select(null);
      return false;
    }
    function applyDrag(x, y) {
      const d = byId(drag.id); if (!d) { drag = null; return; }
      const dx = x - drag.sx, dy = y - drag.sy;
      if (!drag.moved && Math.hypot(dx, dy) < 2) return;
      drag.moved = true;
      if (drag.handle >= 0) {
        const pt = snap(x, y); if (!pt) return;
        if (d.type === 'hline') d.pts[0].p = pt.p;
        else if (d.type === 'vline') d.pts[0].t = pt.t;
        else if (d.type === 'drange') d.pts[drag.handle].t = pt.t;
        else d.pts[drag.handle] = pt;
      } else {
        d.pts = drag.orig.map((o, i) => {
          const s = drag.origS[i]; if (!s) return o;
          const noH = d.type === 'hline', noV = d.type === 'vline' || d.type === 'drange';
          const q = fromScreen(s.x + (noH ? 0 : dx), s.y + (noV ? 0 : dy));
          if (!q) return o;
          return { t: noH ? o.t : q.t, p: noV ? o.p : q.p };
        });
      }
      host.redraw();
    }
    function onMove(x, y) {
      refreshG();
      if (pending) {
        const pt = snap(x, y);
        if (pt) {
          if (pending.kind === 'ruler') pending.pts[1] = pt; else pending.d.pts[1] = pt;
          if (pending.down && dist(pending.sx, pending.sy, x, y) > 4) pending.moved = true;
        }
        host.redraw(); return;
      }
      if (drag) { applyDrag(x, y); return; }
      if (isDrawTool(tool)) { host.setCursor('draw'); return; }
      host.setCursor(!locked && !hidden && inPlot(x, y) && hitTest(x, y) ? 'pointer' : null);
    }
    function onUp(x, y) {
      refreshG();
      if (pending && pending.down) {
        pending.down = false;
        if (pending.moved) { const pt = snap(x, y); if (pt) finishPending(pt); }
        return;
      }
      if (drag) { const moved = drag.moved; drag = null; if (moved) commitIfChanged(); host.redraw(); host.changed(); }
    }
    function onDblClick(x, y) {
      if (tool !== 'cursor' || locked || hidden || !refreshG()) return false;
      const h = hitTest(x, y);
      if (h && h.d.type === 'text') { editText(h.d); return true; }
      return false;
    }
    function onEscape() {
      if (host.closeTransient && host.closeTransient()) return true;
      if (pending) { pending = null; host.redraw(); return true; }
      if (tool !== 'cursor') { setTool('cursor'); return true; }
      if (ruler) { ruler = null; host.redraw(); return true; }
      if (sel) { select(null); return true; }
      return false;
    }
    const isBusy = () => !!(pending || drag);

    // ───────── rendering ─────────
    function applyStroke(ctx, d) {
      const w = d.width || 2;
      ctx.strokeStyle = d.color; ctx.lineWidth = w; ctx.lineCap = 'butt';
      ctx.setLineDash(d.style === 'dashed' ? [w * 4 + 2, w * 3] : d.style === 'dotted' ? [w, w * 2.5] : []);
    }
    function line(ctx, x1, y1, x2, y2) { ctx.beginPath(); ctx.moveTo(x1, y1); ctx.lineTo(x2, y2); ctx.stroke(); }
    function labelBox(ctx, lines, cx, cy, color, r) {
      ctx.save(); ctx.setLineDash([]); ctx.font = '10px ' + FONT; ctx.textBaseline = 'middle'; ctx.textAlign = 'left';
      const w = Math.max.apply(null, lines.map(t => ctx.measureText(t).width)) + 14, lh = 14, h = lines.length * lh + 8;
      const x = clamp(cx - w / 2, r.l + 2, r.r - w - 2), y = clamp(cy - h / 2, r.t + 2, r.b - h - 2);
      ctx.fillStyle = 'rgba(17,20,24,0.94)'; ctx.fillRect(x, y, w, h);
      ctx.strokeStyle = color; ctx.lineWidth = 1; ctx.strokeRect(x + 0.5, y + 0.5, w - 1, h - 1);
      ctx.fillStyle = '#e2e8f0';
      lines.forEach((t, i) => ctx.fillText(t, x + 7, y + 4 + lh * i + lh / 2));
      ctx.restore();
    }
    function measureLines(a, b) {
      const dp = b.p - a.p, pct = a.p ? dp / a.p * 100 : 0, bars = Math.round(timeToIdx(b.t) - timeToIdx(a.t));
      return [(dp >= 0 ? '+' : '−') + fmtP(Math.abs(dp)) + '  (' + (pct >= 0 ? '+' : '−') + Math.abs(pct).toFixed(2) + '%)',
              bars + ' bars, ' + fmtDur(b.t - a.t)];
    }
    function arrowHead(ctx, x, y, ang) {
      ctx.beginPath(); ctx.moveTo(x, y);
      ctx.lineTo(x - 7 * Math.cos(ang - 0.4), y - 7 * Math.sin(ang - 0.4));
      ctx.lineTo(x - 7 * Math.cos(ang + 0.4), y - 7 * Math.sin(ang + 0.4));
      ctx.closePath(); ctx.fill();
    }
    function drawRuler(ctx, rl, r) {
      const s = rl.pts.map(toScreen); if (s.some(p => !p)) return;
      const up = rl.pts[1].p >= rl.pts[0].p, col = up ? '#0090ff' : '#ff4d6a';
      const x1 = Math.min(s[0].x, s[1].x), y1 = Math.min(s[0].y, s[1].y), w = Math.abs(s[1].x - s[0].x), h = Math.abs(s[1].y - s[0].y);
      ctx.save(); ctx.setLineDash([]);
      ctx.globalAlpha = 0.16; ctx.fillStyle = col; ctx.fillRect(x1, y1, w, h); ctx.globalAlpha = 1;
      ctx.strokeStyle = col; ctx.fillStyle = col; ctx.lineWidth = 1;
      const mx = (s[0].x + s[1].x) / 2, my = (s[0].y + s[1].y) / 2;
      line(ctx, s[0].x, my, s[1].x, my); line(ctx, mx, s[0].y, mx, s[1].y);
      if (w > 8) arrowHead(ctx, s[1].x, my, s[1].x >= s[0].x ? 0 : Math.PI);
      if (h > 8) arrowHead(ctx, mx, s[1].y, s[1].y >= s[0].y ? Math.PI / 2 : -Math.PI / 2);
      ctx.restore();
      labelBox(ctx, measureLines(rl.pts[0], rl.pts[1]), s[1].x, s[1].y + (s[1].y >= s[0].y ? 26 : -26), col, r);
    }
    function rangeVol(t0, t1) {
      const lo = Math.min(t0, t1), hi = Math.max(t0, t1); let sum = 0, has = false;
      G.c.forEach(c => {
        if (c.time < lo || c.time > hi) return;
        const v = c.volume != null ? c.volume : c.vol != null ? c.vol : c.tick_volume != null ? c.tick_volume : c.v;
        if (v != null && isFinite(+v)) { sum += +v; has = true; }
      });
      return has ? sum : null;
    }
    function rangeLines(d, withPrice) {
      const a = d.pts[0], b = d.pts[1], lines = [];
      if (withPrice) {
        const dp = b.p - a.p, pct = a.p ? dp / a.p * 100 : 0, sg = dp >= 0 ? '+' : '−';
        const pip = /JPY/i.test(sym || '') ? 0.01 : (Math.abs(a.p) < 20 ? 0.0001 : 0);
        lines.push(sg + fmtP(Math.abs(dp)) + ' (' + (pct >= 0 ? '+' : '−') + Math.abs(pct).toFixed(2) + '%)' + (pip ? '  ' + sg + Math.abs(dp / pip).toFixed(1) : ''));
      }
      const bars = Math.abs(Math.round(timeToIdx(b.t) - timeToIdx(a.t)));
      lines.push(bars + ' bars, ' + fmtDur(b.t - a.t));
      const v = rangeVol(a.t, b.t);
      if (v != null) lines.push('Vol ' + fmtVol(v));
      return lines;
    }
    function drawRange(ctx, d, s, r) {
      const withPrice = d.type === 'dprange';
      const x1 = Math.min(s[0].x, s[1].x), x2 = Math.max(s[0].x, s[1].x);
      const y1 = withPrice ? Math.min(s[0].y, s[1].y) : r.t, y2 = withPrice ? Math.max(s[0].y, s[1].y) : r.b;
      const w = x2 - x1, h = y2 - y1, mx = (x1 + x2) / 2, my = (y1 + y2) / 2;
      ctx.fillStyle = hexA(d.color, 0.18); ctx.fillRect(x1, y1, w, h);
      applyStroke(ctx, d);
      if (withPrice) ctx.strokeRect(x1, y1, w, h); else { line(ctx, x1, y1, x1, y2); line(ctx, x2, y1, x2, y2); }
      ctx.setLineDash([]); ctx.lineWidth = 1; ctx.fillStyle = d.color;
      const right = s[1].x >= s[0].x, down = s[1].y >= s[0].y;
      line(ctx, x1, my, x2, my); if (w > 8) arrowHead(ctx, right ? x2 : x1, my, right ? 0 : Math.PI);
      if (withPrice) { line(ctx, mx, y1, mx, y2); if (h > 8) arrowHead(ctx, mx, down ? y2 : y1, down ? Math.PI / 2 : -Math.PI / 2); }
      const lines = rangeLines(d, withPrice);
      if (withPrice) labelBox(ctx, lines, mx, down ? y2 + 14 + lines.length * 7 : y1 - 14 - lines.length * 7, d.color, r);
      else labelBox(ctx, lines, mx, my - 18 - lines.length * 7, d.color, r);
    }
    function rangeTags(ctx, d, r, sz) {
      ctx.save(); ctx.font = '10px ' + FONT;
      d.pts.forEach(pt => {
        const s = toScreen(pt); if (!s) return;
        if (d.type === 'dprange' && s.y >= r.t && s.y <= r.b) tag(ctx, r.r + 1, s.y - 8, Math.max(20, sz.w - r.r - 1), 16, d.color, fmtP(pt.p));
        if (s.x >= r.l && s.x <= r.r) {
          const txt = host.fmtTime ? host.fmtTime(pt.t) : String(pt.t), w = ctx.measureText(txt).width + 10;
          tag(ctx, clamp(s.x - w / 2, r.l, r.r - w), r.b + 1, w, 16, d.color, txt);
        }
      });
      ctx.restore();
    }
    function drawOne(ctx, d, r, preview) {
      const s = d.pts.map(toScreen); if (s.some(p => !p)) return;
      ctx.save(); if (preview) ctx.globalAlpha = 0.85;
      applyStroke(ctx, d);
      switch (d.type) {
        case 'trendline': case 'ray': case 'extended': case 'info': {
          const e = ext(d), seg = clipLine(s[0].x, s[0].y, s[1].x, s[1].y, e[0], e[1], r);
          if (seg) line(ctx, seg[0], seg[1], seg[2], seg[3]);
          if (d.type === 'info') labelBox(ctx, measureLines(d.pts[0], d.pts[1]), (s[0].x + s[1].x) / 2, (s[0].y + s[1].y) / 2 - 24, d.color, r);
          break;
        }
        case 'dprange': case 'drange': drawRange(ctx, d, s, r); break;
        case 'hline': line(ctx, r.l, s[0].y, r.r, s[0].y); break;
        case 'hray':  line(ctx, s[0].x, s[0].y, r.r, s[0].y); break;
        case 'vline': line(ctx, s[0].x, r.t, s[0].x, r.b); break;
        case 'cross': line(ctx, r.l, s[0].y, r.r, s[0].y); line(ctx, s[0].x, r.t, s[0].x, r.b); break;
        case 'text': {
          const b = textBox(d, s[0]);
          ctx.setLineDash([]); ctx.fillStyle = 'rgba(10,12,15,0.55)'; ctx.fillRect(b.x, b.y, b.w, b.h);
          if (d.id === sel) { ctx.strokeStyle = d.color; ctx.lineWidth = 1; ctx.strokeRect(b.x + 0.5, b.y + 0.5, b.w - 1, b.h - 1); }
          ctx.fillStyle = d.color; ctx.font = d.size + 'px ' + FONT; ctx.textBaseline = 'top'; ctx.textAlign = 'left';
          ctx.fillText(d.text, b.x + 6, b.y + 5);
          break;
        }
      }
      ctx.restore();
    }
    function tag(ctx, x, y, w, h, color, text) {
      ctx.fillStyle = color; ctx.fillRect(x, y, w, h);
      ctx.fillStyle = contrast(color); ctx.textBaseline = 'middle'; ctx.textAlign = 'left'; ctx.font = '10px ' + FONT;
      ctx.fillText(text, x + 5, y + h / 2 + 0.5);
    }
    function render(ctx) {
      const sz = host.size(); ctx.clearRect(0, 0, sz.w, sz.h);
      if (!refreshG()) return;
      const r = host.plot();
      ctx.save(); ctx.beginPath(); ctx.rect(r.l, r.t, r.r - r.l, r.b - r.t); ctx.clip();
      if (!hidden) drawings.forEach(d => drawOne(ctx, d, r, false));
      if (pending && pending.kind === 'draw') drawOne(ctx, pending.d, r, true);
      const rl = pending && pending.kind === 'ruler' ? pending : ruler;
      if (rl) drawRuler(ctx, rl, r);
      const sd = !hidden && sel ? byId(sel) : null;
      if (sd) {
        ctx.setLineDash([]);
        handlePos(sd).forEach(h => {
          ctx.beginPath(); ctx.arc(h.x, h.y, HANDLE_R, 0, Math.PI * 2);
          ctx.fillStyle = '#0a0c0f'; ctx.fill(); ctx.strokeStyle = sd.color; ctx.lineWidth = 2; ctx.stroke();
        });
      }
      ctx.restore();
      if (!hidden) {   // axis tags for range tools (selected or being drawn)
        const rt = d => d.type === 'dprange' || d.type === 'drange';
        drawings.forEach(d => { if (rt(d) && d.id === sel) rangeTags(ctx, d, r, sz); });
        if (pending && pending.kind === 'draw' && rt(pending.d)) rangeTags(ctx, pending.d, r, sz);
      }
      if (!hidden) {   // price / time tags on the axes
        drawings.forEach(d => {
          if (d.type !== 'hline' && d.type !== 'hray' && d.type !== 'cross' && d.type !== 'vline') return;
          const s = toScreen(d.pts[0]); if (!s) return;
          ctx.save(); ctx.font = '10px ' + FONT;
          if (d.type !== 'vline' && s.y >= r.t && s.y <= r.b) tag(ctx, r.r + 1, s.y - 8, Math.max(20, sz.w - r.r - 1), 16, d.color, fmtP(d.pts[0].p));
          if ((d.type === 'vline' || d.type === 'cross') && s.x >= r.l && s.x <= r.r) {
            const txt = host.fmtTime ? host.fmtTime(d.pts[0].t) : String(d.pts[0].t), w = ctx.measureText(txt).width + 10;
            tag(ctx, clamp(s.x - w / 2, r.l, r.r - w), r.b + 1, w, 16, d.color, txt);
          }
          ctx.restore();
        });
      }
    }

    // ───────── lifecycle ─────────
    function attach(s) {
      sym = s; drawings = load(s); sel = null; tool = 'cursor'; pending = null; drag = null; ruler = null;
      locked = false; hidden = false; hist = [snapshot()]; hix = 0;
      host.changed(); host.redraw();
    }
    function detach() {
      pending = null; drag = null; ruler = null; sel = null; sym = null; drawings = []; hist = []; hix = -1; tool = 'cursor';
      host.changed();
    }
    const copy = d => d ? JSON.parse(JSON.stringify(d)) : null;
    function state() {
      return { tool, magnet, locked, hidden, sel: copy(byId(sel)), count: drawings.length, canUndo: hix > 0, canRedo: hix < hist.length - 1 };
    }

    return {
      TYPES, attach, detach, state, render, setTool, setMagnet, setLocked, setHidden,
      undo, redo, deleteSelected, clearAll, style, select,
      onDown, onMove, onUp, onDblClick, onEscape, isBusy,
      hasSelection: () => !!(sel && byId(sel)),
      _t: { toScreen, fromScreen, timeToIdx, idxToTime, hitTest, refreshG, snap, drawings: () => drawings, sanitize, clipLine, handlePos }
    };
  }
  return { create, TYPES, clipLine, distToSeg };
})();
/*DT-CORE-END*/

// ───────────────────────── UI LAYER ─────────────────────────
(function DTUI() {
  'use strict';
  const wrap  = document.getElementById('fs-chart-wrap');
  const inner = document.getElementById('fs-chart-inner');
  const cont  = document.getElementById('fs-chart-container');
  if (!wrap || !inner || !cont) return;

  let attached = false, dirty = true, raf = null, sig = '', canvas = null, ctx = null, editor = null, toastTimer = null, cursorKind = null;

  const store = {
    getItem: k => { try { return localStorage.getItem(k); } catch (e) { return null; } },
    setItem: (k, v) => { try { localStorage.setItem(k, v); } catch (e) {} }
  };
  const PREFS_KEY = 'lc_drawtools_prefs_v1';

  // ── icons ──
  const svg = inner => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">' + inner + '</svg>';
  const IC = {
    cursor:   svg('<path d="M12 3v6M12 15v6M3 12h6M15 12h6"/>'),
    trendline:svg('<path d="M6.5 17.5L17.5 6.5"/><circle cx="5" cy="19" r="2"/><circle cx="19" cy="5" r="2"/>'),
    ray:      svg('<path d="M6.5 17.5L21 3"/><circle cx="5" cy="19" r="2"/>'),
    info:     svg('<path d="M5.5 15.5L14 7"/><circle cx="4.5" cy="16.5" r="1.8"/><circle cx="15" cy="6" r="1.8"/><rect x="11" y="13" width="10" height="7" rx="1"/>'),
    extended: svg('<path d="M2 21L22 3"/><circle cx="9" cy="15" r="2"/><circle cx="15" cy="9.6" r="2"/>'),
    hline:    svg('<path d="M3 12h5M16 12h5"/><circle cx="12" cy="12" r="2.2"/>'),
    hray:     svg('<path d="M7.2 12H21"/><circle cx="5" cy="12" r="2.2"/>'),
    vline:    svg('<path d="M12 3v5M12 16v5"/><circle cx="12" cy="12" r="2.2"/>'),
    cross:    svg('<path d="M12 3v6.8M12 14.2V21M3 12h6.8M14.2 12H21"/><circle cx="12" cy="12" r="2.2"/>'),
    text:     svg('<path d="M6 6.5V5h12v1.5M12 5v14M9.5 19h5"/>'),
    ruler:    svg('<rect x="2.5" y="8" width="19" height="8" rx="1"/><path d="M6.5 8v3M10.5 8v4.5M14.5 8v3M18.5 8v4.5"/>'),
    dprange:  svg('<rect x="4" y="5" width="16" height="14" rx="1"/><path d="M4 12h16M12 5v14M17.5 9.5l2.5 2.5-2.5 2.5M9.5 16.5l2.5 2.5 2.5-2.5"/>'),
    drange:   svg('<path d="M5 4v16M19 4v16M5 12h14M8 9l-3 3 3 3M16 9l3 3-3 3"/>'),
    magnet:   svg('<path d="M6 4v7a6 6 0 0 0 12 0V4h-4v7a2 2 0 0 1-4 0V4z"/><path d="M6 8h4M14 8h4"/>'),
    lock:     svg('<rect x="6" y="11" width="12" height="9" rx="1.5"/><path d="M8.5 11V8a3.5 3.5 0 0 1 7 0v3"/>'),
    unlock:   svg('<rect x="6" y="11" width="12" height="9" rx="1.5"/><path d="M8.5 11V8a3.5 3.5 0 0 1 6.4-2"/>'),
    eye:      svg('<path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>'),
    eyeoff:   svg('<path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/><path d="M4 4l16 16"/>'),
    trash:    svg('<path d="M5 7h14M10 7V4.5h4V7M7 7l1 13h8l1-13M10 11v6M14 11v6"/>')
  };
  const TREND_SECTIONS = [
    ['Lines', [['trendline', 'Alt + T'], ['ray', ''], ['info', ''], ['extended', '']]],
    ['Horizontal / vertical', [['hline', 'Alt + H'], ['hray', 'Alt + J'], ['vline', 'Alt + V'], ['cross', 'Alt + C']]]
  ];
  const RANGE_SECTIONS = [
    ['Ranges', [['dprange', 'Alt + R'], ['drange', 'Alt + G']]]
  ];
  const ALT_KEYS = { KeyR: 'dprange', KeyG: 'drange', KeyT: 'trendline', KeyH: 'hline', KeyJ: 'hray', KeyV: 'vline', KeyC: 'cross' };
  const SWATCHES = ['#0090ff', '#00e5a0', '#ff4d6a', '#ffb703', '#a78bfa', '#e2e8f0'];

  // ── host (adapters the core needs) ──
  const host = {
    candles:  () => (typeof fsAllCandles !== 'undefined' ? fsAllCandles : []),
    timeToX:  t => fsChart.timeScale().timeToCoordinate(t),
    priceToY: p => fsSeries.priceToCoordinate(p),
    yToPrice: y => fsSeries.coordinateToPrice(y),
    size:     () => ({ w: cont.clientWidth, h: cont.clientHeight }),
    plot:     measurePlot,
    measureText: (t, size) => { ctx.save(); ctx.font = size + "px 'JetBrains Mono',monospace"; const w = ctx.measureText(t).width; ctx.restore(); return w; },
    fmtTime:  t => fmtDateTime(t),
    storage:  store,
    loadPrefs: () => { try { return JSON.parse(store.getItem(PREFS_KEY) || 'null'); } catch (e) { return null; } },
    savePrefs: p => store.setItem(PREFS_KEY, JSON.stringify(p)),
    toast, redraw: () => { dirty = true; }, changed: refreshUI, editText, setCursor, closeTransient
  };

  function measurePlot() {
    const cr = cont.getBoundingClientRect();
    const pane = cont.querySelector('table tr:first-child td:nth-child(2)');
    if (pane) {
      const pr = pane.getBoundingClientRect();
      if (pr.width > 20 && pr.height > 20) return { l: pr.left - cr.left, t: pr.top - cr.top, r: pr.right - cr.left, b: pr.bottom - cr.top };
    }
    let pw = 70, th = 26;   // fallback if the chart's DOM layout is not what we expect
    try { const w = fsChart.priceScale('right').width; if (typeof w === 'function') pw = w.call(fsChart.priceScale('right')); } catch (e) {}
    try { const h = fsChart.timeScale().height; if (typeof h === 'function') th = h.call(fsChart.timeScale()); } catch (e) {}
    return { l: 0, t: 0, r: Math.max(20, cont.clientWidth - pw), b: Math.max(20, cont.clientHeight - th) };
  }

  const core = DTCore.create(host);

  // ── canvas overlay ──
  function ensureCanvas() {
    if (canvas) return;
    canvas = document.createElement('canvas');
    canvas.id = 'dt-canvas';
    canvas.style.cssText = 'position:absolute;left:0;top:0;pointer-events:none;z-index:6';
    inner.appendChild(canvas);
    ctx = canvas.getContext('2d');
  }
  function draw() {
    const W = cont.clientWidth, H = cont.clientHeight; if (W < 2 || H < 2) return;
    const dpr = window.devicePixelRatio || 1;
    if (canvas.width !== Math.round(W * dpr) || canvas.height !== Math.round(H * dpr)) {
      canvas.width = Math.round(W * dpr); canvas.height = Math.round(H * dpr);
      canvas.style.width = W + 'px'; canvas.style.height = H + 'px';
    }
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    try { core.render(ctx); } catch (e) { console.error('[drawtools] render', e); }
  }
  // lightweight-charts 3.8 has no "price scale changed" event, so poll a cheap signature every frame
  // and only repaint when something that affects drawing positions has changed.
  function signature() {
    const c = host.candles(), n = c.length;
    let a = '', b = '', e = '', f = '';
    if (n > 1 && fsChart && fsSeries) {
      try {
        a = fsChart.timeScale().timeToCoordinate(c[0].time); b = fsChart.timeScale().timeToCoordinate(c[n - 1].time);
        const lc = c[n - 1].close; e = fsSeries.priceToCoordinate(lc); f = fsSeries.priceToCoordinate(lc * 1.0123);
      } catch (err) {}
    }
    const p = measurePlot();
    return [cont.clientWidth, cont.clientHeight, n, n ? c[n - 1].time : 0, a, b, e, f, p.l, p.t, p.r, p.b].join('|');
  }
  function tick() {
    raf = requestAnimationFrame(tick);
    if (!attached) return;
    let s = ''; try { s = signature(); } catch (e) {}
    if (dirty || s !== sig) { sig = s; dirty = false; draw(); }
  }

  // ── cursor / toast / transient UI ──
  function setCursor(kind) {
    if (kind === cursorKind) return; cursorKind = kind;
    cont.classList.remove('dt-cur-draw', 'dt-cur-ptr', 'dt-cur-move');
    if (kind === 'draw') cont.classList.add('dt-cur-draw');
    else if (kind === 'pointer') cont.classList.add('dt-cur-ptr');
    else if (kind === 'move') cont.classList.add('dt-cur-move');
  }
  const toastEl = document.createElement('div'); toastEl.id = 'dt-toast'; wrap.appendChild(toastEl);
  function toast(msg) {
    toastEl.textContent = msg; toastEl.classList.add('show');
    clearTimeout(toastTimer); toastTimer = setTimeout(() => toastEl.classList.remove('show'), 2600);
  }
  function editText(x, y, text, size, color, cb) {
    closeEditor(false);
    const inp = document.createElement('input');
    inp.type = 'text'; inp.className = 'dt-text-input'; inp.value = text || ''; inp.maxLength = 200;
    inp.style.left = x + 'px'; inp.style.top = y + 'px'; inp.style.fontSize = size + 'px'; inp.style.color = color;
    inner.appendChild(inp);
    let done = false;
    const finish = ok => { if (done) return; done = true; const v = inp.value; editor = null; inp.remove(); if (ok) cb(v); };
    inp.addEventListener('keydown', e => {
      e.stopPropagation();
      if (e.key === 'Enter') { e.preventDefault(); finish(true); }
      else if (e.key === 'Escape') { e.preventDefault(); finish(false); }
    });
    inp.addEventListener('blur', () => finish(true));
    editor = { finish };
    inp.focus(); inp.select();   // synchronous, so keystrokes right after the click are not lost
    setTimeout(() => { if (editor && document.activeElement !== inp) { inp.focus(); inp.select(); } }, 0);
  }
  function closeEditor(commit) { if (editor) { const e = editor; editor = null; e.finish(!!commit); return true; } return false; }
  function closeTransient() {
    if (closeEditor(false)) return true;
    if (flyouts.some(f => f.el.classList.contains('open'))) { closeFlyouts(); return true; }
    return false;
  }

  // ── toolbar ──
  const bar = document.createElement('div'); bar.id = 'dt-toolbar';
  wrap.appendChild(bar);
  const flyouts = [], toolBtns = {}, groups = [];
  const btn = (id, icon, title, onClick) => {
    const b = document.createElement('button'); b.className = 'dt-btn'; b.title = title; b.innerHTML = icon;
    b.addEventListener('click', e => { e.stopPropagation(); closeFlyouts(); onClick(); });
    toolBtns[id] = b; return b;
  };
  const sep = () => { const s = document.createElement('div'); s.className = 'dt-sep'; bar.appendChild(s); };

  function closeFlyouts() { flyouts.forEach(f => { f.el.classList.remove('open'); f.group.classList.remove('open'); }); }

  function makeGroup(id, sections, firstTool) {
    const g = document.createElement('div'); g.className = 'dt-group';
    const state = { cur: firstTool };
    const main = btn(id, IC[firstTool], core.TYPES[firstTool].label, () => core.setTool(state.cur));
    const caret = document.createElement('button'); caret.className = 'dt-caret'; caret.innerHTML = '▶'; caret.title = 'More tools';
    g.appendChild(main); g.appendChild(caret); bar.appendChild(g);
    const fly = document.createElement('div'); fly.className = 'dt-flyout'; wrap.appendChild(fly);
    sections.forEach(sec => {
      const h = document.createElement('div'); h.className = 'dt-fly-head'; h.textContent = sec[0]; fly.appendChild(h);
      sec[1].forEach(it => {
        const row = document.createElement('div'); row.className = 'dt-fly-item'; row.dataset.tool = it[0];
        row.innerHTML = IC[it[0]] + '<span>' + core.TYPES[it[0]].label + '</span><span class="k">' + it[1] + '</span>';
        row.addEventListener('click', e => { e.stopPropagation(); closeFlyouts(); state.cur = it[0]; core.setTool(it[0]); refreshUI(); });
        fly.appendChild(row);
      });
    });
    caret.addEventListener('click', e => {
      e.stopPropagation();
      const wasOpen = fly.classList.contains('open'); closeFlyouts();
      if (!wasOpen) { fly.style.top = (g.getBoundingClientRect().top - wrap.getBoundingClientRect().top) + 'px'; fly.classList.add('open'); g.classList.add('open'); }
    });
    flyouts.push({ el: fly, group: g });
    groups.push({ id, state, main, fly, tools: sections.reduce((a, s) => a.concat(s[1].map(x => x[0])), []) });
  }

  bar.appendChild(btn('cursor', IC.cursor, 'Cursor (Esc)', () => core.setTool('cursor')));
  makeGroup('trend', TREND_SECTIONS, 'trendline');
  bar.appendChild(btn('text', IC.text, 'Text', () => core.setTool('text')));
  bar.appendChild(btn('ruler', IC.ruler, 'Measure', () => core.setTool('ruler')));
  makeGroup('range', RANGE_SECTIONS, 'dprange');
  sep();
  bar.appendChild(btn('magnet', IC.magnet, 'Magnet – snap to candle open/high/low/close', () => core.setMagnet()));
  bar.appendChild(btn('lock', IC.lock, 'Lock all drawings', () => core.setLocked()));
  bar.appendChild(btn('hide', IC.eye, 'Hide all drawings', () => core.setHidden()));
  sep();
  bar.appendChild(btn('trash', IC.trash, 'Remove all drawings', () => core.clearAll()));
  document.addEventListener('mousedown', e => { if (!e.target.closest('.dt-flyout') && !e.target.closest('.dt-group')) closeFlyouts(); }, true);

  // ── settings popup ──
  const props = document.createElement('div'); props.id = 'dt-props';
  props.innerHTML =
    '<span class="dt-title" id="dt-title"></span>' +
    '<input type="color" id="dt-color" title="Colour">' +
    '<div class="dt-sw" id="dt-sw">' + SWATCHES.map(c => '<i data-c="' + c + '" style="background:' + c + '"></i>').join('') + '</div>' +
    '<div class="dt-seg" id="dt-width" title="Line width">' + [1, 2, 3, 4].map(w => '<button data-v="' + w + '">' + w + '</button>').join('') + '</div>' +
    '<div class="dt-seg" id="dt-style" title="Line style">' +
      '<button data-v="solid"><svg viewBox="0 0 30 10"><path d="M2 5h26" stroke="currentColor" stroke-width="2"/></svg></button>' +
      '<button data-v="dashed"><svg viewBox="0 0 30 10"><path d="M2 5h6M12 5h6M22 5h6" stroke="currentColor" stroke-width="2"/></svg></button>' +
      '<button data-v="dotted"><svg viewBox="0 0 30 10"><path d="M3 5h1M9 5h1M15 5h1M21 5h1M27 5h1" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"/></svg></button></div>' +
    '<div class="dt-seg" id="dt-ext"><button data-k="extL">◀ Extend left</button><button data-k="extR">Extend right ▶</button></div>' +
    '<span id="dt-textrow" style="display:none;align-items:center;gap:6px"><input class="dt-text" id="dt-text" type="text" maxlength="200" placeholder="Text…">' +
      '<select id="dt-size">' + [10, 12, 14, 18, 24, 32].map(s => '<option value="' + s + '">' + s + 'px</option>').join('') + '</select></span>' +
    '<button id="dt-del" title="Delete (Del)">' + IC.trash + '</button>';
  wrap.appendChild(props);
  const $ = id => document.getElementById(id);

  props.addEventListener('mousedown', e => e.stopPropagation());
  $('dt-color').addEventListener('input',  e => core.style({ color: e.target.value }, false));
  $('dt-color').addEventListener('change', e => core.style({ color: e.target.value }, true));
  $('dt-sw').addEventListener('click', e => { const c = e.target.dataset && e.target.dataset.c; if (c) core.style({ color: c }, true); });
  $('dt-width').addEventListener('click', e => { const b = e.target.closest('button'); if (b) core.style({ width: +b.dataset.v }, true); });
  $('dt-style').addEventListener('click', e => { const b = e.target.closest('button'); if (b) core.style({ style: b.dataset.v }, true); });
  $('dt-ext').addEventListener('click', e => {
    const b = e.target.closest('button'); if (!b) return;
    const s = core.state().sel; if (!s) return;
    const patch = {}; patch[b.dataset.k] = !s[b.dataset.k]; core.style(patch, true);
  });
  $('dt-text').addEventListener('input',  e => core.style({ text: e.target.value }, false));
  $('dt-text').addEventListener('change', e => core.style({ text: e.target.value }, true));
  $('dt-size').addEventListener('change', e => core.style({ size: +e.target.value }, true));
  $('dt-del').addEventListener('click', () => core.deleteSelected());

  function refreshUI() {
    const st = core.state();
    Object.keys(toolBtns).forEach(k => toolBtns[k].classList.remove('active'));
    if (st.tool === 'cursor') toolBtns.cursor.classList.add('active');
    else if (toolBtns[st.tool]) toolBtns[st.tool].classList.add('active');
    groups.forEach(g => {
      const inGroup = g.tools.indexOf(st.tool) >= 0;
      if (inGroup) { g.state.cur = st.tool; g.main.innerHTML = IC[st.tool]; g.main.title = core.TYPES[st.tool].label; }
      g.main.classList.toggle('active', inGroup);
      g.fly.querySelectorAll('.dt-fly-item').forEach(r => r.classList.toggle('sel', r.dataset.tool === st.tool));
    });
    toolBtns.magnet.classList.toggle('on', st.magnet);
    toolBtns.lock.classList.toggle('on', st.locked); toolBtns.lock.innerHTML = st.locked ? IC.lock : IC.unlock;
    toolBtns.hide.classList.toggle('on', st.hidden); toolBtns.hide.innerHTML = st.hidden ? IC.eyeoff : IC.eye;
    toolBtns.trash.classList.toggle('dim', st.locked);
    if (st.tool !== 'cursor') setCursor('draw'); else if (cursorKind === 'draw') setCursor(null);

    const d = st.sel;
    if (!d) { props.style.display = 'none'; return; }
    props.style.display = 'flex';
    const T = core.TYPES[d.type], isText = d.type === 'text', active = document.activeElement;
    $('dt-title').textContent = T.label;
    $('dt-color').value = d.color;
    $('dt-sw').querySelectorAll('i').forEach(i => i.classList.toggle('cur', i.dataset.c.toLowerCase() === d.color.toLowerCase()));
    $('dt-width').style.display = $('dt-style').style.display = isText ? 'none' : 'flex';
    $('dt-width').querySelectorAll('button').forEach(b => b.classList.toggle('cur', +b.dataset.v === d.width));
    $('dt-style').querySelectorAll('button').forEach(b => b.classList.toggle('cur', b.dataset.v === d.style));
    const showExt = T.ext !== 'none';
    $('dt-ext').style.display = showExt ? 'flex' : 'none';
    const bR = $('dt-ext').querySelector('[data-k=extR]'), bL = $('dt-ext').querySelector('[data-k=extL]');
    bR.style.display = T.ext === 'left' ? 'none' : ''; bL.classList.toggle('cur', !!d.extL || d.type === 'extended'); bR.classList.toggle('cur', !!d.extR);
    $('dt-textrow').style.display = isText ? 'flex' : 'none';
    if (isText) { if (active !== $('dt-text')) $('dt-text').value = d.text; $('dt-size').value = String(d.size); }
  }

  // ── mouse wiring (capture on the chart container so we can keep events away from the chart) ──
  const local = e => { const r = cont.getBoundingClientRect(); return { x: e.clientX - r.left, y: e.clientY - r.top }; };
  cont.addEventListener('mousedown', e => {
    if (!attached || e.button !== 0) return;
    closeFlyouts();
    const p = local(e);
    let handled = false; try { handled = core.onDown(p.x, p.y); } catch (err) { console.error('[drawtools] down', err); }
    if (handled) { e.preventDefault(); e.stopPropagation(); }
  }, true);
  cont.addEventListener('dblclick', e => {
    if (!attached) return;
    const p = local(e); let h = false; try { h = core.onDblClick(p.x, p.y); } catch (err) {}
    if (h) { e.preventDefault(); e.stopPropagation(); }
  }, true);
  document.addEventListener('mousemove', e => {
    if (!attached) return;
    if (!core.isBusy() && !cont.contains(e.target)) return;
    const p = local(e); try { core.onMove(p.x, p.y); } catch (err) { console.error('[drawtools] move', err); }
  });
  document.addEventListener('mouseup', e => {
    if (!attached || e.button !== 0) return;
    const p = local(e); try { core.onUp(p.x, p.y); } catch (err) { console.error('[drawtools] up', err); }
  });
  cont.addEventListener('mouseleave', () => { if (!core.isBusy() && core.state().tool === 'cursor') setCursor(null); });

  // ── keyboard ──
  function isTyping(t) {
    if (!t || !t.tagName) return false;
    const n = t.tagName;
    if (n === 'TEXTAREA' || n === 'SELECT') return true;
    if (n === 'INPUT') { const ty = (t.type || 'text').toLowerCase(); return ty !== 'color' && ty !== 'checkbox' && ty !== 'button' && ty !== 'range'; }
    return !!t.isContentEditable;
  }
  document.addEventListener('keydown', e => {
    if (!attached || isTyping(e.target)) return;
    if (e.altKey && !e.ctrlKey && !e.metaKey && !e.shiftKey && ALT_KEYS[e.code]) { e.preventDefault(); core.setTool(ALT_KEYS[e.code]); return; }
    if ((e.ctrlKey || e.metaKey) && !e.altKey) {
      if (e.code === 'KeyZ' && !e.shiftKey) { e.preventDefault(); core.undo(); }
      else if (e.code === 'KeyY' || (e.code === 'KeyZ' && e.shiftKey)) { e.preventDefault(); core.redo(); }
      return;
    }
    if (!e.ctrlKey && !e.altKey && !e.metaKey && (e.key === 'Delete' || e.key === 'Backspace') && core.hasSelection()) { e.preventDefault(); core.deleteSelected(); }
  });

  // ── public hooks used by the page ──
  window.DT = {
    attach(sym) {
      ensureCanvas(); attached = true; sig = ''; dirty = true; setCursor(null);
      core.attach(sym);
      if (!raf) raf = requestAnimationFrame(tick);
    },
    detach() {
      closeEditor(false); closeFlyouts();
      attached = false; core.detach(); setCursor(null);
      if (raf) { cancelAnimationFrame(raf); raf = null; }
      if (ctx && canvas) ctx.clearRect(0, 0, canvas.width, canvas.height);
      props.style.display = 'none';
    },
    onEscape() { return attached ? core.onEscape() : false; },
    _core: core   // exposed for console debugging / tests
  };
})();
</script>
</body>
</html>