/* ---- Settings tabs and usage filter ---- */
let USF='all',DTAB='routing';try{DTAB=localStorage.getItem('tri_tab')||'routing'}catch(e){}
if(!['routing','pipeline','models','keys','usage','backup','guide'].includes(DTAB))DTAB='routing';
const DTABS=['profiles','routing','pipeline','models','keys','usage','prefs','backup','guide'];
function moveThumb(box,btn,instant){const t=box.querySelector('.thumb');if(!t||!btn||!btn.offsetWidth)return;
  const first=!t.dataset.ready;if(instant||first)t.classList.add('nt');
  t.style.width=btn.offsetWidth+'px';t.style.transform='translateX('+btn.offsetLeft+'px)';
  if(instant||first){void t.offsetWidth;t.classList.remove('nt');t.dataset.ready='1'}}
function placeThumbs(instant){moveThumb($('usrng'),$('usrng').querySelector('.on'),instant);moveThumb($('dtabs'),$('dtabs').querySelector('[aria-selected=true]'),instant);moveThumb($('usflt'),$('usflt').querySelector('.on'),instant)}
/* Configuration (routing, models, API keys, guide) and Analytics (usage) are two separate views of the same panel */
function openDlg(m){const d=$('dlg');d.dataset.mode=m;document.body.classList.remove('showside');document.querySelectorAll('#dtabs .dt').forEach(b=>{b.hidden=m==='usage'?b.dataset.t!=='usage':b.dataset.t==='usage'});d.setAttribute('aria-label',m==='usage'?'Analytics':'Configuration');if(!d.open)d.showModal();dtab(m==='usage'?'usage':(DTAB==='usage'?'routing':DTAB));placeThumbs(true);d.dataset.view=(m==='config'&&innerWidth<=700)?'home':'page';setDT();if(d.dataset.view==='home')d.scrollTo({top:0})}
function setDT(){const d=$('dlg'),h=d.dataset.view==='home',T={profiles:'Profiles',routing:'Routing',pipeline:'Pipeline',models:'AI models',keys:'API keys',usage:'Usage',prefs:'Preferences',backup:'Access backup',guide:'Setup guide'};$('dtitle').textContent=h?'Settings':(T[DTAB]||'Settings')}
function dtab(n){const prev=DTAB,was=DTABS.indexOf(prev),dir=DTABS.indexOf(n)>=was?'tin-r':'tin-l';DTAB=n;$('dlg').dataset.view='page';setDT();try{localStorage.setItem('tri_tab',n)}catch(e){}
  document.querySelectorAll('#dlg [data-tab]').forEach(c=>{const show=c.dataset.tab===n;if(show&&c.hidden&&prev!==n&&$('dlg').open){c.classList.remove('tin-r','tin-l');void c.offsetWidth;c.classList.add(dir);c.addEventListener('animationend',()=>c.classList.remove('tin-r','tin-l'),{once:true})}c.hidden=!show});
  document.querySelectorAll('#dtabs .dt').forEach(b=>{const on=b.dataset.t===n;b.setAttribute('aria-selected',on);b.tabIndex=on?0:-1;if(on&&$('dlg').open)b.scrollIntoView({block:'nearest',inline:'center',behavior:'smooth'})});
  if($('dlg').open){placeThumbs(false);$('dlg').scrollTo({top:0,behavior:'smooth'})}
  if(n==='usage'){usageRefresh().then(usAuto);drawChart(true)}
  if(n==='pipeline'&&typeof pzDrawSettings==='function')pzDrawSettings();
  if(n==='backup')abStatus()}
