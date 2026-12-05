/* ---- Usage monitor: live tokens, limits and estimated cost ---- */
const USAFTER=/^(step|image|test|video_start)$/;
let US=null,usSkew=0,usLive=true,usT=null,usSoonT=null,usAt=0,BUD={};try{BUD=JSON.parse(localStorage.getItem('tri_budget')||'{}')||{}}catch(e){}
const nowS=()=>Date.now()/1000+usSkew;
const fmtN=n=>{n=+n||0;return n>=1e6?(n/1e6).toFixed(n>=1e7?0:1)+'M':n>=1e3?(n/1e3).toFixed(n>=1e4?0:1)+'k':String(Math.round(n))};
const fmtC=c=>c>0?(c<0.01?'<$0.01':'$'+c.toFixed(2)):'$0';
const agoS=t=>{if(!t)return 'never';const s=Math.max(0,Math.round(nowS()-t));return s<5?'just now':s<60?s+'s ago':s<3600?Math.round(s/60)+'m ago':s<86400?Math.round(s/3600)+'h ago':Math.round(s/86400)+'d ago'};
const relReset=v=>{v=String(v||'');if(!v)return '';if(/^\d{4}-\d\d-\d\dT/.test(v)){const s=Math.round(Date.parse(v)/1000-nowS());return s<=0?'resets now':'resets in '+(s<60?s+'s':s<3600?Math.round(s/60)+'m':Math.round(s/3600)+'h')}return 'resets in '+(/^\d+$/.test(v)?v+'s':v)};
async function uapi(a,body){if(DEMO)return DEMOAPI(a,body);const r=await fetch('?api='+a,{method:body?'POST':'GET',headers:{'Content-Type':'application/json','X-CSRF':CSRF},body:body?JSON.stringify(body):undefined});const j=await r.json();if(!r.ok)throw new Error(j.error||'Request failed');return j}
function applyUS(j){if(!j||!j.p)return;US=j;usSkew=j.now-Date.now()/1000;usAt=Date.now();drawUsage()}
async function usageRefresh(){try{applyUS(await uapi('usage'))}catch(e){}}
async function usAuto(){try{if(!HAS.openrouter||!US)return;const x=US.p.openrouter.extra;if(x&&nowS()-x.at<300)return;const r=await uapi('usage_probe',{provider:'openrouter'});if(r&&r.snap)applyUS(r.snap)}catch(e){}}
function usageSoon(){clearTimeout(usSoonT);usSoonT=setTimeout(usageRefresh,250)}
function usLoop(){clearTimeout(usT);if(usLive&&!document.hidden)usageRefresh();usT=setTimeout(usLoop,$('dlg').open?3000:15000)}
const winList=r=>{const w=(r.rl&&r.rl.w)||{};return Object.keys(w).map(k=>{const x=w[k],l=parseFloat(x.limit),m=parseFloat(x.remaining);return {k,label:k.replace(/-/g,' '),limit:l,left:m,reset:x.reset,pct:l>0&&m>=0?Math.max(0,Math.min(100,m/l*100)):null}}).filter(x=>x.limit>0||x.left>=0)};
const sevOf=pct=>pct===null?0:pct<=5?2:pct<=20?1:0;
function sev(p,r){const b=+BUD[p]||0;let s=0;if(b>0)s=sevOf(Math.max(0,100-(r.today.in+r.today.out)/b*100));winList(r).forEach(x=>{s=Math.max(s,sevOf(x.pct))});return s}
const bcls=pct=>pct<=5?'b':pct<=20?'w':'';
function usStat(p,r){const e=r.last_err||'';
  if(!r.calls)return ['idle','Key connected','no calls yet, press the arrow to check'];
  if(!e)return ['ok','Working','last call succeeded'];
  if(/\b40[13]\b|invalid.{0,12}key|incorrect api key|unauthori/i.test(e))return ['bad','Key rejected','check the key in API keys'];
  if(errPlain(e,p)[0]==='low')return ['warn','Connected \u00b7 low credit','the key works, add credit at the provider'];
  if(/\b429\b|rate/i.test(e))return ['bad','Rate limited','','rate limit'];
  if(/\b404\b|not exist|unavailable/i.test(e))return ['warn','Model unavailable','pick another model in API keys'];
  if(/curl|connect/i.test(e))return ['bad','Cannot connect',errPlain(e,p)[1]];
  return ['warn','Last call failed','see details below']}
function usCard(p){const r=US.p[p],t=r.today,tot=t.in+t.out,b=+BUD[p]||0,ws=winList(r),ex=r.extra,mx=Math.max(1,...r.days.map(d=>d[1])),s=sev(p,r);
  let h=`<div class="us s${s}" data-up="${p}"><div class="ush"><b>${NAMES[p]}</b>${FREE[p]?'<small class="free">free</small>':''}<span class="usn">${fmtN(tot)} today</span><button type="button" class="kb" data-upr="${p}" aria-label="Refresh ${NAMES[p]} limits" title="Refresh limits (${p==='openrouter'?'free':'uses a few tokens'})"><i class="bi bi-arrow-repeat"></i></button></div>`;
  const st=usStat(p,r);h+=st[3]?`<div class="uw lim"><span>${st[3]}</span><div class="ubar"><i class="b" style="width:100%"></i></div><em class="e">reached</em></div>`:`<div class="ust ${st[0]}"><b>${st[1]}</b><span>${st[2]}</span></div>`;
  h+=`<div class="usm">in ${fmtN(t.in)} · out ${fmtN(t.out)} · ${t.c} call${t.c===1?'':'s'}${t.e?' · <span class="e">'+t.e+' failed</span>':''} · all time ${fmtN(r.in+r.out)}${r.price[0]+r.price[1]>0?' · est '+fmtC(r.cost_today)+' today':''}</div>`;
  h+=`<div class="usb"><label>Daily budget<input type="number" min="0" step="1000" class="ubud" data-b="${p}" value="${b||''}" placeholder="tokens" inputmode="numeric" aria-label="${NAMES[p]} daily token budget"></label>`;
  if(b>0){const left=Math.max(0,b-tot),pc=left/b*100,hit=left<=0;h+=`<div class="ubar" title="${tot.toLocaleString()} of ${b.toLocaleString()} used"><i class="${hit?'b':bcls(pc)}" style="width:${hit?100:pc}%"></i></div><span>${hit?'<span class="e">reached</span>':fmtN(left)+' left'}</span>`}
  h+='</div>';
  ws.forEach(x=>{const hit=x.limit>0&&x.left<=0&&x.left>=0;h+=`<div class="uw"><span title="${esc(x.k)}">${esc(x.label)}</span><div class="ubar">${x.pct===null?'':`<i class="${hit?'b':bcls(x.pct)}" style="width:${hit?100:x.pct}%"></i>`}</div><em${hit?' class="e"':''}>${hit?'reached':(x.left>=0?fmtN(x.left):'?')+' / '+fmtN(x.limit)}</em>${x.reset&&!hit?`<small>${relReset(x.reset)}</small>`:''}</div>`});
  if(ex){if(ex.credits!=null){const left=Math.max(0,ex.credits-(ex.spent||0)),pc=ex.credits>0?left/ex.credits*100:0;h+=`<div class="uw"><span>balance</span><div class="ubar"><i class="${bcls(pc)}" style="width:${pc}%"></i></div><em>$${left.toFixed(2)} / $${(+ex.credits).toFixed(2)}</em><small>checked ${agoS(ex.at)}</small></div>`}
    else h+=`<div class="usm">Credits: used ${ex.used!=null?'$'+(+ex.used).toFixed(2):'?'}${ex.limit!=null?' of $'+(+ex.limit).toFixed(2)+' ('+(ex.left!=null?'$'+(+ex.left).toFixed(2)+' left':'')+')':' (no spending limit)'}${ex.free?' · free tier':''}</div>`}
  h+=`<div class="usd" title="Tokens per day, last 7 days">${r.days.map(d=>`<i style="height:${Math.max(6,d[1]/mx*100)}%" title="${d[0]}: ${d[1].toLocaleString()} tokens"></i>`).join('')}</div>`;
  h+=`<div class="usf">${r.calls?'last call '+agoS(r.last_at)+(r.last_model?' · '+esc(r.last_model):''):'no calls yet'}${r.rl?' · limits as of '+agoS(r.rl.at):(r.calls?' · no limit headers from this provider':'')}${r.last_err?'<br><span class="e" style="'+(errPlain(r.last_err,p)[0]==='low'?'color:var(--warn)':'')+'" title="'+esc(r.last_err)+'">'+esc(errPlain(r.last_err,p)[1])+'</span>':''}</div></div>`;
  return h}
function drawUsage(force){if(!US)return;const T=US.tot,ps=Object.keys(US.p),tk=T.in+T.out;
  $('tokn').textContent=fmtN(tk);
  const act=ps.filter(p=>HAS[p]||(NOKEY[p]&&US.p[p].calls));let worst=0;act.forEach(p=>{worst=Math.max(worst,sev(p,US.p[p]))});
  $('tokchip').className='tokchip'+(worst===2?' bad':worst===1?' warn':'');$('tokchip').title='Tokens today: '+tk.toLocaleString()+' · '+T.calls+' calls. Tap for details';
  const tl=(a,b,c)=>`<div class="ustile"><small>${a}</small><b>${b}</b><span>${c}</span></div>`;
  $('ustiles').innerHTML=tl('Tokens today',fmtN(tk),'in '+fmtN(T.in)+' · out '+fmtN(T.out))+tl('Calls today',T.calls,T.err?T.err+' failed':'no errors')+tl('Last 7 days',fmtN(T.week),'tokens')+tl('Est. cost today',fmtC(T.cost),'all time '+fmtC(T.tcost));
  checkAlerts();drawChart(false);
  const ae=document.activeElement;if(!force&&ae&&ae.classList&&ae.classList.contains('ubud'))return;
  const fl=USF==='today'?act.filter(p=>US.p[p].today.in+US.p[p].today.out>0):USF==='alerts'?act.filter(p=>sev(p,US.p[p])>0):act;
  const order=fl.sort((a,b)=>(US.p[b].today.in+US.p[b].today.out)-(US.p[a].today.in+US.p[a].today.out));
  $('uslist').innerHTML=order.length?order.map(usCard).join(''):'<div class="none">'+(USF==='all'?'No API key connected yet. Add one in the API keys tab and its usage will show here.':USF==='today'?'Nothing used today.':'No alerts. Everything has room left.')+'</div>';
  $('uslog').innerHTML=US.log.length?US.log.map(x=>`<div class="ul"><small>${new Date(x.t*1000).toLocaleTimeString()}</small><b>${NAMES[x.p]||x.p}</b><small>${esc(x.m||'')}</small><em>${x.ok?fmtN(x.in)+' → '+fmtN(x.out):'<span class="e">failed '+x.code+'</span>'}</em><small>${x.ms} ms</small></div>`).join(''):'<p class="note">No calls recorded yet.</p>'}
function usLabel(){const l=$('uslive');l.className='live'+(usLive?' on':'');l.textContent=usLive?(usAt?'Live · updated '+Math.max(0,Math.round((Date.now()-usAt)/1000))+'s ago':'Live'):'Paused';$('uspause').innerHTML=usLive?'<i class="bi bi-pause-fill"></i> Pause live':'<i class="bi bi-play-fill"></i> Resume live'}
setInterval(usLabel,1000);
$('usref').onclick=async()=>{await usageRefresh();toast('Usage refreshed')};
$('uspause').onclick=()=>{usLive=!usLive;usLabel();if(usLive)usLoop()};
$('usreset').onclick=async()=>{if(!confirm('Clear all recorded usage?'))return;try{applyUS(await uapi('usage_reset',{}));toast('Usage cleared')}catch(e){toast(e.message)}};
$('uslist').addEventListener('click',async e=>{const b=e.target.closest('[data-upr]');if(!b||b.disabled)return;const p=b.dataset.upr;b.disabled=true;b.classList.add('spin');
  try{const r=await uapi('usage_probe',{provider:p});applyUS(r.snap);toast(r.ok?NAMES[p]+' limits refreshed':NAMES[p]+': '+testLine(r,p).text)}catch(err){toast(err.message)}
  b.disabled=false;b.classList.remove('spin')});
$('uslist').addEventListener('change',e=>{const i=e.target.closest('.ubud');if(!i)return;BUD[i.dataset.b]=Math.max(0,parseInt(i.value,10)||0);try{localStorage.setItem('tri_budget',JSON.stringify(BUD))}catch(x){}FIRED={};saveUA();drawUsage(true)});
$('tokchip').onclick=()=>openDlg('usage');
document.addEventListener('visibilitychange',()=>{if(!document.hidden&&usLive)usLoop()});
