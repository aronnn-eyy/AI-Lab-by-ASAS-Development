/* ---- Model picker: apply, test, sync ---- */
function relabel(){Object.keys(RSEL).forEach(r=>{const el=$(RSEL[r]);if(!el)return;[...el.options].forEach(o=>{if(NAMES[o.value])o.textContent=optTx(o.value)+(r==='fe'?' only':'')})})}
function drawModel(p){const r=$('kr_'+p);if(!r)return;const w=r.querySelector('.kmw'),fb=r.querySelector('.kfree'),ok=ready(p)&&(MC[p]||[]).length>0;
  if(fb)fb.style.display=ok?'none':'';w.hidden=!ok;if(!ok)return;
  const ci=w.querySelector('.kmc');if(ci&&!ci.hidden&&document.activeElement===ci)return;
  const chg=curModel(p)!==(MDEF[p]||'');
  w.innerHTML=`<span class="swl"><i class="bi bi-cpu"></i> Model</span><div class="sel"><i class="bi bi-stars lead"></i><select data-km="${p}" aria-label="Model for ${NAMES[p]}">${modelOpts(p)}</select><i class="bi bi-chevron-down chev"></i></div><input type="text" class="kmc" data-kc="${p}" placeholder="model id, then Enter" spellcheck="false" autocomplete="off" autocapitalize="off" hidden><button type="button" class="kb" data-kt="${p}" title="Test this model" aria-label="Test ${NAMES[p]} model"><i class="bi bi-activity"></i></button>${chg?`<button type="button" class="kb" data-kd="${p}" title="Back to the default model" aria-label="Reset ${NAMES[p]} model"><i class="bi bi-arrow-counterclockwise"></i></button>`:''}`}
function refreshModels(p){if(p)drawModel(p);else Object.keys(NAMES).forEach(drawModel);drawAI();relabel()}
async function setModel(p,m,quiet){
  try{applyKS(await api('model',{provider:p,model:m}));if(m)MLS[p]=m;else delete MLS[p];mSaveLS();refreshModels(p);if(!quiet)toast(NAMES[p]+': '+(m?'now using '+mLabel(p,m):'back to the default model'))}
  catch(e){toast(e.message||'Could not change the model');refreshModels(p)}}
async function testModel(p,b){if(b)b.disabled=true;
  try{const r=await api('test',{provider:p,model:curModel(p)});const L=testLine(r,p);toast(r.ok?NAMES[p]+' · '+mLabel(p,r.model)+' works ('+r.ms+' ms)':NAMES[p]+': '+L.text)}
  catch(e){toast(e.message||'Test failed')}if(b)b.disabled=false}
$('keys').addEventListener('change',e=>{const s=e.target.closest('[data-km]');if(!s)return;const p=s.dataset.km;
  if(s.value==='__custom'){const i=s.closest('.kmw').querySelector('.kmc');i.hidden=false;i.value=curModel(p);i.focus();i.select();return}
  const i=s.closest('.kmw').querySelector('.kmc');if(i)i.hidden=true;setModel(p,s.value)});
$('keys').addEventListener('keydown',e=>{const i=e.target.closest('[data-kc]');if(!i)return;const p=i.dataset.kc;
  if(e.key==='Enter'){e.preventDefault();const v=i.value.trim();if(v)setModel(p,v)}
  else if(e.key==='Escape'){e.preventDefault();e.stopPropagation();i.hidden=true;drawModel(p)}});
$('keys').addEventListener('click',e=>{const t=e.target.closest('[data-kt]'),d=e.target.closest('[data-kd]');
  if(t&&!t.disabled)testModel(t.dataset.kt,t);else if(d)setModel(d.dataset.kd,'')});
$('aimod').addEventListener('change',e=>{const s=e.target.closest('[data-am]');if(!s)return;const p=s.dataset.am;let v=s.value;
  if(v==='__custom'){v=(prompt('Model id for '+NAMES[p]+':',curModel(p))||'').trim();if(!v){drawAI();return}}
  setModel(p,v)});
setTimeout(async()=>{   // re-apply models chosen earlier in this browser if the PHP session was lost
  for(const p of Object.keys(MLS)){if(!NAMES[p]||!MLS[p])continue;const sv=(KS.custom||{})[p];
    if(sv){MLS[p]=sv;continue}
    try{applyKS(await api('model',{provider:p,model:MLS[p]}))}catch(e){delete MLS[p]}}
  mSaveLS();refreshModels()},0);
$('save').onclick=async()=>{const keys={};Object.keys(NAMES).forEach(p=>{const e=$('k_'+p);const v=e?e.value.trim():'';if(v)keys[p]=v});
  if(!Object.keys(keys).length){toast('Type a key first, or use the disk icon on one row');return}
  try{applyKS(await api('config',{keys}));Object.keys(keys).forEach(p=>{delete SHOW[p];delete FULL[p]})}catch(e){alert(e.message);return}drawKeys();drawAI();drawGuide();toast('Keys saved for '+acctLabel(KS.uni)+' ('+Object.keys(keys).length+')')};
/* friendly messages: raw provider errors stay in the tooltip, the user sees what to do next */
function friendlyErr(raw,agent){const e=String(raw||'');if(!e)return '';
  if(/no api key|no key set/i.test(e))return 'No API key is set for this AI. Add one in Settings > API keys, or change the AI model.';
  if(/no credits remaining|insufficient.?quota|insufficient_quota|billing|add credits to continue/i.test(e))return 'Claude has no credit left on this account, and no free backup AI is set up yet. Add a free Groq or Gemini key in Settings > API keys (keep Failover on) and AI Lab will answer with it automatically. Or add credit at the provider.';
  if(agent==='video'&&/404|not found|not supported|predictLongRunning|veo|billing|permission|403|quota|402|429|too long|taking too long|no video/i.test(e))return 'Your free AI model can\u2019t generate video. Please change the AI model (Settings > Routing > AI models) or add a paid Gemini key.';
  if(/FREE_LIMIT|free limit|HTTP 402|HTTP 429|rate.?limit|quota|exhausted|resource_exhausted/i.test(e))return 'The free AI model reached its limit. Wait about a minute and try again, or change the AI model.';
  if(/HTTP 40[13]|api key|unauthor|permission|invalid.*key/i.test(e))return 'This AI model didn\u2019t accept the API key. Check your key in Settings, or change the AI model.';
  if(/HTTP 404|not found|not supported/i.test(e))return 'This AI model can\u2019t do this task. Please change the AI model.';
  if(/HTTP 5\d\d|overloaded|unavailable|timed? ?out|cURL error/i.test(e))return 'The AI model is busy or unreachable right now. Try again, or change the AI model.';
  if(/blocked|filtered|no image|no video|no svg/i.test(e))return 'The AI model returned nothing for this prompt. Try rewording it, or change the AI model.';
  return 'This AI model couldn\u2019t finish the task. Try again or change the AI model.'}
/* plain text for raw provider errors: returns [state, sentence]. state: low (key works, no credit) | bad | warn */
function errPlain(raw,p){const e=String(raw||'');
  if(/no api key|no key set/i.test(e))return ['bad','No API key is set. Paste your key in Settings > API keys.'];
  if(/credit balance|no credits|insufficient.?quota|insufficient_quota|billing|add credits|out of credit|plans & billing|doesn.t have any credits/i.test(e))return ['low','The key works, but this account is low on credit. Add credit at the provider to keep using it.'];
  if(/HTTP 40[13]\b|invalid.{0,12}key|incorrect api key|unauthor|permission/i.test(e))return ['bad','The provider did not accept this API key. Check the key and paste it again.'];
  if(/HTTP 429|rate.?limit|too many requests/i.test(e))return ['warn','Too many requests right now. Wait a minute and try again.'];
  if(/unavailable for free|paid version/i.test(e))return ['warn','This model is no longer free. Pick another free model in Settings > API keys, or use the paid version.'];
  if(/HTTP 404|not found|not exist|unavailable|not supported/i.test(e))return ['warn','This model is not available for this key. Pick another model in Settings > API keys.'];
  if(/curl error|failed to connect|couldn.t connect|could not resolve|connection refused/i.test(e))return ['bad',p==='ollama'?'Cannot connect to Ollama. Start Ollama on this PC, then press Test connection.':'Cannot reach the provider. Check your internet connection and try again.'];
  if(/HTTP 5\d\d|overloaded|timed? ?out/i.test(e))return ['warn','The provider is busy right now. Try again in a moment.'];
  if(/HTTP 400/i.test(e))return ['warn','The provider rejected the test request. Check the model name in Settings > API keys.'];
  return ['warn','The test did not finish. Try again, or pick another model.']}
/* one status line for a Test connection result: connected, connected with low credit, or not connected */
function testLine(x,p){if(x.ok)return {cls:'ok',text:'Connected \u00b7 '+(x.model||'')+(x.ms?' \u00b7 '+x.ms+' ms':'')};
  const q=errPlain(x.error,p);
  if(q[0]==='low')return {cls:'warn',text:'Connected \u00b7 low credit. '+q[1]};
  return {cls:'bad',text:'Not connected. '+q[1]}}
/* the preview runs in an iframe: keep links and forms inside it from loading this app (or any page) in there */
const PVGUARD='<script>'+"(function(){\nvar tt;function note(m){var t=document.getElementById('__pvn');if(!t){t=document.createElement('div');t.id='__pvn';t.style.cssText='position:fixed;left:50%;bottom:16px;transform:translateX(-50%);background:#111827;color:#fff;font:12px/1.4 system-ui,sans-serif;padding:8px 14px;border-radius:999px;z-index:2147483647;box-shadow:0 4px 14px rgba(0,0,0,.25);opacity:0;transition:opacity .2s;pointer-events:none;max-width:90%;text-align:center';(document.body||document.documentElement).appendChild(t)}t.textContent=m;t.style.opacity=1;clearTimeout(tt);tt=setTimeout(function(){t.style.opacity=0},2200)}\ndocument.addEventListener('click',function(e){var a=e.target.closest&&e.target.closest('a');if(!a)return;var h=a.getAttribute('href');if(h===null)return;\n if(/^(mailto:|tel:|javascript:)/i.test(h)){e.preventDefault();return}\n e.preventDefault();\n if(h.charAt(0)==='#'){if(h.length>1){var el=null;try{el=document.getElementById(decodeURIComponent(h.slice(1)))||document.querySelector(h)}catch(x){}if(el){el.scrollIntoView({behavior:'smooth',block:'start'});return}}else{window.scrollTo({top:0,behavior:'smooth'});return}}\n note('Preview only: this link goes to another page that is not built yet')},true);\ndocument.addEventListener('submit',function(e){e.preventDefault();note('Preview only: no data is processed')},true);\ntry{window.open=function(){note('Preview only: pop-ups are disabled');return null}}catch(x){}\nvar of=window.fetch;window.fetch=function(u){var s=String(u&&u.url||u);if(/^(https?:)?\\/\\//i.test(s))return of.apply(this,arguments);return Promise.resolve(new Response('{}',{status:200,headers:{'Content-Type':'application/json'}}))};\nvar ox=window.XMLHttpRequest&&XMLHttpRequest.prototype.open;if(ox)XMLHttpRequest.prototype.open=function(m,u){if(!/^(https?:)?\\/\\//i.test(String(u)))arguments[1]='data:application/json,%7B%7D';return ox.apply(this,arguments)};\n})();"+'<\/script>';
/* Keep the generated page's scrolling INSIDE the preview. A page's own scrollIntoView(), focus() or autofocus normally scrolls every
   frame above it too, so clicking a menu link or button in the preview made this whole app jump. These replacements only ever move the
   preview's own scroll; wheel and touch scrolling is also stopped from chaining out to the app once the preview reaches its end. */
const PVFIX='<script>('+function(){
  var smooth=function(o){return o&&typeof o==='object'&&o.behavior==='smooth'?'smooth':'auto'};
  function box(p){var cs;try{cs=getComputedStyle(p)}catch(x){return false}return /(auto|scroll|overlay)/.test(cs.overflowY)&&p.scrollHeight>p.clientHeight+1}
  Element.prototype.scrollIntoView=function(o){
    var el=this,blk=(o&&typeof o==='object'&&o.block)||(o===false?'end':'start'),p=el.parentElement,root=document.documentElement;
    while(p&&p!==document.body&&p!==root&&!box(p))p=p.parentElement;
    var er=el.getBoundingClientRect(),inner=p&&p!==document.body&&p!==root,pr=inner?p.getBoundingClientRect():{top:0},view=inner?p.clientHeight:window.innerHeight,
        top=(inner?p.scrollTop:window.pageYOffset)+er.top-pr.top;
    if(blk==='center')top-=(view-er.height)/2;else if(blk==='end')top-=(view-er.height);
    else if(blk==='nearest'){var rel=er.top-pr.top;if(rel>=0&&rel+er.height<=view)return;if(rel>0)top-=(view-er.height)}
    top=Math.max(0,top);
    if(inner)p.scrollTo({top:top,behavior:smooth(o)});else window.scrollTo({top:top,behavior:smooth(o)})};
  var fc=HTMLElement.prototype.focus;
  HTMLElement.prototype.focus=function(o){o=o||{};o.preventScroll=true;return fc.call(this,o)};
  var st=document.createElement('style');st.textContent='html,body{overscroll-behavior:contain}';(document.head||document.documentElement).appendChild(st);
}.toString()+')();<\/script>';
function pvDoc(h){h=String(h||'');if(!h)return '';return /<head[^>]*>/i.test(h)?h.replace(/<head[^>]*>/i,m=>m+PVFIX+PVGUARD):PVFIX+PVGUARD+h}
/* The preview page is stored (encrypted) on the server and shown from ?api=preview, inside a sandbox with no network and no access to this app. */
let PVSEQ=0;
function setPreview(h){const f=$('prev'),my=++PVSEQ;h=String(h||'').replace(/^\s*```[a-z]*[ \t]*\r?\n?/i,'').replace(/\r?\n?```\s*$/,'');
  if(!h.trim()){f.src='about:blank';return}
  fetch('?api=preview_put',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF':CSRF},body:JSON.stringify({html:pvDoc(h)})}).then(r=>r.json()).then(j=>{if(my===PVSEQ&&j&&j.id)f.src='?api=preview&id='+j.id}).catch(()=>{})}
/* logos and banners: render the SVG to a JPEG (white background, long side 2400 px) so there is a file that opens everywhere */
function loadImg(u){return new Promise((ok,no)=>{const im=new Image();im.onload=()=>ok(im);im.onerror=()=>no(new Error('Could not load the image'));im.src=u})}
async function svgJpeg(svg,aspect,bgUrl){
  const d=new DOMParser().parseFromString(String(svg),'image/svg+xml'),r=d.documentElement;
  if(!r||r.nodeName.toLowerCase()!=='svg'||d.querySelector('parsererror'))throw new Error('Bad SVG');
  let ar=1,vb=(r.getAttribute('viewBox')||'').trim().split(/[\s,]+/).map(Number);
  if(vb.length===4&&vb[2]>0&&vb[3]>0)ar=vb[2]/vb[3];
  else{const w=parseFloat(r.getAttribute('width')),h=parseFloat(r.getAttribute('height'));
    if(w>0&&h>0){ar=w/h;r.setAttribute('viewBox','0 0 '+w+' '+h)}
    else{const q=String(aspect||'1:1').split(':').map(Number);ar=(q[0]/q[1])||1;r.setAttribute('viewBox','0 0 1000 '+Math.round(1000/ar))}}
  const L=2400,W=ar>=1?L:Math.round(L*ar),H=ar>=1?Math.round(L/ar):L;
  r.setAttribute('width',W);r.setAttribute('height',H);if(!r.getAttribute('xmlns'))r.setAttribute('xmlns','http://www.w3.org/2000/svg');
  const si=await loadImg('data:image/svg+xml;charset=utf-8,'+encodeURIComponent(new XMLSerializer().serializeToString(r)));
  const bg=bgUrl?await loadImg(bgUrl):null;
  const c=document.createElement('canvas');c.width=W;c.height=H;const x=c.getContext('2d');x.fillStyle='#fff';x.fillRect(0,0,W,H);
  if(bg){const k=Math.max(W/bg.width,H/bg.height),dw=bg.width*k,dh=bg.height*k;x.drawImage(bg,(W-dw)/2,(H-dh)/2,dw,dh)}
  x.drawImage(si,0,0,W,H);return c.toDataURL('image/jpeg',.92)}
function esc(s){return String(s??'').replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]))}
/* Render AI text as markdown: paragraphs, headings, lists (nested), tables, quotes, rules, links, bold/italic,
   inline code and fenced code blocks with a Copy button. Only real code (fenced ``` or "$ " command lines) gets Copy. */
function fmtTx(s){
  const L=String(s??'').replace(/\r\n?/g,'\n').split('\n'),out=[];let i=0,para=[],m;
  const flush=()=>{if(para.length){out.push('<p>'+inlineMd(para.join('\n')).replace(/\n/g,'<br>')+'</p>');para=[]}};
  const cbox=(code,lang)=>'<div class="cb"><span class="cbl">'+esc(lang||'')+'</span><button type="button" class="cbtn" data-copy="1" title="Copy code"><i class="bi bi-clipboard"></i> Copy</button><pre>'+esc(code)+'</pre></div>';
  const cells=r=>r.trim().replace(/^\|/,'').replace(/\|\s*$/,'').split('|').map(c=>c.trim());
  const LI=/^(\s*)([-*•+]|\d+[.)])\s+(.*)$/;
  while(i<L.length){
    const ln=L[i];
    if((m=/^\s*```([^`]+)```\s*$/.exec(ln))){flush();out.push(cbox(m[1].trim(),''));i++;continue}                 // one-line ```code```
    if((m=/^\s*(```|~~~)\s*([\w+#.-]*)[^\n]*$/.exec(ln))){                                                      // fenced block (also while still streaming)
      flush();const fence=m[1],lang=m[2],buf=[],close=new RegExp('^\\s*'+fence+'\\s*$');i++;
      while(i<L.length&&!close.test(L[i])){buf.push(L[i]);i++}i++;out.push(cbox(buf.join('\n'),lang));continue}
    if(/^\s*$/.test(ln)){flush();i++;continue}
    if((m=/^\s{0,3}(#{1,6})\s+(.+?)\s*#*\s*$/.exec(ln))){flush();const h='h'+Math.min(m[1].length+1,6);out.push('<'+h+'>'+inlineMd(m[2])+'</'+h+'>');i++;continue}
    if(/^\s{0,3}([-*_])(\s*\1){2,}\s*$/.test(ln)){flush();out.push('<hr>');i++;continue}
    if(/^\s{0,3}>/.test(ln)){flush();const b=[];while(i<L.length&&/^\s{0,3}>/.test(L[i])){b.push(L[i].replace(/^\s{0,3}>\s?/,''));i++}out.push('<blockquote>'+fmtTx(b.join('\n'))+'</blockquote>');continue}
    if(ln.includes('|')&&i+1<L.length&&/^\s*\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)*\|?\s*$/.test(L[i+1])&&L[i+1].includes('-')){
      flush();const head=cells(ln),al=cells(L[i+1]).map(c=>/^:-+:$/.test(c)?'center':/-+:$/.test(c)?'right':''),rows=[];i+=2;
      while(i<L.length&&L[i].includes('|')&&!/^\s*$/.test(L[i])){rows.push(cells(L[i]));i++}
      const cell=(t,c,k)=>'<'+t+(al[k]?' style="text-align:'+al[k]+'"':'')+'>'+inlineMd(c)+'</'+t+'>';
      out.push('<div class="tbl"><table><thead><tr>'+head.map((c,k)=>cell('th',c,k)).join('')+'</tr></thead><tbody>'+rows.map(r=>'<tr>'+head.map((_,k)=>cell('td',r[k]??'',k)).join('')+'</tr>').join('')+'</tbody></table></div>');continue}
    if(LI.test(ln)){
      flush();let html='';const st=[];
      while(i<L.length){
        const mm=LI.exec(L[i]);
        if(!mm){if(/^\s*$/.test(L[i])&&i+1<L.length&&LI.test(L[i+1])){i++;continue}break}
        const ind=mm[1].replace(/\t/g,'    ').length,tag=/^\d/.test(mm[2])?'ol':'ul';
        while(st.length&&ind<st[st.length-1].ind)html+='</li></'+st.pop().tag+'>';
        if(!st.length||ind>st[st.length-1].ind){html+='<'+tag+'><li>';st.push({ind,tag})}
        else if(st[st.length-1].tag!==tag){html+='</li></'+st.pop().tag+'><'+tag+'><li>';st.push({ind,tag})}
        else html+='</li><li>';
        html+=inlineMd(mm[3]);i++}
      while(st.length)html+='</li></'+st.pop().tag+'>';
      out.push(html);continue}
    if(/^\s*\$\s+\S/.test(ln)){flush();const b=[];while(i<L.length&&/^\s*\$\s+\S/.test(L[i])){b.push(L[i].replace(/^\s*\$\s+/,''));i++}out.push(cbox(b.join('\n'),'shell'));continue}
    para.push(ln);i++}
  flush();return out.join('');
}
function inlineMd(t){
  t=esc(t);const codes=[];
  t=t.replace(/`([^`\n]+)`/g,(_,c)=>{codes.push(c);return '\0'+(codes.length-1)+'\0'});
  t=t.replace(/\*\*([^*\n]+?)\*\*/g,'<strong>$1</strong>').replace(/__([^_\n]+?)__/g,'<strong>$1</strong>');
  t=t.replace(/(^|[^*\w])\*([^*\s][^*\n]*?)\*(?!\*)/g,'$1<em>$2</em>');
  t=t.replace(/\[([^\]\n]+)\]\((https?:\/\/[^\s)]+|mailto:[^\s)]+)\)/g,'<a href="$2" target="_blank" rel="noopener noreferrer">$1</a>');
  return t.replace(/\0(\d+)\0/g,(_,n)=>'<code class="ic">'+codes[n]+'</code>');
}
