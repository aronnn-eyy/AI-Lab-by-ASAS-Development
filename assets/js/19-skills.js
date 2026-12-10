/* ---- Skills panel: one catalog, switches saved in this browser, only the switched-on ids are sent with every request ----
   The catalog comes from the server (?api=skills, built from skills/*.md). The browser never builds prompts and never needs to know
   which AI answers: the server merges the instructions and translates the actions for each provider (see app/lib/skills.php). */
let SKCAT=[],SKSTATE={};
try{SKSTATE=JSON.parse(localStorage.getItem('tri_skills')||'{}')||{}}catch(e){SKSTATE={}}
const SKSTAGE={all:'All steps',frontend:'Frontend',backend:'Backend',security:'Security',analyst:'Request Analyst',ux:'UX design',qa:'QA',director:'Director',vector:'Vector',writer:'Writer',chat:'Chat'};
const SKACT={update_preview:'Updates the live preview',add_file:'Adds files to the package'};
const skSaved=()=>{try{localStorage.setItem('tri_skills',JSON.stringify(SKSTATE))}catch(e){}};
/* Smart skills: the server also adds the skills whose trigger words appear in the request (at most 3). On by default. */
let SKAUTO=true,SKUSED=[];
try{SKAUTO=localStorage.getItem('tri_skills_auto')!=='0'}catch(e){}
const SKL_AUTO=()=>SKAUTO;
/* skills the user switched off on purpose: Smart skills never adds these back */
function SKL_OFF(){return Object.keys(SKSTATE).filter(k=>SKSTATE[k]===false)}
/* remember which skills shaped the last answer (the server reports them with every step) */
function skNote(list){const seen=new Map(SKUSED.map(x=>[x.id,x]));list.forEach(x=>seen.set(x.id,x));SKUSED=[...seen.values()].slice(-12);const d=$('xdlg');if(d&&d.open&&d.dataset.k==='skills')drawX()}
const skOn=s=>typeof SKSTATE[s.id]==='boolean'?SKSTATE[s.id]:!!s.default;
const skList=()=>SKCAT.filter(s=>!s.core);
/* ids of the switched-on skills: this is all the server needs from the browser */
function SKL_ON(){return skList().filter(skOn).map(s=>s.id)}
const SKGROUPS=['Design','Build','Review & fix','Writing & chat','Other'];
const skAbout=s=>{const v=[];if(s.auto&&(s.triggers||[]).length)v.push('<p><b>Turns on by itself when you mention:</b> '+s.triggers.map(escH).join(', ')+'</p>');
 if((s.requires||[]).length)v.push('<p><b>Brings along:</b> '+s.requires.map(escH).join(', ')+'</p>');
 if((s.conflicts||[]).length)v.push('<p><b>Never runs with:</b> '+s.conflicts.map(escH).join(', ')+'</p>');
 if(s.refs)v.push('<p><b>Reference files:</b> '+s.refs+' (loaded only while it is on)</p>');
 return v.join('')};
function skCard(s){const on=skOn(s),st=(s.stages||[]).map(x=>SKSTAGE[x]||x).join(' · '),ac=(s.actions||[]).map(x=>`<em class="act">${escH(SKACT[x]||x)}</em>`).join(''),
  last=SKUSED.find(x=>x.id===s.id),ab=skAbout(s);
 return`<div class="skc${on?' on':''}"><button type="button" class="xi sk${on?' on':''}" data-xs="${escH(s.id)}" role="switch" aria-checked="${on}"><i class="skic bi bi-${escH(s.icon||'stars')}"></i><span><b>${escH(s.name)}${s.auto&&SKAUTO?'<em class="skb smart" title="Smart skills can turn this on for you">smart</em>':''}${last?'<em class="skb used">'+(last.auto?'auto-used':'used')+'</em>':''}</b><small>${escH(s.description)}</small><span class="skm"><em>${escH(st)}</em>${ac}</span></span><em class="sw"></em></button>${ab?`<details class="skd"><summary>How it works</summary>${ab}</details>`:''}</div>`}
function skillsHtml(){const L=skList();if(!L.length)return'<p class="note">No skills found. Add a .md file to the skills folder.</p>';
 const q=(plq||'').trim(),match=s=>!q||(s.name+' '+s.description+' '+(s.group||'')+' '+(s.triggers||[]).join(' ')).toLowerCase().includes(q),
  all=L.every(skOn),nOn=L.filter(skOn).length,nauto=L.filter(x=>x.auto).length;
 const smart=`<button type="button" class="xi sk smartbox${SKAUTO?' on':''}" data-xauto="1" role="switch" aria-checked="${SKAUTO}"><i class="skic bi bi-magic"></i><span><b>Smart skills</b><small>${SKAUTO?'On: for each request, AI Lab adds up to 3 matching skills by itself.':'Off: only the skills you switch on are used.'} ${nauto} skills can be picked this way. A skill you switch off yourself is never added.</small></span><em class="sw"></em></button>`;
 const used=SKUSED.length?`<div class="skused"><span>Used in your last request</span>${SKUSED.map(x=>`<em class="${x.auto?'auto':''}">${escH(x.name)}${x.auto?' · auto':''}</em>`).join('')}</div>`:'';
 const bar=`<div class="skbar"><span><b>${nOn}</b> of ${L.length} switched on</span><button type="button" class="skall" data-xsall="${all?'off':'on'}"><i class="bi bi-${all?'toggle-off':'toggle-on'}"></i>${all?'Turn all off':'Turn all on'}</button></div>`;
 const groups=[...new Set([...SKGROUPS,...L.map(s=>s.group||'Other')])];let body='';
 groups.forEach(g=>{const m=L.filter(s=>(s.group||'Other')===g),sh=m.filter(match);if(!sh.length)return;const on=m.filter(skOn).length,allg=on===m.length;
  body+=`<section class="skg"><div class="skgh"><h4>${escH(g)}</h4><span>${on}/${m.length} on</span><button type="button" data-xsg="${escH(g)}" data-v="${allg?'off':'on'}">${allg?'Turn off':'Turn on'}</button></div>${sh.map(skCard).join('')}</section>`});
 return smart+used+bar+(body||`<p class="note">No skills match "${escH(q)}".</p>`)}
async function loadSkills(){try{const r=await fetch('?api=skills'),j=await r.json();SKCAT=Array.isArray(j.skills)?j.skills:[]}catch(e){SKCAT=[]}
 if(typeof drawNav==='function')drawNav();const d=$('xdlg');if(d&&d.open&&d.dataset.k==='skills')drawX()}
document.addEventListener('click',e=>{
 const g=e.target.closest('[data-xsg]');
 if(g){skList().filter(s=>(s.group||'Other')===g.dataset.xsg).forEach(s=>SKSTATE[s.id]=g.dataset.v==='on');skSaved();drawX();drawNav();return}
 if(e.target.closest('[data-xauto]')){SKAUTO=!SKAUTO;try{localStorage.setItem('tri_skills_auto',SKAUTO?'1':'0')}catch(x){}drawX();return}
 const all=e.target.closest('[data-xsall]');
 if(all){skList().forEach(s=>SKSTATE[s.id]=all.dataset.xsall==='on');skSaved();drawX();drawNav();return}
 const b=e.target.closest('[data-xs]');
 if(b){const s=SKCAT.find(x=>x.id===b.dataset.xs);if(!s)return;SKSTATE[s.id]=!skOn(s);skSaved();drawX();drawNav()}});
loadSkills();
