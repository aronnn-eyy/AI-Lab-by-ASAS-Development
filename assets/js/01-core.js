const $=id=>document.getElementById(id);
const NAMES={groq:'Groq',github:'GitHub Models',openrouter:'OpenRouter',cerebras:'Cerebras',mistral:'Mistral',ollama:'Ollama (local)',gemini:'Gemini',grok:'Grok',claude:'Claude',openai:'ChatGPT',codex:'Codex'};
const STK=id=>id==='auto'?{label:'Auto: best fit for my request',run:['Follow the setup notes in docs/BACKEND.md for the stack the agents chose.'],fe:'frontend/index.html',be:'backend'}:(STACKS[id]||STACKS['php-mysql']||{label:id,run:[],fe:'public/index.html',be:'api'});
const SRV=id=>TG.servers[id]||{label:'Best-fit server',mode:'local',run:[],desc:''};let envMode='local';
function fillLang(){$('lang').innerHTML='<option value="auto">Auto: best fit</option>'+Object.keys(TG.languages).map(k=>`<option value="${k}">${esc(TG.languages[k].label)}</option>`).join('')}
function fillStacks(){const L=$('lang').value,keep=$('stack').value,g={};
 Object.keys(STACKS).filter(k=>L==='auto'||STACKS[k].lang===L).forEach(k=>{(g[STACKS[k].group]=g[STACKS[k].group]||[]).push(k)});
 $('stack').innerHTML='<option value="auto">Auto: best fit for my request</option>'+Object.keys(g).map(n=>`<optgroup label="${n}">`+g[n].map(k=>`<option value="${k}">${STACKS[k].label}</option>`).join('')+'</optgroup>').join('');
 const has=[...$('stack').options].map(o=>o.value);$('stack').value=has.includes(keep)?keep:(has[1]||'auto')}
function fillCss(){$('css').innerHTML=Object.keys(TG.styles||{}).map(k=>`<option value="${k}">${esc(TG.styles[k].label)} — ${esc(TG.styles[k].desc)}</option>`).join('')||'<option value="native">Native CSS</option>'}
function fillServers(){const L=$('lang').value,keep=$('srv').value,ids=Object.keys(TG.servers).filter(k=>TG.servers[k].mode===envMode&&(L==='auto'||TG.servers[k].langs.includes(L)));
 $('srv').innerHTML=ids.map(k=>`<option value="${k}">${esc(TG.servers[k].label)}</option>`).join('')||'<option value="auto">Auto: best fit</option>';$('srv').value=ids.includes(keep)?keep:(ids[0]||'auto')}
function drawTarget(){document.querySelectorAll('#envseg button').forEach(b=>b.classList.toggle('active',b.dataset.m===envMode));const v=SRV($('srv').value),l=TG.languages[$('lang').value],k=STACKS[$('stack').value],ch=(c,i,t)=>`<span class="badge ${c}"><i class="bi bi-${i}"></i>${esc(t)}</span>`;
 $('tchips').innerHTML=ch(envMode==='online'?'ok':'',envMode==='online'?'cloud':'pc-display',envMode==='online'?'Online':'Localhost')+ch('','code-slash',l?l.label:'Auto')+ch('','stack',k?k.label:'Auto stack')+ch('','hdd-network',v.label)+(TG.styles&&TG.styles[$('css').value]?ch('','palette',TG.styles[$('css').value].label):'');$('tlab').textContent=(l?l.label:'Auto')+' · '+v.label+(TG.styles&&TG.styles[$('css').value]?' · '+TG.styles[$('css').value].label:'');$('tbtn').title=$('tbtn').ariaLabel='Build target: '+$('tlab').textContent;
 $('tinfo').innerHTML='<p class="note tdesc">'+esc((k?k.desc+' ':'')+v.label+': '+(v.desc||''))+'</p>'+(v.run&&v.run.length?'<ol class="list-group list-group-numbered">'+v.run.map(x=>'<li class="list-group-item">'+esc(x.replace(/\{n\}/g,'my-site'))+'</li>').join('')+'</ol>':'');if(typeof drawCatOpts==='function')drawCatOpts();if(typeof advChips==='function')advChips()}
function saveTarget(){drawTarget();$('tbtn').title='Build target: '+$('lang').selectedOptions[0].text+' · '+SRV($('srv').value).label;try{localStorage.setItem('tri_target',JSON.stringify({m:envMode,l:$('lang').value,s:$('stack').value,v:$('srv').value,c:$('css').value}))}catch(e){}}
(function(){fillLang();fillCss();let t={};try{t=JSON.parse(localStorage.getItem('tri_target')||'{}')||{}}catch(e){}
 envMode=t.m==='online'?'online':'local';$('lang').value=TG.languages[t.l]||t.l==='auto'?t.l:'php';fillStacks();if(t.s)$('stack').value=t.s;if(!$('stack').value)fillStacks();
 fillServers();if(t.v)$('srv').value=t.v;if(!$('srv').value)fillServers();if(t.c&&TG.styles&&TG.styles[t.c])$('css').value=t.c;else if(TG.styles&&TG.styles.native)$('css').value='native';drawTarget();
 $('lang').onchange=()=>{fillStacks();fillServers();saveTarget()};$('stack').onchange=saveTarget;$('srv').onchange=saveTarget;$('css').onchange=saveTarget;
 document.querySelectorAll('#envseg button').forEach(b=>b.onclick=()=>{envMode=b.dataset.m;fillServers();saveTarget()})})();
const FREE={groq:1,github:1,openrouter:1,cerebras:1,mistral:1,ollama:1,gemini:1};const NOKEY={ollama:1};
/* Model choice per AI: shown instead of the "free" badge once a key is saved (or for no-key AIs such as Ollama) */
const ready=p=>!!(HAS[p]||NOKEY[p]);
const curModel=p=>(KS.models&&KS.models[p])||MDEF[p]||'';
const mLabel=(p,id)=>{const m=(MC[p]||[]).find(x=>x[0]===id);return m?m[1]:id};
function modelOpts(p){const cur=curModel(p),L=MC[p]||[],inCat=L.some(x=>x[0]===cur);
  return L.map(x=>`<option value="${esc(x[0])}"${x[0]===cur?' selected':''}>${esc(x[1])}${x[2]?' · free':''}</option>`).join('')+(inCat||!cur?'':`<option value="${esc(cur)}" selected>${esc(cur)} (custom)</option>`)+'<option value="__custom">Custom model id…</option>'}
const MLS=(()=>{try{return JSON.parse(localStorage.getItem('tri_models')||'{}')||{}}catch(e){return {}}})();
const mSaveLS=()=>{try{localStorage.setItem('tri_models',JSON.stringify(MLS))}catch(e){}};
/* AI models: switch each AI on or off and choose which functions it may do */
const ROLES=[['ux','UI/UX','plans layout and design'],['fe','Frontend','builds the page'],['be','Backend','backend plan and schema'],['se','Security','security review'],['qa','QA','tests and bug hunt'],['an','Analyzer','reads each message first'],['cr','Creative','director, SVG logos, writer'],['fb','Failover','backup when another AI fails']];
const RSEL={ux:'uxp',fe:'fe',be:'bp',se:'sp',qa:'qap',an:'an',cr:'cr',fb:'fb'},PREF=['openai','gemini','claude','grok','codex','groq','github','openrouter','cerebras','mistral','ollama'],DEFSEL={ux:'gemini',be:'claude',se:'claude',qa:'groq',an:'claude',cr:'claude',fb:'groq'};
let AI={};try{AI=JSON.parse(localStorage.getItem('tri_ai')||'{}')||{}}catch(e){}AI.on=AI.on||{};AI.roles=AI.roles||{};AI.sel=AI.sel||{};
const aiSave=()=>{try{localStorage.setItem('tri_ai',JSON.stringify(AI))}catch(e){}};
const aiOn=p=>AI.on[p]!==false,aiRole=(p,r)=>aiOn(p)&&!(AI.roles[p]&&AI.roles[p][r]===false),capable=r=>PREF.filter(p=>NAMES[p]&&aiRole(p,r)),optTx=p=>NAMES[p]+(ready(p)&&curModel(p)?' · '+mLabel(p,curModel(p)):FREE[p]?' (free)':'');
/* AIs that can answer right now: switched on and holding a key (or needing none) */
const liveAIs=()=>PREF.filter(p=>NAMES[p]&&aiOn(p)&&ready(p));
function fillRoles(){
  const none='<option value="" selected disabled>No AI assigned</option>';
  ROLES.forEach(([r])=>{const el=$(RSEL[r]),L=capable(r);let h,keep=AI.sel[r]!==undefined?AI.sel[r]:(DEFSEL[r]||'both');
    if(r==='fe'){h=L.length?(L.length>1?'<option value="both">Auto: '+L.slice(0,2).map(p=>NAMES[p]).join(' + ')+'</option>':'')+L.map(p=>`<option value="${p}">${optTx(p)} only</option>`).join(''):none;
      if(!L.length)keep='';else if(L.length<2||(keep!=='both'&&!L.includes(keep)))keep=L.length<2?L[0]:'both'}
    else if(r==='fb'){h=L.map(p=>`<option value="${p}">${optTx(p)}</option>`).join('')+'<option value="none">Off</option>';if(keep!=='none'&&!L.includes(keep))keep=L.includes('groq')?'groq':'none'}
    else{h=L.length?L.map(p=>`<option value="${p}">${optTx(p)}</option>`).join(''):none;if(!L.length)keep='';else if(!L.includes(keep))keep=L.includes(DEFSEL[r])?DEFSEL[r]:L[0]}
    el.innerHTML=h;el.value=keep});
  const im=$('imgp'),iv=im.value,ia=[['pollinations','Pollinations (free)'],['gemini','Gemini image'],['openai','ChatGPT image']].filter(([k])=>k==='pollinations'||aiOn(k));
  im.innerHTML=ia.map(([k,l])=>`<option value="${k}">${l}</option>`).join('');im.value=ia.some(([k])=>k===iv)?iv:'pollinations';
  const vd=$('vdp'),vv=vd.value;vd.innerHTML=(aiOn('gemini')?'<option value="veo">Veo (Gemini key)</option>':'')+'<option value="storyboard">Storyboard only (free)</option>';vd.value=[...vd.options].some(o=>o.value===vv)?vv:vd.options[0].value;
  $('outage').innerHTML='<option value="none">Off</option>'+PREF.filter(aiOn).map(p=>`<option value="${p}">Fail ${NAMES[p]}</option>`).join('')}
function drawAI(){
  $('aimod').innerHTML=PREF.map(p=>{const on=aiOn(p);return `<div class="aim${on?'':' off'}"><div class="aih"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="ao_${p}" data-ao="${p}" ${on?'checked':''}><label class="form-check-label" for="ao_${p}">${NAMES[p]}</label></div>${ready(p)&&(MC[p]||[]).length?`<div class="sel msel"><i class="bi bi-stars lead"></i><select class="form-select form-select-sm mpick" data-am="${p}" aria-label="Model for ${NAMES[p]}" ${on?'':'disabled'}>${modelOpts(p)}</select><i class="bi bi-chevron-down chev"></i></div>`:FREE[p]?'<small class="free">free</small>':''}<span class="ks">${NOKEY[p]?'no key needed':(HAS[p]?'key saved':'no key yet')}</span><i class="dot ${HAS[p]||NOKEY[p]?'on':''}"></i></div><div class="air">${ROLES.map(([k,l,t])=>`<button type="button" class="rc${aiRole(p,k)?' on':''}" data-ar="${p}:${k}" title="${l}: ${t}" aria-pressed="${aiRole(p,k)}" ${on?'':'disabled'}>${l}</button>`).join('')}</div></div>`}).join('');
  const miss=ROLES.filter(([r])=>r!=='fb'&&!capable(r)).map(x=>x[1]);const w=$('aiwarn');w.hidden=!miss.length;w.textContent=miss.length?'No AI is assigned to: '+miss.join(', ')+'. Messages that need it will stop with a message until you turn one on.':''}
function aiApply(){fillRoles();drawAI()}
$('aimod').addEventListener('change',e=>{const t=e.target.closest('[data-ao]');if(!t)return;AI.on[t.dataset.ao]=t.checked;aiSave();const card=t.closest('.aim');if(card){card.classList.toggle('off',!t.checked);card.querySelectorAll('.rc,.mpick').forEach(x=>x.disabled=!t.checked)}clearTimeout(window._aiT);window._aiT=setTimeout(aiApply,340)});
$('aimod').addEventListener('click',e=>{const b=e.target.closest('[data-ar]');if(!b||b.disabled)return;const [p,r]=b.dataset.ar.split(':');AI.roles[p]=AI.roles[p]||{};AI.roles[p][r]=!aiRole(p,r);aiSave();aiApply()});
$('aiall').onclick=()=>{AI.on={};aiSave();aiApply()};
$('aifree').onclick=()=>{PREF.forEach(p=>AI.on[p]=!!FREE[p]);aiSave();aiApply()};
$('aireset').onclick=()=>{AI={on:{},roles:{},sel:{}};aiSave();aiApply()};
Object.keys(RSEL).forEach(r=>$(RSEL[r]).addEventListener('change',()=>{AI.sel[r]=$(RSEL[r]).value;aiSave()}));
fillRoles();drawAI();
/* Pipeline settings: switch each pipeline agent on or off, and switch failover on or off (saved on this device) */
/* The stages come from config/pipeline.json (sent by the server as PIPE), so a new stage needs no change here. */
const PIPEX=(typeof PIPE!=='undefined'&&PIPE&&PIPE.order&&PIPE.stages)?PIPE:{order:['frontend','backend','security'],stages:{frontend:{label:'Frontend Agent',short:'FE',tag:'builds the page',on:true},backend:{label:'Backend Agent',short:'BE',tag:'backend plan and schema',on:true},security:{label:'Security Agent',short:'SE',tag:'security review',on:true}},presets:{},sec:{cats:{},items:[],presets:{}}};
const PCA=PIPEX.order.map(k=>[k,PIPEX.stages[k].label,PIPEX.stages[k].tag||'']);
let PC={};try{PC=JSON.parse(localStorage.getItem('tri_pipe')||'{}')||{}}catch(e){}PC.agents=PC.agents||{};if(PC.failover===undefined)PC.failover=true;if(PC.chain===undefined)PC.chain=true;
const pcSave=()=>{try{localStorage.setItem('tri_pipe',JSON.stringify(PC))}catch(e){}},pcOn=a=>PC.agents[a]===undefined?(PIPEX.stages[a]?PIPEX.stages[a].on!==false:true):PC.agents[a]!==false;
function drawPC(){const sw=(id,k,l,t,on,dis)=>`<div class="aim${on&&!dis?'':' off'}"><div class="aih"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="${id}" data-pc="${k}" ${on?'checked':''} ${dis?'disabled':''}><label class="form-check-label" for="${id}">${l}</label></div><span class="ks">${t}</span></div></div>`;
  $('pcfg').innerHTML='<label>Pipeline stages</label><p class="note">'+PCA.filter(x=>pcOn(x[0])).length+' of '+PCA.length+' stages are on. Turn stages on or off, pick the AI for each, and choose the security checklist in the <button type="button" class="lnk" data-go="pipeline">Pipeline tab</button>.</p>'
    +'<label>Failover</label><p class="note">When off, a failed agent stops with an error. It is not retried on another AI, so a slow or offline AI (for example local Ollama) cannot delay the run.</p><div class="aimod">'+sw('pc_fo','failover','Failover enabled','move to a backup AI when one fails',PC.failover)+sw('pc_ch','chain','Try other active AIs','after the chosen backup also fails',PC.chain,!PC.failover)+'</div>';
  $('fb').disabled=!PC.failover}
$('pcfg').addEventListener('click',e=>{const g=e.target.closest('[data-go]');if(g&&typeof dtab==='function')dtab(g.dataset.go)});
$('pcfg').addEventListener('change',e=>{const t=e.target.closest('[data-pc]');if(!t)return;const k=t.dataset.pc;
  if(k.startsWith('a:')){const a=k.slice(2);if(!t.checked&&PCA.filter(x=>x[0]!==a&&pcOn(x[0])).length===0){t.checked=true;toast('At least one pipeline agent must stay on');return}PC.agents[a]=t.checked}
  else PC[k]=t.checked;pcSave();drawPC()});
drawPC();
const IC={},ROLE={};PIPEX.order.forEach(k=>{IC[k]=PIPEX.stages[k].short||k.slice(0,2).toUpperCase();ROLE[k]=PIPEX.stages[k].label||k});
let last=null,sel=0,tab='out';
async function api(a,body){
  if(a==='step'&&body&&ACTIMG.length&&['analyst','ux','frontend','writer','director','vector'].includes(body.agent))body={...body,images:ACTIMG};
  const r=await fetch('?api='+a,{method:body?'POST':'GET',headers:{'Content-Type':'application/json','X-CSRF':CSRF},body:body?JSON.stringify(body):undefined,signal:ctl?ctl.signal:undefined});
  const j=await r.json();if(r.status===401&&j.locked){location.reload();return}if(!r.ok)throw new Error(j.error||'Request failed');if(USAFTER.test(a))usageSoon();if(a==='step'&&j&&Array.isArray(j.skills)&&typeof skNote==='function')skNote(j.skills);if(a==='step'&&j&&j.images_skipped&&!api.w){api.w=1;toast('This AI cannot read images, so it used your text only. Pick Gemini, ChatGPT or Claude for image input.')}return j;
}
const PICON={groq:'lightning-charge',github:'github',openrouter:'diagram-3',cerebras:'cpu',mistral:'wind',ollama:'pc-display',gemini:'stars',grok:'twitter-x',claude:'asterisk',openai:'chat-dots',codex:'code-slash'};
const SHOW={},FULL={};let SHOWMAIL=false;
function maskName(n){n=String(n||'');const at=n.indexOf('@'),loc=at>0?n.slice(0,at):n,dom=at>0?n.slice(at):'';if(loc.length<2)return n;const k=Math.min(6,Math.ceil(loc.length/2));let m=loc.slice(0,k)+'•'.repeat(Math.min(4,loc.length-k))+dom;if(m.length>22){const shortDom=dom.length>10?dom.slice(0,8)+'…':dom;m=loc.slice(0,4)+'•••'+shortDom}return m}
function acctLabel(id){const n=acctName(id);return SHOWMAIL?n:maskName(n)}
const SRCL={session:'Saved in this session',config:'From config/config.php',env:'From the environment',alias:'Reusing your ChatGPT key'};
function applyKS(r){KS=r;HAS=r.has;drawAcct();if(typeof relabel==='function')relabel()}
function rowKey(p){
  const has=!!HAS[p],src=(KS.src||{})[p]||'',hint=(KS.hint||{})[p]||'',show=!!SHOW[p],e=$('k_'+p);
  if(!e)return;const typed=e.value.trim()!=='';
  e.type='password';
  const full=show&&FULL[p]?FULL[p]:'';
  e.placeholder=p==='codex'&&!has?'uses OpenAI key if empty':has?(show?(full||hint):(SHOW[p]===false?'•'.repeat(12)+' (hidden)':hint)):'API key';
  e.classList.toggle('kshown',has&&!typed&&SHOW[p]!==false);
  const r=$('kr_'+p),eye=r.querySelector('[data-kv]'),sv=r.querySelector('[data-ks]'),rm=r.querySelector('[data-kr]'),st=r.querySelector('.kst');
  eye.innerHTML='<i class="bi bi-eye'+(show?'-slash':'')+'"></i>';eye.setAttribute('aria-label',(show?'Hide ':'Show ')+NAMES[p]+' key');eye.setAttribute('aria-pressed',show);
  eye.disabled=!typed&&!has;
  sv.disabled=!typed;sv.classList.toggle('dirty',typed);
  rm.hidden=src!=='acct';
  const pk=(KS.pick||{})[p]||'',AK=(KS.accts||[]).filter(a=>a.has&&a.has[p]),sw=r.querySelector('.ksw');
  if(sw){sw.hidden=AK.length<2;const un=KS.uni||'',se=sw.querySelector('select');
    se.innerHTML='<option value="">Active profile'+(un?' · '+esc(acctLabel(un))+(AK.some(a=>a.id===un)?'':' (no key)'):'')+'</option>'+AK.map(a=>`<option value="${a.id}">${esc(SHOWMAIL?a.name:maskName(a.name))} · ${a.hint[p]||''}</option>`).join('');se.value=AK.some(a=>a.id===pk)?pk:''}
  const sI=(ic,t)=>'<i class="bi bi-'+ic+'"></i><span>'+esc(t)+'</span>';
  st.innerHTML=typed?sI('exclamation-circle','Not saved yet. Press the disk icon or Enter.'):has?(src==='acct'?sI(pk?'arrow-left-right':'check-circle-fill','Using the key of '+acctLabel((KS.use||{})[p])+(pk?' (changed for this AI only)':'')):sI('check-circle-fill',SRCL[src]||'Saved')):'';
  st.className='kst'+(typed?' dirty':has?' ok':'');
  r.classList.toggle('has',has);r.classList.toggle('dirty',typed);
  r.querySelector('.dot').classList.toggle('on',has);drawModel(p)}
function drawKeys(){$('keys').innerHTML=Object.keys(NAMES).map(p=>`<div class="kr" id="kr_${p}"><span class="kpi" style="--pc:${PCOL[p]||'var(--blue)'}" aria-hidden="true"><i class="bi bi-${PICON[p]||'key'}"></i></span><div class="kbody"><div class="kt"><span class="knm">${NAMES[p]}</span>${FREE[p]?'<small class="kfree">free</small>':''}</div><div class="kline">${NOKEY[p]?'<div class="kin"><i class="bi bi-check2-circle"></i><input type="text" disabled placeholder="No key needed, runs on your machine"></div><i class="dot on"></i></div>':`<div class="kin"><i class="bi bi-key"></i><input type="password" id="k_${p}" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="Paste your ${NAMES[p]} API key"></div><button type="button" class="kb" data-kv="${p}" title="Show or hide this key"><i class="bi bi-eye"></i></button><button type="button" class="kb" data-ks="${p}" aria-label="Save ${NAMES[p]} key" title="Save only this key"><i class="bi bi-floppy"></i></button><button type="button" class="kb del" data-kr="${p}" aria-label="Remove saved ${NAMES[p]} key" title="Remove the saved key" hidden><i class="bi bi-trash"></i></button><i class="dot"></i></div><div class="ksw" hidden><span class="swl"><i class="bi bi-arrow-left-right"></i> Use key from</span><div class="sel"><i class="bi bi-person lead"></i><select data-kp="${p}" aria-label="Account used for ${NAMES[p]}"></select><i class="bi bi-chevron-down chev"></i></div></div><div class="kst" aria-live="polite"></div>`}<div class="kmw" hidden></div></div></div>`).join('');
  Object.keys(NAMES).forEach(p=>{if(!NOKEY[p])rowKey(p)});
  $('keynote').textContent=DEMO?'Demo mode: keys are not used or stored. Real calls run in the PHP build.':'Keys are saved in your database, encrypted, inside a profile (Profiles tab), and are never deleted automatically. Saved keys appear as a half-hidden preview. Eye: show or hide the full key. Disk: save the key you typed. Bin: remove the saved key.'}
function acctName(id){const a=(KS.accts||[]).find(x=>x.id===id);return a?a.name:''}
function drawAcct(){const h=$('ah');if(!h)return;const A=KS.accts||[],u=KS.uni||'';
  h.innerHTML=`<label for="uni"><i class="bi bi-person-badge"></i> Active profile <small style="font-weight:400;color:var(--mut)">· every AI uses its keys</small></label><div class="sel"><i class="bi bi-person-badge lead"></i><select id="uni" aria-label="Active profile"><option value="">None: use config/config.php / environment keys</option>${A.map(a=>`<option value="${a.id}"${a.id===u?' selected':''}>${esc(SHOWMAIL?a.name:maskName(a.name))} (${a.n} key${a.n===1?'':'s'})</option>`).join('')}</select><i class="bi bi-chevron-down chev"></i></div><button type="button" class="kb" id="aeye" title="Show or hide the full email" aria-label="${SHOWMAIL?'Hide':'Show'} full username" aria-pressed="${SHOWMAIL}"${u?'':' disabled'}><i class="bi bi-eye${SHOWMAIL?'-slash':''}"></i></button><button type="button" class="kb" id="aadd" title="Add a profile" aria-label="Add a profile"><i class="bi bi-person-plus"></i></button><button type="button" class="kb" id="aren" title="Rename this profile" aria-label="Rename this profile"${u?'':' disabled'}><i class="bi bi-pencil"></i></button><button type="button" class="kb del" id="adel" title="Delete this profile and its keys" aria-label="Delete this profile"${u?'':' disabled'}><i class="bi bi-trash"></i></button>`;
  $('anote').innerHTML=u?'Every AI uses the keys of <b>'+esc(acctLabel(u))+'</b>. Keys you save below are stored under this profile. An AI with no key here falls back to config/config.php or the environment. To change just one AI, use <b>Use key from</b> under its row. Picking the universal account again puts every AI back on it.':'Create a profile for each account and save its keys. Pick one here and every AI uses that profile\'s keys. Typing a key with no profile creates one called <b>Default</b>. Open the Profiles tab for colours, notes and keeping profiles after you close the browser.'}
let AMODE='';
function aOpen(m){AMODE=m;$('anew').hidden=false;const i=$('aname');i.value=m==='rename'?acctName(KS.uni):'';i.focus();i.select()}
function aClose(){$('anew').hidden=true;AMODE=''}
async function aCall(body,msg){try{applyKS(await api('account',body));drawKeys();drawAI();drawGuide();if(msg)toast(msg)}catch(e){toast(e.message||'Could not update the accounts')}}
async function aSubmit(){const n=$('aname').value.trim();if(!n){toast('Type a profile name');$('aname').focus();return}
  const m=AMODE;aClose();await aCall(m==='rename'?{op:'rename',id:KS.uni,name:n}:{op:'add',name:n},m==='rename'?'Renamed to '+n:'"'+n+'" added: every AI now uses it. Save its keys below.')}
$('ah').addEventListener('click',e=>{const b=e.target.closest('button');if(!b||b.disabled)return;
  if(b.id==='aeye'){SHOWMAIL=!SHOWMAIL;drawAcct();Object.keys(NAMES).forEach(p=>{if(!NOKEY[p])rowKey(p)})}
  else if(b.id==='aadd')aOpen('add');
  else if(b.id==='aren')aOpen('rename');
  else if(b.id==='adel'){const n=acctLabel(KS.uni);if(confirm('Delete the profile "'+n+'" and all its saved keys from this session?'))aCall({op:'delete',id:KS.uni},'"'+n+'" deleted')}});
$('ah').addEventListener('change',e=>{if(e.target.id!=='uni')return;aClose();for(const k in SHOW)delete SHOW[k];for(const k in FULL)delete FULL[k];const v=e.target.value;aCall({op:'use',id:v},v?'Every AI now uses '+acctLabel(v):'Profile off')});
$('aok').onclick=aSubmit;$('ano').onclick=aClose;
$('aname').addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();aSubmit()}else if(e.key==='Escape'){e.preventDefault();e.stopPropagation();aClose()}});
$('keys').addEventListener('change',async e=>{const s=e.target.closest('[data-kp]');if(!s)return;const p=s.dataset.kp;s.disabled=true;
  try{applyKS(await api('account',{op:'pick',provider:p,id:s.value}));rowKey(p);drawAI();drawGuide();toast(NAMES[p]+': '+(s.value?'using '+acctLabel(s.value):'following the universal account'))}
  catch(err){toast(err.message||'Could not switch');rowKey(p)}finally{s.disabled=false}});
$('keys').addEventListener('click',async e=>{
  const v=e.target.closest('[data-kv]');
  if(v){if(v.disabled)return;const p=v.dataset.kv,i=$('k_'+p);
    if(i.value.trim()!==''){i.type=i.type==='password'?'text':'password';return}
    if(SHOW[p]===true){SHOW[p]=false;delete FULL[p];rowKey(p);return}
    try{FULL[p]=(await api('reveal',{provider:p})).key;SHOW[p]=true}catch(err){toast(err.message||'Could not show the key');return}
    rowKey(p);return}
  const b=e.target.closest('[data-ks]'),d=e.target.closest('[data-kr]');
  if(b){if(b.disabled)return;
    const p=b.dataset.ks,i=$('k_'+p),val=i.value.trim();
    if(!val){toast('Type the '+NAMES[p]+' key first');i.focus();return}
    b.disabled=true;
    try{applyKS(await api('config',{keys:{[p]:val}}));
      i.value='';delete SHOW[p];delete FULL[p];rowKey(p);
      b.classList.add('ok');b.innerHTML='<i class="bi bi-check-lg"></i>';setTimeout(()=>{b.classList.remove('ok');b.innerHTML='<i class="bi bi-floppy"></i>'},1500);
      drawAI();drawGuide();toast(NAMES[p]+' key saved for '+acctLabel(KS.uni))}
    catch(err){toast(err.message||'Could not save the key');rowKey(p)}return}
  if(d){const p=d.dataset.kr,aid=(KS.use||{})[p]||'';if(!confirm('Remove the saved '+NAMES[p]+' key of '+acctLabel(aid)+'?'))return;
    d.disabled=true;
    try{applyKS(await api('config',{clear:[p],acct:aid}));$('k_'+p).value='';delete SHOW[p];delete FULL[p];rowKey(p);drawAI();drawGuide();toast(NAMES[p]+' key removed')}
    catch(err){toast(err.message||'Could not remove the key')}d.disabled=false}});
$('keys').addEventListener('input',e=>{if(e.target.id&&e.target.id.indexOf('k_')===0)rowKey(e.target.id.slice(2))});
$('keys').addEventListener('keydown',e=>{if(e.key==='Enter'&&e.target.id&&e.target.id.indexOf('k_')===0){e.preventDefault();const b=$('kr_'+e.target.id.slice(2)).querySelector('[data-ks]');if(b)b.click()}});
