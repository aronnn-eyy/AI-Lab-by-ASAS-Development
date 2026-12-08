(()=>{
const PCOLORS=['#4f8ef7','#7fb77e','#d9a441','#e5655c','#b07be8','#2fb6b0','#e57fb0','#8a8f98'];
const PICONS=['person','briefcase','building','house','rocket-takeoff','code-slash','mortarboard','shop','controller','star','heart','lightning-charge'];
const KEYP=Object.keys(NAMES).filter(p=>!NOKEY[p]);
const LS={get:k=>{try{return localStorage.getItem(k)}catch(e){return null}},set:(k,v)=>{try{localStorage.setItem(k,v)}catch(e){}},del:k=>{try{localStorage.removeItem(k)}catch(e){}}};
const A=()=>KS.accts||[];
const nm=a=>a.name.includes('@')&&!SHOWMAIL?maskName(a.name):a.name;
const av=(a,c)=>`<span class="pfav${c?' '+c:''}" style="--pc:${a.color}" aria-hidden="true"><i class="bi bi-${a.icon}"></i></span>`;
function syncProfUI(cur){const p=$('shprof');if(p)p.innerHTML=(cur?'<span class="pfavw">'+av(cur,'lg')+'<span class="shedit"><i class="bi bi-pencil-fill"></i></span></span>':'<span class="pfav lg" style="--pc:var(--mut)"><i class="bi bi-person-dash"></i></span>')+`<div class="pfhm"><b>${cur?esc(nm(cur)):'No active profile'}</b><small>${cur?cur.n+' of '+KEYP.length+' AI keys saved':'Tap to create a profile'}</small></div>`}
const fk=n=>n>=1e6?(n/1e6).toFixed(1)+'M':n>=1e3?(n/1e3).toFixed(n>=1e4?0:1)+'k':String(n);
const clearShow=()=>{for(const k in SHOW)delete SHOW[k];for(const k in FULL)delete FULL[k]};
const redrawAll=()=>{drawKeys();drawAI();drawGuide()};
const redrawRows=()=>{drawAcct();Object.keys(NAMES).forEach(p=>{if(!NOKEY[p])rowKey(p)})};

/* ---------- Profiles tab ---------- */
let EDIT=null,QA=false;
function drawProfiles(){
  const L=A(),u=KS.uni||'',cur=L.find(a=>a.id===u),tot=KEYP.length,hero=$('pfhero'),list=$('pflist');
  if(hero)hero.innerHTML=cur?`<div class="pfh"><button type="button" class="pfavb" data-pf="avatar" aria-label="Edit avatar" title="Edit avatar">${av(cur,'lg')}<span class="pfedit"><i class="bi bi-pencil-fill"></i></span></button><div class="pfhm"><b>${esc(nm(cur))}</b><small>${esc(cur.note||'Active profile: every AI uses its keys')}</small><div class="pfbar" title="${cur.n} of ${tot} AIs have a key"><i style="width:${Math.round(cur.n/tot*100)}%"></i></div><small>${cur.n} of ${tot} API keys saved</small></div></div><div class="pfqa" id="pfqa"${QA?'':' hidden'}><label>Avatar colour</label><div class="pfsw">${PCOLORS.map(c=>`<button type="button" class="${c===cur.color?'on':''}" data-qc="${c}" style="--pc:${c}" aria-label="Colour ${c}"></button>`).join('')}</div><label>Avatar icon</label><div class="pfic">${PICONS.map(i=>`<button type="button" class="${i===cur.icon?'on':''}" data-qi="${i}" aria-label="Icon ${i}"><i class="bi bi-${i}"></i></button>`).join('')}</div></div>`
    :`<div class="pfh"><span class="pfav lg" style="--pc:var(--mut)"><i class="bi bi-person-dash"></i></span><div class="pfhm"><b>No active profile</b><small>Create a profile and save your keys in it, or keep using keys from config/config.php or the environment.</small></div></div>`;
  if(list)list.innerHTML=L.length?L.map(a=>{const on=a.id===u;
    const chips=KEYP.filter(p=>a.has&&a.has[p]).map(p=>`<span class="pfchip" style="--pc:${PCOL[p]||'#888'}" title="${esc(NAMES[p])} ${esc(a.hint[p]||'')}"><i class="bi bi-${PICON[p]||'key'}"></i></span>`).join('')||'<span class="pfnok">No keys yet</span>';
    return `<div class="pfcard${on?' on':''}" data-id="${a.id}">${av(a)}<div class="pfm"><div class="pft"><b>${esc(nm(a))}</b>${on?'<span class="pfbadge on">Active</span>':''}${KS.canstore===false?'':'<span class="pfbadge" title="Saved in your database; API keys are encrypted"><i class="bi bi-shield-lock"></i> Saved</span>'}</div>${a.note?`<small>${esc(a.note)}</small>`:''}<div class="pfchips">${chips}</div></div><div class="pfact">${on?'':`<button type="button" class="kb" data-pf="use" title="Use this profile" aria-label="Use ${esc(a.name)}"><i class="bi bi-check2-circle"></i></button>`}<button type="button" class="kb" data-pf="edit" title="Edit" aria-label="Edit ${esc(a.name)}"><i class="bi bi-pencil"></i></button><button type="button" class="kb del" data-pf="del" title="Delete" aria-label="Delete ${esc(a.name)}"><i class="bi bi-trash"></i></button></div></div>`}).join('')
    :'<div class="none">No profiles yet. Press New profile to add one together with its API keys.</div>';
  const b=$('pfb');if(b){const x=b.querySelector('.av');x.style.background=cur?cur.color:'';x.innerHTML='<i class="bi bi-person-gear"></i>';b.title='Settings and profile';b.setAttribute('aria-label',b.title)}
  syncProfUI(cur);drawStrip();drawPfUsage()}
function drawStrip(){const s=$('pfstrip');if(!s)return;const cur=A().find(a=>a.id===KS.uni);
  s.innerHTML=`${cur?av(cur):'<span class="pfav" style="--pc:var(--mut)"><i class="bi bi-person-dash"></i></span>'}<div class="pfhm"><b>${cur?esc(nm(cur)):'No active profile'}</b><small>${cur?cur.n+' of '+KEYP.length+' AI keys saved':'Keys come from config/config.php or the environment'}</small></div><button type="button" class="mini" id="pfs_new"><i class="bi bi-person-plus"></i> New profile</button><button type="button" class="mini" id="pfs_test" title="Sends a tiny ping (a few tokens) to every AI that has a key"><i class="bi bi-activity"></i> Test all</button>`}
async function testAll(){const box=$('pftest'),ps=KEYP.filter(p=>HAS[p]);
  if(!ps.length){toast('Save at least one API key first');return}
  const btn=$('pfs_test');if(btn)btn.disabled=true;box.hidden=false;
  box.innerHTML=ps.map(p=>`<div class="pft1" id="pt_${p}"><b>${NAMES[p]}</b><span>waiting…</span></div>`).join('');
  for(const p of ps){const row=$('pt_'+p);row.querySelector('span').textContent='testing…';
    try{const x=await api('test',{provider:p,model:curModel(p)}),r=testLine(x,p);row.className='pft1 '+(r.cls||'');row.querySelector('span').textContent=r.text}
    catch(e){row.className='pft1 bad';row.querySelector('span').textContent=e.message||'Failed'}}
  const b2=$('pfs_test');if(b2)b2.disabled=false}
function pfClose(){EDIT=null;const e=$('pfed');e.hidden=true;e.innerHTML=''}
function pfAddRow(){const d=document.createElement('div');d.className='pfrow';
  const used=[...document.querySelectorAll('#pf_rows select')].map(x=>x.value),have=EDIT&&EDIT.has||{};
  d.innerHTML=`<div class="sel"><i class="bi bi-cpu lead"></i><select aria-label="Which AI">${KEYP.map(p=>`<option value="${p}">${NAMES[p]}${FREE[p]?' (free)':''}</option>`).join('')}</select><i class="bi bi-chevron-down chev"></i></div><div class="kin"><i class="bi bi-key"></i><input type="password" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="Paste API key" aria-label="API key"></div><button type="button" class="kb" data-eye aria-label="Show or hide the key"><i class="bi bi-eye"></i></button><button type="button" class="kb del" data-x aria-label="Remove this row"><i class="bi bi-x-lg"></i></button>`;
  d.querySelector('select').value=KEYP.find(p=>!used.includes(p)&&!have[p])||KEYP.find(p=>!used.includes(p))||KEYP[0];
  $('pf_rows').appendChild(d);d.querySelector('input').focus()}
function pfOpen(id){const a=A().find(x=>x.id===id);
  EDIT={id:a?a.id:'',color:a?a.color:PCOLORS[A().length%PCOLORS.length],icon:a?a.icon:'person',has:a?a.has:{}};
  const act=a&&a.id===KS.uni,ed=$('pfed');ed.hidden=false;
  ed.innerHTML=`<h3>${a?'Edit profile':'New profile'}</h3>
<label for="pf_name">Profile name</label><input type="text" id="pf_name" maxlength="40" autocomplete="off" spellcheck="false" placeholder="e.g. Personal, Work, Client A" value="${esc(a?a.name:'')}">
<label>Colour</label><div class="pfsw" id="pf_col">${PCOLORS.map(c=>`<button type="button" class="${c===EDIT.color?'on':''}" data-c="${c}" style="--pc:${c}" aria-label="Colour ${c}"></button>`).join('')}</div>
<label>Icon</label><div class="pfic" id="pf_ic">${PICONS.map(i=>`<button type="button" class="${i===EDIT.icon?'on':''}" data-i="${i}" aria-label="Icon ${i}"><i class="bi bi-${i}"></i></button>`).join('')}</div>
<label for="pf_note">Note <small>optional</small></label><input type="text" id="pf_note" maxlength="120" autocomplete="off" placeholder="e.g. Free keys for side projects" value="${esc(a?a.note:'')}">
<label>API keys</label>${a&&a.n?`<div class="pfsaved">${KEYP.filter(p=>a.has[p]).map(p=>`<span class="pfsk">${NAMES[p]} <code>${esc(a.hint[p]||'')}</code><button type="button" data-rm="${p}" aria-label="Remove the ${NAMES[p]} key"><i class="bi bi-x"></i></button></span>`).join('')}</div>`:''}
<div id="pf_rows"></div><button type="button" class="mini" id="pf_addrow"><i class="bi bi-plus-lg"></i> Add an API key</button>
<div class="pfck"><i class="bi bi-shield-lock"></i><span>Saved in your database<small>${KS.canstore===false?'The database or the PHP openssl extension is not available, so this profile only lasts for this session. Start MySQL and enable openssl.':'API keys are encrypted (AES-256-GCM) before they are stored. A saved profile is never deleted automatically, only when you press Delete.'}</small></span></div>
${act?'':`<label class="pfck"><input type="checkbox" id="pf_use"${a?'':' checked'}><span>Use this profile for every AI</span></label>`}
<div class="row"><button type="button" class="btn ghost" id="pf_cancel">Cancel</button><button type="button" class="btn" id="pf_save">Save profile</button></div>`;
  if(!a)pfAddRow();else $('pf_name').focus();
  ed.scrollIntoView({behavior:'smooth',block:'nearest'})}
async function pfSave(){const name=$('pf_name').value.trim();if(!name){toast('Give the profile a name');$('pf_name').focus();return}
  const keys={};document.querySelectorAll('#pf_rows .pfrow').forEach(r=>{const p=r.querySelector('select').value,v=r.querySelector('input').value.trim();if(v)keys[p]=v});
  const n=Object.keys(keys).length,b=$('pf_save');b.disabled=true;
  try{const u=$('pf_use');
    const r=await api('profile',{id:EDIT.id,name,color:EDIT.color,icon:EDIT.icon,note:$('pf_note').value.trim(),remember:true,use:u?u.checked:false,keys});
    clearShow();applyKS(r);redrawAll();pfClose();toast(r.canstore===false?'"'+name+'" kept for this session only: the database or openssl is not available':'"'+name+'" saved'+(n?' with '+n+' encrypted key'+(n>1?'s':''):''))}
  catch(e){toast(e.message||'Could not save the profile');const b2=$('pf_save');if(b2)b2.disabled=false}}
$('pfhero').addEventListener('click',async e=>{const t=e.target.closest('[data-pf="avatar"],[data-qc],[data-qi]');if(!t)return;
  if(t.dataset.pf==='avatar'){QA=!QA;const q=$('pfqa');if(q)q.hidden=!QA;return}
  const a=A().find(x=>x.id===KS.uni);if(!a)return;const color=t.dataset.qc||a.color,icon=t.dataset.qi||a.icon;if(color===a.color&&icon===a.icon)return;
  try{const r=await api('profile',{id:a.id,name:a.name,color,icon,note:a.note,remember:a.remember,use:false,keys:{}});applyKS(r);redrawAll();toast('Avatar updated')}
  catch(x){toast(x.message||'Could not update the avatar')}});
$('pfnew').onclick=()=>pfOpen('');
$('pfstrip').addEventListener('click',e=>{if(e.target.closest('#pfs_new')){dtab('profiles');pfOpen('')}else if(e.target.closest('#pfs_test'))testAll()});
$('pflist').addEventListener('click',async e=>{const b=e.target.closest('[data-pf]');if(!b)return;const id=b.closest('.pfcard').dataset.id,a=A().find(x=>x.id===id);if(!a)return;
  if(b.dataset.pf==='edit')pfOpen(id);
  else if(b.dataset.pf==='use'){clearShow();await aCall({op:'use',id},'Every AI now uses '+nm(a))}
  else if(b.dataset.pf==='del'&&confirm('Delete the profile "'+nm(a)+'" and its saved keys?'+' It is removed from the database for good.')){if(EDIT&&EDIT.id===id)pfClose();await aCall({op:'delete',id},'"'+nm(a)+'" deleted')}});
$('pfed').addEventListener('click',async e=>{const t=e.target;let b;
  if(b=t.closest('[data-c]')){EDIT.color=b.dataset.c;document.querySelectorAll('#pf_col button').forEach(x=>x.classList.toggle('on',x===b))}
  else if(b=t.closest('[data-i]')){EDIT.icon=b.dataset.i;document.querySelectorAll('#pf_ic button').forEach(x=>x.classList.toggle('on',x===b))}
  else if(t.closest('#pf_addrow'))pfAddRow();
  else if(b=t.closest('[data-x]'))b.closest('.pfrow').remove();
  else if(b=t.closest('[data-eye]')){const i=b.closest('.pfrow').querySelector('input');i.type=i.type==='password'?'text':'password';b.innerHTML='<i class="bi bi-eye'+(i.type==='text'?'-slash':'')+'"></i>'}
  else if(t.closest('#pf_cancel'))pfClose();
  else if(t.closest('#pf_save'))pfSave();
  else if(b=t.closest('[data-rm]')){const p=b.dataset.rm;if(!confirm('Remove the saved '+NAMES[p]+' key from this profile?'))return;
    try{const r=await api('config',{clear:[p],acct:EDIT.id});clearShow();applyKS(r);redrawAll();b.closest('.pfsk').remove();delete EDIT.has[p];toast(NAMES[p]+' key removed')}catch(err){toast(err.message||'Could not remove the key')}}});
$('pfed').addEventListener('keydown',e=>{if(e.key==='Enter'&&e.target.id&&/^pf_(name|note)$/.test(e.target.id)||e.key==='Enter'&&e.target.tagName==='INPUT'&&e.target.closest('.pfrow')){e.preventDefault();pfSave()}else if(e.key==='Escape'&&EDIT){e.preventDefault();e.stopPropagation();pfClose()}});

/* ---------- Routing presets ---------- */
const FL=['gemini','groq','cerebras','mistral','openrouter','github','ollama'],PQ=['claude','openai','grok','gemini'];
const PRESETS={
 free:{n:'Free only',ux:FL,qa:FL,bp:FL,sp:FL,an:FL,cr:FL,fb:FL,fe:['gemini','both'],rt:['1'],imgp:['pollinations'],vdp:['storyboard'],lgo:['both']},
 balanced:{n:'Balanced',ux:['gemini',...PQ,...FL],qa:FL,bp:[...PQ,...FL],sp:[...PQ,...FL],an:FL,cr:['gemini',...PQ,...FL],fb:FL,fe:['both'],rt:['1'],imgp:['pollinations'],vdp:['veo','storyboard'],lgo:['both']},
 quality:{n:'Best quality',ux:PQ,qa:PQ,bp:PQ,sp:PQ,an:['claude','openai','gemini','grok'],cr:['claude','openai','gemini','grok'],fb:['openai','claude','groq','gemini'],fe:['both'],rt:['2'],imgp:['gemini','openai','pollinations'],vdp:['veo','storyboard'],lgo:['both']},
 speed:{n:'Fastest',ux:['groq','cerebras','gemini'],qa:['groq','cerebras','gemini'],bp:['groq','cerebras','gemini','mistral'],sp:['groq','cerebras','gemini','mistral'],an:['groq','cerebras','gemini'],cr:['groq','cerebras','gemini'],fb:['cerebras','groq','gemini'],fe:['gemini','both'],rt:['0'],imgp:['pollinations'],vdp:['storyboard'],lgo:['image','both']}};
const KEYLESS=new Set(['both','pollinations','storyboard','image','svg','none','0','1','2']);
const SELID={ux:'uxp',qa:'qap',bp:'bp',sp:'sp',an:'an',cr:'cr',fb:'fb',fe:'fe',rt:'rt',imgp:'imgp',vdp:'vdp',lgo:'lgo'};
function selOk(id,v){const el=$(SELID[id]);return !!el&&[...el.options].some(o=>o.value===v)&&(KEYLESS.has(v)||!!HAS[v]||!!NOKEY[v]||(v==='veo'&&!!HAS.gemini))}
function selSet(id,v){const el=$(SELID[id]);if(!el||el.value===v)return false;el.value=v;el.dispatchEvent(new Event('change',{bubbles:true}));return true}
$('prs').addEventListener('click',e=>{const b=e.target.closest('[data-ps]');if(!b)return;const P=PRESETS[b.dataset.ps];let n=0;
  Object.keys(SELID).forEach(id=>{const v=(P[id]||[]).find(x=>selOk(id,x));if(v!==undefined&&selSet(id,v))n++});
  const lab=[['bp','Backend'],['sp','Security'],['an','Analyzer'],['cr','Creative'],['fb','Failover']].map(([id,l])=>{const o=$(SELID[id]).selectedOptions[0];return o?l+' '+o.text:''}).filter(Boolean).join(' · ');
  $('psnote').textContent=n?'Applied '+P.n+'. '+lab+'.':P.n+': nothing to change. Save an API key in Profiles or API keys to unlock more choices.';
  toast(n?P.n+' preset applied':'Already set')});

/* ---------- Usage by profile and CSV ---------- */
function drawPfUsage(){const el=$('pfus');if(!el)return;const m=(typeof US!=='undefined'&&US&&US.acct)||{},ids=Object.keys(m);
  if(!ids.length){el.hidden=true;el.innerHTML='';return}
  el.hidden=false;const mx=Math.max(1,...ids.map(i=>m[i].week));ids.sort((a,b)=>m[b].week-m[a].week);
  el.innerHTML='<div class="ucc-hd"><b>By profile</b><small>tokens: today / 7 days</small></div>'+ids.map(id=>{const a=A().find(x=>x.id===id);
    return `<div class="pfur">${a?av(a):'<span class="pfav" style="--pc:var(--mut)"><i class="bi bi-person-x"></i></span>'}<div class="pfhm"><b>${esc(a?nm(a):'Deleted profile')}</b><div class="pfbar"><i style="width:${Math.round(m[id].week/mx*100)}%;background:${a?a.color:'var(--mut)'}"></i></div></div><span class="pfun">${fk(m[id].today)} / ${fk(m[id].week)}</span></div>`}).join('')}
const _au=applyUS;applyUS=function(j){_au(j);drawPfUsage()};
$('usexp').onclick=()=>{if(!US||!US.p){toast('No usage data yet');return}
  const q=v=>{v=String(v);if(/^[=+\-@]/.test(v))v="'"+v;return '"'+v.replace(/"/g,'""')+'"'};
  const rows=[['AI','Calls','Errors','Tokens in','Tokens out','Tokens today','Est. cost today USD','Est. cost total USD']];
  Object.keys(US.p).forEach(p=>{const r=US.p[p];rows.push([NAMES[p]||p,r.calls,r.err,r.in,r.out,((r.today||{}).in||0)+((r.today||{}).out||0),(r.cost_today||0).toFixed(4),(r.cost_total||0).toFixed(4)])});
  rows.push([]);rows.push(['Profile','Tokens today','Tokens 7 days']);
  Object.keys(US.acct||{}).forEach(id=>{const a=A().find(x=>x.id===id);rows.push([a?a.name:'Deleted profile',US.acct[id].today,US.acct[id].week])});
  const blob=new Blob([rows.map(r=>r.map(q).join(',')).join('\n')],{type:'text/csv'}),u=URL.createObjectURL(blob),l=document.createElement('a');
  l.href=u;l.download='ai-lab-usage-'+new Date().toISOString().slice(0,10)+'.csv';document.body.appendChild(l);l.click();l.remove();setTimeout(()=>URL.revokeObjectURL(u),1000);toast('Usage exported')};

/* ---------- Preferences ---------- */
const SETKEYS=['tri_target','tri_adv','tri_models','tri_ai','tri_budget','tri_chart','tri_ualert','tri_media','tri_theme','tri_dense','tri_tab','tri_deftab','tri_showmail','tri_cat'];
function drawPrefs(){
  document.querySelectorAll('#pr_theme button').forEach(b=>b.classList.toggle('on',b.dataset.v===document.documentElement.dataset.theme));
  const d=document.body.classList.contains('dense')?'1':'0';document.querySelectorAll('#pr_dense button').forEach(b=>b.classList.toggle('on',b.dataset.v===d));
  $('pr_mail').checked=!!SHOWMAIL;$('pr_tab').value=LS.get('tri_deftab')||'last'}
$('pr_theme').addEventListener('click',e=>{const b=e.target.closest('[data-v]');if(!b)return;setTheme(b.dataset.v);drawPrefs()});
$('pr_dense').addEventListener('click',e=>{const b=e.target.closest('[data-v]');if(!b)return;document.body.classList.toggle('dense',b.dataset.v==='1');LS.set('tri_dense',b.dataset.v);drawPrefs();placeThumbs(true)});
$('pr_mail').onchange=e=>{SHOWMAIL=e.target.checked;LS.set('tri_showmail',SHOWMAIL?'1':'0');redrawRows();drawProfiles()};
$('pr_tab').onchange=e=>LS.set('tri_deftab',e.target.value);
$('pr_exp').onclick=()=>{const data={};SETKEYS.forEach(k=>{const v=LS.get(k);if(v!==null)data[k]=v});
  const blob=new Blob([JSON.stringify({app:'ai-lab',v:1,at:new Date().toISOString(),data},null,2)],{type:'application/json'}),u=URL.createObjectURL(blob),l=document.createElement('a');
  l.href=u;l.download='ai-lab-settings.json';document.body.appendChild(l);l.click();l.remove();setTimeout(()=>URL.revokeObjectURL(u),1000);toast('Settings exported')};
$('pr_imp').onclick=()=>$('pr_file').click();
$('pr_file').onchange=async e=>{const f=e.target.files[0];e.target.value='';if(!f)return;
  try{const j=JSON.parse(await f.text());if(!j||j.app!=='ai-lab'||typeof j.data!=='object')throw 0;let n=0;
    SETKEYS.forEach(k=>{if(typeof j.data[k]==='string'&&j.data[k].length<200000){LS.set(k,j.data[k]);n++}});
    toast(n+' settings imported, reloading…');setTimeout(()=>location.reload(),700)}
  catch(err){toast('That file is not an AI Lab settings export')}};
$('pr_reset').onclick=()=>{if(confirm('Reset routing, models, budgets, alerts and appearance to their defaults? API keys and profiles are not touched.')){SETKEYS.forEach(k=>LS.del(k));location.reload()}};
$('pr_wipe').onclick=async()=>{const L=A();if(!L.length){toast('There are no profiles');return}
  if(!confirm('Delete all '+L.length+' profile'+(L.length>1?'s':'')+' and their saved keys? They are removed from the database for good.'))return;
  try{let r;for(const a of L)r=await api('account',{op:'delete',id:a.id});pfClose();clearShow();applyKS(r);redrawAll();toast('All profiles deleted')}catch(err){toast(err.message||'Could not delete every profile');try{applyKS(await api('config',{}));redrawAll()}catch(x){}}};

/* ---------- Wiring ---------- */
const _ak=applyKS;applyKS=function(r){_ak(r);drawProfiles()};
const _dt=dtab;dtab=function(n){_dt(n);if(n==='prefs')drawPrefs();else if(n==='profiles')drawProfiles()};
$('pfb').onclick=()=>{openDlg('config');if(innerWidth>700)dtab('profiles')};
$('setb').onclick=()=>{openDlg('config');const t=LS.get('tri_deftab');if(t&&t!=='last'&&DTABS.includes(t))dtab(t)};
if(LS.get('tri_dense')==='1')document.body.classList.add('dense');
if(LS.get('tri_showmail')==='1'){SHOWMAIL=true;redrawRows()}
drawProfiles();drawPrefs();
})();

/* ---- Settings home: live status, quick toggles, search, edge-swipe back ---- */
try{(function(){
const $$=id=>document.getElementById(id),dlg=$$('dlg');if(!dlg)return;
const txt=(id)=>{const e=$$(id);return e&&e.selectedOptions&&e.selectedOptions[0]?e.selectedOptions[0].textContent.trim():''};
const segOn=id=>{const b=document.querySelector('#'+id+' button.on');return b?b.dataset.v:''};
function subs(){
 const set=(k,t,warn)=>{const r=document.querySelector('.shr[data-k="'+k+'"]');if(!r)return;r.querySelector('.shs').textContent=t||'';r.classList.toggle('warn',!!warn)};
 try{set('pipeline',(typeof PCA!=='undefined'?PCA.filter(x=>pcOn(x[0])).length+' of '+PCA.length+' stages on':'')+(typeof pzIds==='function'?' · '+pzIds().length+' security checks':''))}catch(e){}
 try{set('routing',txt('bp')?('Backend '+txt('bp')+(txt('fb')?' · Failover '+txt('fb'):'')):'')}catch(e){}
 try{const a=[...document.querySelectorAll('#aimod .aim')];if(a.length){const on=a.filter(x=>!x.classList.contains('off')).length;set('models',on+' of '+a.length+' AIs turned on')}}catch(e){}
 try{if(typeof HAS!=='undefined'&&typeof KEYP!=='undefined'){const n=KEYP.filter(p=>HAS[p]).length;set('keys',n+' of '+KEYP.length+' keys saved'+(n?'':' · add one to start'),!n)}}catch(e){}
 try{const th=segOn('pr_theme'),dn=segOn('pr_dense');set('prefs',(th?th[0].toUpperCase()+th.slice(1)+' theme':'')+(dn==='1'?' · Compact':' · Comfortable'))}catch(e){}
 set('usage','Tokens, cost and limits');set('guide','Get started with free AIs');
 ['shq_theme:pr_theme','shq_dense:pr_dense'].forEach(p=>{const[a,b]=p.split(':');const v=segOn(b);document.querySelectorAll('#'+a+' button').forEach(x=>x.classList.toggle('on',x.dataset.v===v))});
}
$$('shq').addEventListener('click',e=>{const b=e.target.closest('button[data-v]');if(!b)return;const src=b.parentElement.id==='shq_theme'?'pr_theme':'pr_dense',t=document.querySelector('#'+src+' button[data-v="'+b.dataset.v+'"]');if(t)t.click();setTimeout(subs,60)});
['click','change','input'].forEach(ev=>dlg.addEventListener(ev,()=>setTimeout(subs,80)));
new MutationObserver(()=>subs()).observe(dlg,{attributes:true,attributeFilter:['data-view','open']});
function filt(){
 const q=$$('shsrch').value.trim().toLowerCase(),home=$$('shome');home.classList.toggle('searching',!!q);
 let any=false;
 home.querySelectorAll('.shr').forEach(r=>{const hit=!q||(r.textContent+' '+(r.dataset.kw||'')).toLowerCase().includes(q);r.hidden=!hit;if(hit)any=true});
 home.querySelectorAll('.shg').forEach(g=>{let n=g.nextElementSibling,vis=false;while(n&&!n.classList.contains('shg')&&!n.classList.contains('shnone')){if(n.classList.contains('shr')&&!n.hidden)vis=true;n=n.nextElementSibling}g.hidden=!vis});
 $$('shnone').hidden=any;
}
$$('shsrch').addEventListener('input',filt);
dlg.addEventListener('close',()=>{$$('shsrch').value='';filt()});
/* swipe from the left edge to go back to the settings list */
let sx=0,sy=0,edge=false;
dlg.addEventListener('touchstart',e=>{const t=e.touches[0];sx=t.clientX;sy=t.clientY;edge=sx<28&&innerWidth<=700&&dlg.dataset.mode==='config'&&dlg.dataset.view==='page'},{passive:true});
dlg.addEventListener('touchend',e=>{if(!edge)return;const t=e.changedTouches[0];if(t.clientX-sx>70&&Math.abs(t.clientY-sy)<60)$$('dback').click();edge=false},{passive:true});
subs();setTimeout(subs,600);
})()}catch(e){console.warn('settings home',e)}
