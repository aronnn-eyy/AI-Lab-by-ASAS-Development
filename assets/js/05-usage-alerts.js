/* ---- Pop-up alerts when a budget or rate limit is nearly used up ---- */
let UA={on:true,thr:90},FIRED={};try{Object.assign(UA,JSON.parse(localStorage.getItem('tri_ualert')||'{}'));FIRED=JSON.parse(localStorage.getItem('tri_fired')||'{}')||{}}catch(e){}
if(![80,90,95].includes(+UA.thr))UA.thr=90;UA.thr=+UA.thr;
$('ualon').checked=!!UA.on;$('ualthr').value=String(UA.thr);
const saveUA=()=>{try{localStorage.setItem('tri_ualert',JSON.stringify(UA));localStorage.setItem('tri_fired',JSON.stringify(FIRED))}catch(e){}};
$('ualon').onchange=e=>{UA.on=e.target.checked;saveUA();if(UA.on)checkAlerts();else $('usalerts').querySelectorAll('.usal').forEach(closeAlert)};
$('ualthr').onchange=e=>{UA.thr=+e.target.value;saveUA();checkAlerts()};
const capF=t=>t.charAt(0).toUpperCase()+t.slice(1);
function alertItems(){const o=[];Object.keys(US.p).forEach(p=>{const r=US.p[p];if(!(r.calls||HAS[p]))return;const b=+BUD[p]||0,tot=r.today.in+r.today.out;
  if(b>0)o.push({p,kind:'bud',pct:tot/b*100,what:'daily budget',detail:'Daily budget: '+tot.toLocaleString()+' of '+b.toLocaleString()+' tokens used'+(tot>=b?'.':' ('+(b-tot).toLocaleString()+' left).')});
  if(r.rl&&nowS()-r.rl.at<900)winList(r).forEach(x=>{if(x.pct!==null)o.push({p,kind:'win:'+x.k,pct:100-x.pct,what:x.label,detail:capF(x.label)+' limit: '+fmtN(x.left)+' of '+fmtN(x.limit)+' left'+(x.reset?' ('+relReset(x.reset)+').':'.')})})});return o}
function checkAlerts(){if(!UA.on||!US)return;const now=Date.now(),day=new Date().toDateString();let ch=false;
  alertItems().forEach(it=>{const k1=it.p+'|'+it.kind+'|'+UA.thr,k2=it.p+'|'+it.kind+'|100';
    if(it.pct<UA.thr-10){if(FIRED[k1]||FIRED[k2]){delete FIRED[k1];delete FIRED[k2];ch=true}return}
    const lvl=it.pct>=100?100:it.pct>=UA.thr?UA.thr:0;if(!lvl)return;const key=lvl===100?k2:k1,f=FIRED[key];
    if(!f||(it.kind==='bud'?new Date(f).toDateString()!==day:now-f>600000)){FIRED[key]=now;ch=true;showAlert(it,lvl)}});
  if(ch)saveUA()}
function closeAlert(el){if(!el||el.classList.contains('out'))return;el.classList.add('out');setTimeout(()=>{el.remove();const h=$('usalerts');if(!h.children.length){try{h.hidePopover()}catch(e){}}},260)}
function alertsToTop(){const h=$('usalerts');try{if(h.matches(':popover-open'))h.hidePopover();h.showPopover()}catch(e){h.style.display='flex'}}
function showAlert(it,lvl){const h=$('usalerts'),crit=lvl>=100,pc=Math.min(100,it.pct),el=document.createElement('div');
  el.className='usal'+(crit?' crit':'');el.setAttribute('role','alert');el.dataset.p=it.p;
  el.innerHTML=`<i class="bi ${crit?'bi-x-octagon-fill':'bi-exclamation-triangle-fill'}" aria-hidden="true"></i><div><b>${esc(NAMES[it.p])} ${crit?'limit reached':'usage is at '+Math.floor(it.pct)+'%'}</b><span class="d">${esc(it.detail)}</span><div class="ubar"><i class="${crit?'b':'w'}" style="width:${pc}%"></i></div></div><button type="button" class="x" aria-label="Dismiss"><i class="bi bi-x-lg"></i></button><button type="button" class="mini go">View usage</button>`;
  el.querySelector('.x').onclick=()=>closeAlert(el);
  el.querySelector('.go').onclick=()=>{closeAlert(el);openDlg('usage');setTimeout(()=>{const row=document.querySelector('[data-up="'+it.p+'"]');if(row){row.scrollIntoView({behavior:'smooth',block:'center'});row.classList.remove('flash');void row.offsetWidth;row.classList.add('flash')}},420)};
  [...h.querySelectorAll('.usal')].slice(0,-2).forEach(closeAlert);h.appendChild(el);alertsToTop();
  if(!crit)setTimeout(()=>closeAlert(el),20000);try{navigator.vibrate&&navigator.vibrate(crit?[120,60,120]:90)}catch(e){}}
$('dlg').addEventListener('transitionend',e=>{if(e.target===$('dlg')&&$('dlg').open&&$('usalerts').children.length)alertsToTop()});
usLabel();usLoop();
