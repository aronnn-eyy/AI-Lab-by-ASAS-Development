/* ---- Skills panel: one catalog, switches saved in this browser, only the switched-on ids are sent with every request ----
   The catalog comes from the server (?api=skills, built from skills/*.md). The browser never builds prompts and never needs to know
   which AI answers: the server merges the instructions and translates the actions for each provider (see app/lib/skills.php). */
let SKCAT=[],SKSTATE={};
try{SKSTATE=JSON.parse(localStorage.getItem('tri_skills')||'{}')||{}}catch(e){SKSTATE={}}
const SKSTAGE={all:'All steps',frontend:'Frontend',backend:'Backend',security:'Security',analyst:'Request Analyst',ux:'UX design',qa:'QA',director:'Director',vector:'Vector',writer:'Writer',chat:'Chat'};
const SKACT={update_preview:'Updates the live preview',add_file:'Adds files to the package'};
const skSaved=()=>{try{localStorage.setItem('tri_skills',JSON.stringify(SKSTATE))}catch(e){}};
const skOn=s=>typeof SKSTATE[s.id]==='boolean'?SKSTATE[s.id]:!!s.default;
const skList=()=>SKCAT.filter(s=>!s.core);
/* ids of the switched-on skills: this is all the server needs from the browser */
function SKL_ON(){return skList().filter(skOn).map(s=>s.id)}
function skillsHtml(){const L=skList();if(!L.length)return'<p class="note">No skills found. Add a .md file to the skills folder.</p>';
 const all=L.every(skOn);
 return`<button type="button" class="xall" data-xsall="${all?'off':'on'}"><i class="bi bi-${all?'toggle-off':'toggle-on'}"></i>${all?'Turn all off':'Turn all on'}</button>`
 +L.map(s=>{const on=skOn(s),st=(s.stages||[]).map(x=>`<em>${escH(SKSTAGE[x]||x)}</em>`).join(''),ac=(s.actions||[]).map(x=>`<em class="act">${escH(SKACT[x]||x)}</em>`).join('');
  return`<button type="button" class="xi${on?' on':''}" data-xs="${escH(s.id)}" role="switch" aria-checked="${on}"><i class="bi bi-stars"></i><span><b>${escH(s.name)}</b><small>${escH(s.description)}</small><span class="skm">${st}${ac}</span></span><em class="sw"></em></button>`}).join('')}
async function loadSkills(){try{const r=await fetch('?api=skills'),j=await r.json();SKCAT=Array.isArray(j.skills)?j.skills:[]}catch(e){SKCAT=[]}
 if(typeof drawNav==='function')drawNav();const d=$('xdlg');if(d&&d.open&&d.dataset.k==='skills')drawX()}
document.addEventListener('click',e=>{
 const all=e.target.closest('[data-xsall]');
 if(all){skList().forEach(s=>SKSTATE[s.id]=all.dataset.xsall==='on');skSaved();drawX();drawNav();return}
 const b=e.target.closest('[data-xs]');
 if(b){const s=SKCAT.find(x=>x.id===b.dataset.xs);if(!s)return;SKSTATE[s.id]=!skOn(s);skSaved();drawX();drawNav()}});
loadSkills();
