/* ---- Advanced build settings (Build target dialog) ----
   Fields, choices and prompt sentences come from config/targets.json ("advanced"); the server checks every value again (adv_pick in app/lib/stacks.php).
   Saved in this browser as tri_adv and sent with every request as "adv". Main goal: icons from one chosen library, never emoji. */
(function(){
const A=(typeof TG!=='undefined'&&TG.advanced)||null;if(!A||!$('advwrap'))return;
const FIELDS=A.groups.flatMap(g=>g.fields),FK=Object.fromEntries(FIELDS.map(f=>[f.k,f]));
let V={},tab=A.groups[0].id;try{V=JSON.parse(localStorage.getItem('tri_adv')||'{}')||{}}catch(e){V={}}
const save=()=>{try{localStorage.setItem('tri_adv',JSON.stringify(V))}catch(e){}};
const hex=v=>/^#[0-9a-f]{6}$/i.test(v);
/* the saved value of one field, always valid */
function val(k){const f=FK[k],v=V[k];if(!f)return'';
 if(f.t==='toggle')return typeof v==='boolean'?v:!!f.d;
 if(f.t==='sel')return typeof v==='string'&&f.o.some(o=>o[0]===v)?v:f.d;
 if(f.t==='multi')return Array.isArray(v)?v.filter(x=>f.o.some(o=>o[0]===x)):[];
 return typeof v==='string'?v.replace(/[\r\n\t]+/g,' ').trim().slice(0,f.max||120):''}
const isDef=k=>{const f=FK[k],v=val(k);return f.t==='multi'?!v.length:v===f.d};
/* the sentence list, same wording as the server (shown in "What the AI will be told") */
function note(){const p=[];
 FIELDS.forEach(f=>{const v=val(f.k);
  if(f.t==='toggle'){if(v&&f.on)p.push(f.on)}
  else if(f.t==='sel'){const o=f.o.find(x=>x[0]===v);if(o&&o[2])p.push(o[2])}
  else if(f.t==='multi'){const w=f.o.filter(o=>v.includes(o[0])).map(o=>o[2]);if(w.length)p.push('Also include: '+w.join('; ')+'.')}
  else if(v!==''&&f.tpl)p.push(f.tpl.replace('{v}',v))});
 return p.join('\n\n')}
window.advPayload=()=>Object.fromEntries(FIELDS.map(f=>[f.k,val(f.k)]));
/* short words for the analyst and the chips, for example "icons only, no emoji; Dashboard; WCAG AA" */
function short(){const s=[];
 FIELDS.forEach(f=>{if(f.t==='toggle'){if(val(f.k)&&f.k!=='noemoji')s.push(f.l);return}
  if(f.t==='multi'){if(val(f.k).length)s.push(val(f.k).length+' extras');return}
  if(isDef(f.k))return;
  if(f.t==='sel'){const o=f.o.find(x=>x[0]===val(f.k));if(o&&o[2]!=='')s.push(o[1])}else s.push(f.l+': '+val(f.k).slice(0,30))});
 return s}
window.advSummary=()=>{const n=note();if(!n)return'';const w=[val('noemoji')?'icons only, no emoji':'emoji allowed'].concat(short());return w.join('; ')+'. Rules: '+n.replace(/\s+/g,' ')};
window.advChips=()=>{const c=$('tchips');if(!c||$('advwrap').hidden)return;c.querySelectorAll('.advchip').forEach(x=>x.remove());
 const lib=FK.iconlib.o.find(o=>o[0]===val('iconlib')),on=val('noemoji'),rest=short().filter(x=>x!==(lib&&lib[1]));
 const mk=(i,t,cl)=>{const b=document.createElement('span');b.className='badge advchip '+(cl||'');b.innerHTML='<i class="bi bi-'+i+'"></i>'+esc(t);c.appendChild(b)};
 mk(on?'slash-circle':'emoji-smile',on?'No emoji':'Emoji allowed',on?'ok':'');
 if(val('iconlib')!=='auto'&&lib)mk('stars',lib[1]);
 const n=Object.keys(FK).filter(k=>k!=='noemoji'&&k!=='iconlib'&&!isDef(k)).length;if(n)mk('sliders2','+'+n+' advanced')};
const lab=f=>esc(f.l);
function field(f){const id='adv_'+f.k,v=val(f.k),ic='<i class="bi bi-'+f.i+'"></i>',h=f.h?'<small class="adv-h">'+esc(f.h)+'</small>':'';
 if(f.t==='toggle')return`<div class="tg full"><div class="form-check form-switch advsw"><input class="form-check-input" type="checkbox" role="switch" id="${id}" data-adv="${f.k}"${v?' checked':''}><label class="form-check-label" for="${id}">${ic} ${lab(f)}</label></div>${h}</div>`;
 if(f.t==='sel')return`<div class="tg"><label for="${id}">${ic} ${lab(f)}</label><select id="${id}" class="form-select" data-adv="${f.k}">${f.o.map(o=>`<option value="${esc(o[0])}"${o[0]===v?' selected':''}>${esc(o[1])}</option>`).join('')}</select>${h}</div>`;
 if(f.t==='multi')return`<div class="tg full"><span class="tgl">${ic} ${lab(f)}</span><div class="adv-chk">${f.o.map(o=>`<label class="adv-ck"><input type="checkbox" class="form-check-input" data-advm="${f.k}" value="${esc(o[0])}"${v.includes(o[0])?' checked':''}> <span>${esc(o[1])}</span></label>`).join('')}</div></div>`;
 if(f.t==='color')return`<div class="tg"><label for="${id}">${ic} ${lab(f)}</label><div class="coc"><input type="text" id="${id}" class="form-control" data-adv="${f.k}" maxlength="40" placeholder="#0b5fff or a color name" value="${esc(v)}"><input type="color" id="cp_${f.k}" data-advcp="${f.k}" aria-label="Pick ${esc(f.l)}" value="${hex(v)?v:'#0b5fff'}"></div>${h}</div>`;
 return`<div class="tg full"><label for="${id}">${ic} ${lab(f)}</label><input type="text" id="${id}" class="form-control" data-adv="${f.k}" maxlength="${f.max||120}" placeholder="${esc(f.h||'')}" value="${esc(v)}"></div>`}
function draw(){
 $('advpre').innerHTML=Object.entries(A.presets).map(([k,p])=>`<button type="button" class="adv-p" data-pre="${k}" title="${esc(p.desc)}"><i class="bi bi-${p.icon}"></i>${esc(p.label)}</button>`).join('');
 $('advtabs').innerHTML=A.groups.map(g=>{const n=g.fields.filter(f=>!isDef(f.k)).length;return`<button type="button" role="tab" class="adv-t${g.id===tab?' on':''}" aria-selected="${g.id===tab}" data-tab="${g.id}"><i class="bi bi-${g.icon}"></i>${esc(g.label)}${n?`<b>${n}</b>`:''}</button>`}).join('');
 const g=A.groups.find(x=>x.id===tab)||A.groups[0];$('advpn').innerHTML=g.fields.map(field).join('');
 $('advpv').textContent=note()||'Nothing extra: the AI decides everything.';advChips()}
/* "Live preview opens as" is only about the preview, not the code: it picks the Desktop / Tablet / Phone button of the Live preview
   when a page is shown, and right away when you change it here. */
const pvDev=()=>{const m=val('devprev'),pv=$('pv');if(m==='auto'||!pv||pv.dataset.mode===m)return;const b=document.querySelector('.dev button[data-m="'+m+'"]');if(b)b.click()};
if(typeof window.setPreview==='function'){const sp=window.setPreview;window.setPreview=function(h){const r=sp.apply(this,arguments);if(h)pvDev();return r}}
const set=(k,v)=>{V[k]=v;save();if(k==='devprev')pvDev();$('advpv').textContent=note()||'Nothing extra: the AI decides everything.';advChips();
 $('advtabs').querySelectorAll('.adv-t').forEach(b=>{const g=A.groups.find(x=>x.id===b.dataset.tab),n=g.fields.filter(f=>!isDef(f.k)).length,c=b.querySelector('b');if(c)c.remove();if(n)b.insertAdjacentHTML('beforeend','<b>'+n+'</b>')})};
$('advpn').addEventListener('change',e=>{const t=e.target;
 if(t.dataset.advm){const k=t.dataset.advm,cur=new Set(val(k));t.checked?cur.add(t.value):cur.delete(t.value);set(k,[...cur]);return}
 if(t.dataset.adv){set(t.dataset.adv,t.type==='checkbox'?t.checked:t.value)}});
$('advpn').addEventListener('input',e=>{const t=e.target;
 if(t.matches('input[type=text][data-adv]')){set(t.dataset.adv,t.value);const p=$('cp_'+t.dataset.adv);if(p&&hex(t.value.trim()))p.value=t.value.trim()}
 else if(t.dataset.advcp){$('adv_'+t.dataset.advcp).value=t.value;set(t.dataset.advcp,t.value)}});
$('advtabs').addEventListener('click',e=>{const b=e.target.closest('[data-tab]');if(b){tab=b.dataset.tab;draw()}});
$('advpre').addEventListener('click',e=>{const b=e.target.closest('[data-pre]');if(!b)return;V={...V,...A.presets[b.dataset.pre].set};save();draw();if(typeof toast==='function')toast('Preset applied: '+A.presets[b.dataset.pre].label)});
$('advrst').addEventListener('click',()=>{V={};save();draw();if(typeof toast==='function')toast('Advanced options reset')});
$('tbtn')&&$('tbtn').addEventListener('click',draw);
draw();
})();
