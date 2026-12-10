/* small coloured icon of an AI (same icon and colour as in Settings > API keys), so you can see at a glance which AI did what */
function aiIc(p){const i=PICON[p];return i?'<span class="aic" style="--pc:'+(PCOL[p]||'var(--blue)')+'" aria-hidden="true"><i class="bi bi-'+i+'"></i></span>':''}
function byHtml(t){const s=esc(String(t||'')),ks=Object.keys(NAMES).sort((a,b)=>NAMES[b].length-NAMES[a].length),rev={};ks.forEach(k=>{rev[NAMES[k]]=k});
  const re=new RegExp('('+ks.map(k=>NAMES[k].replace(/[.*+?^${}()|[\]\\]/g,'\\$&')).join('|')+')','g');return s.replace(re,m=>aiIc(rev[m])+m)}
/* ---- Conversations, files and request analysis ---- */
const LSK='tri_convs_v2',sleep=ms=>new Promise(r=>setTimeout(r,ms)),PIPE0=$('pipe').innerHTML;
let convs=[],cur=null,pend=[],pimg=[],ACTIMG=[],busy=false,lastHtml='',canSave=true;
let ctl=null,paused=false,stopped=false,resumeFn=null,queue=[],STREAM=null;
/* A refresh or closed tab cancels the running fetch(). That is not a failure: the build is checkpointed after every step and resumed on load. */
let leaving=false;addEventListener('beforeunload',()=>{leaving=true});addEventListener('pagehide',()=>{leaving=true});addEventListener('pageshow',()=>{leaving=false});
const exH=o=>extractHtml(o);
function runSave(o){o.t=Date.now();try{localStorage.setItem('tri_run',JSON.stringify(o))}catch(e){try{o.done=o.done.map(d=>d&&{...d,html:undefined});o.lh='';localStorage.setItem('tri_run',JSON.stringify(o))}catch(x){}}}
function runClear(){try{localStorage.removeItem('tri_run')}catch(e){}}
let RUN=null;   // the build that is running now: {conv, el}. It belongs to ITS chat, so opening another chat does not stop it or mix into it
function touchC(c){if(!convs.includes(c))convs.unshift(c);c.t=Date.now();persist();drawSide()}
function pipeResume(c){if(busy||!c)return;let rs=null;try{rs=JSON.parse(localStorage.getItem('tri_run')||'null')}catch(e){}
  if(!rs||rs.cid!==c.id||!Array.isArray(rs.fixed)||!Array.isArray(rs.done)||!rs.an)return;
  if(Date.now()-(rs.t||0)>30*60*1000){runClear();return}   // too old to continue
  const el=bub('a',anHtml(rs.an)+'<div class="st"></div>');toast('Page was refreshed: continuing your build at step '+(rs.done.length+1)+' of '+rs.fixed.length);
  guard(()=>runPipeline(el,rs.an,rs.text,rs.refine,rs))}
const mk=()=>({id:Date.now().toString(36)+Math.random().toString(36).slice(2,5),title:'New chat',t:Date.now(),msgs:[],files:[]});
const opts=()=>({imgp:$('imgp').value,vdp:$('vdp').value,lgo:$('lgo').value,frontend:$('fe').value,stack:$('stack').value,lang:$('lang').value,server:$('srv').value,css:$('css').value,outage:$('outage').value,backend:$('bp').value,security:$('sp').value,ux:$('uxp').value,qa:$('qap').value,stages:PCA.filter(x=>pcOn(x[0])).map(x=>x[0]),checks:typeof pzIds==='function'?pzIds():undefined,scan:typeof pzScan==='function'?pzScan():undefined,retries:+$('rt').value,fallback:$('fb').value,analyst:$('an').value,creative:$('cr').value,disabled:PREF.filter(p=>!aiOn(p)),failover:PC.failover,chain:PC.chain,adv:typeof advPayload==='function'?advPayload():undefined,skills:typeof SKL_ON==='function'?SKL_ON():[],autoskills:typeof SKL_AUTO==='function'?SKL_AUTO():true,skills_off:typeof SKL_OFF==='function'?SKL_OFF():[]});
const scrollEnd=()=>{$('msgs').scrollTop=1e9};
/* The page from an AI reply. Works when the closing fence is missing (reply cut off), when there is text before the page, and never lets a stray ```html reach the preview. */
function extractHtml(o){o=String(o||'');const m=/```html[ \t]*\r?\n?([\s\S]*?)(?:```|$)/i.exec(o);let h=m?m[1]:'';
  if(!h.trim()){const i=o.search(/<!doctype html|<html[\s>]/i);if(i<0)return'';h=o.slice(i)}
  h=h.replace(/```[\s\S]*$/,'').trim();const j=h.search(/<!doctype|<html|<head|<body/i);if(j>0)h=h.slice(j);
  return h.indexOf('<')<0?'':h}
function parseJSON(t){try{const m=/\{[\s\S]*\}/.exec(t||'');return m?JSON.parse(m[0]):null}catch(e){return null}}
function loadConvs(){try{const v=JSON.parse(localStorage.getItem(LSK)||'[]',(k,x)=>typeof x==='string'&&/^media\/[\w.-]+$/.test(x)?'?api=media&f='+x.slice(6):x);convs=Array.isArray(v)?v:[]}catch(e){convs=[]}
  try{localStorage.setItem('tri_t','1');localStorage.removeItem('tri_t')}catch(e){canSave=false}
  convs.forEach(c=>c.msgs.forEach(m=>{if(m.run)m.run.steps.forEach(s=>{if(s.agent==='frontend')s.html=extractHtml(s.output)})}))}
function persist(){if(!canSave)return;convs.sort((a,b)=>b.t-a.t);
  for(let i=0;i<40;i++){try{localStorage.setItem(LSK,JSON.stringify(convs,(k,v)=>k==='html'?undefined:v));return}
  catch(e){if(!/quota/i.test((e&&e.name)||'')){canSave=false;return}if(shedImgs())continue;if(convs.length<2){toast('Storage is full: this chat will not be saved');return}convs.pop()}}}
function shedImgs(){for(let k=convs.length-1;k>=0;k--){const c=convs[k];let hit=false;c.msgs.forEach((m,j)=>{if(m.i&&m.i.length&&!(c===cur&&j>=c.msgs.length-2)){m.ig=m.i.length;m.i=null;hit=true}});if(hit)return true}return false}
function touch(){if(!convs.includes(cur))convs.unshift(cur);cur.t=Date.now();persist();drawSide()}
function resetOut(){$('pv').classList.remove('has');setPreview('');$('pkgcard').hidden=true;$('tl').innerHTML='';$('insp').textContent='Select a step.';$('pipe').innerHTML=typeof pzFlowHtml==='function'?pzFlowHtml():PIPE0;if($('impl'))$('impl').hidden=true;sbar()}
function showOut(b){if(innerWidth<=900)document.body.classList.toggle('showout',b)}
/* rendering */
function bub(role,html){const d=document.createElement('div');d.className='m '+role;d.innerHTML=html;$('msgs').appendChild(d);scrollEnd();return d}
function anHtml(an){if(!an)return'';const k=an.fallback?['direct','Direct']:an.intent==='refine'?['refine','Refine']:an.intent==='question'?['question','Answer']:KL[an.intent]||['build','Build'];
  return `<div class="an"><b class="k k-${k[0]}">${k[1]}</b><span>${esc(an.summary)}</span>${an.by?`<small>${byHtml(an.by)}</small>`:''}</div>`}
/* plain chat answers: no 'Answer' badge or summary line, the reply is typed out like an AI writing it */
const isQA=an=>!!an&&an.intent==='question';
const txHead=an=>isQA(an)?'':anHtml(an);
/* date and time like Messenger, 12-hour: "1/18/22, 3:54 AM". Not shown on every message: click a message to show it below that message (see 15-message-time.js). */
const fmtStamp=ts=>{const d=new Date(ts);return isNaN(d)?'':d.toLocaleDateString('en-US',{month:'numeric',day:'numeric',year:'2-digit'})+', '+d.toLocaleTimeString('en-US',{hour:'numeric',minute:'2-digit',hour12:true})};
function pushMsg(c,m){m.ts=m.ts||Date.now();c.msgs.push(m);return m}
const metaHtml=(an,h)=>isQA(an)&&an.by&&!an.fallback?'<div class="rmeta"'+(h?' hidden':'')+'>'+byHtml(an.by)+'</div>':'';
function typeInto(box){return new Promise(res=>{
  const rm=window.matchMedia&&matchMedia('(prefers-reduced-motion: reduce)').matches,nodes=[];
  const w=document.createTreeWalker(box,NodeFilter.SHOW_TEXT,{acceptNode:n=>n.nodeValue.length&&!(n.parentNode.closest&&n.parentNode.closest('button'))?NodeFilter.FILTER_ACCEPT:NodeFilter.FILTER_REJECT});
  for(let n;n=w.nextNode();)nodes.push([n,n.nodeValue]);
  const total=nodes.reduce((a,x)=>a+x[1].length,0);
  if(rm||document.hidden||!total){res();return}
  nodes.forEach(x=>{x[0].nodeValue=''});
  const caret=document.createElement('span');caret.className='tcur';
  const per=Math.max(1,Math.ceil(total/200)),box2=$('msgs');let i=0,off=0,fin=false,tm=0;
  const finish=()=>{if(fin)return;fin=true;clearInterval(tm);box.removeEventListener('click',finish);nodes.forEach(x=>{x[0].nodeValue=x[1]});caret.remove();res()};
  box.addEventListener('click',finish);
  tm=setInterval(()=>{
    if(stopped||document.hidden||!box.isConnected)return finish();
    const near=box2.scrollHeight-box2.scrollTop-box2.clientHeight<140;
    let n=per;
    while(n>0&&i<nodes.length){const [nd,full]=nodes[i],take=Math.min(n,full.length-off);off+=take;n-=take;nd.nodeValue=full.slice(0,off);if(off>=full.length){i++;off=0}}
    if(i>=nodes.length)return finish();
    const cn=nodes[i][0];if(cn.parentNode)cn.parentNode.insertBefore(caret,cn.nextSibling);
    if(near)scrollEnd();
  },18)})}
/* Response actions under every text reply: copy, share, listen, like, dislike, retry */
let SPK=null;
function speakText(t){const c=String(t).replace(/```[\s\S]*?```/g,' code block. ').replace(/`([^`]*)`/g,'$1').replace(/\[([^\]]*)\]\([^)]*\)/g,'$1').replace(/[*_#>|~-]{1,}/g,' ').replace(/\s+/g,' ').trim();
  const tl=((c.toLowerCase().match(/\b(ang|ng|mga|ko|mo|po|na|sa|ako|ikaw|ito|hindi|para)\b/g))||[]).length>=3;
  const u=new SpeechSynthesisUtterance(c.slice(0,6000));u.lang=tl?'fil-PH':(document.documentElement.lang||'en-US');return u}
function addBar(d,m){if(!d||!m||m.k!=='text'||d.querySelector('.ab'))return;
  const bar=document.createElement('div');bar.className='ab';
  const B=(ic,label,fn)=>{const b=document.createElement('button');b.type='button';b.title=label;b.setAttribute('aria-label',label);b.innerHTML='<i class="bi bi-'+ic+'"></i>';b.onclick=()=>fn(b);bar.appendChild(b);return b};
  B('copy','Copy',()=>copyText(m.t));
  B('box-arrow-up','Share',async()=>{if(navigator.share){try{await navigator.share({text:m.t})}catch(e){}}else copyText(m.t)});
  const L=B('play','Listen',b=>{if(!('speechSynthesis' in window)){toast('Listening is not supported in this browser');return}
    if(SPK&&SPK.b===b){speechSynthesis.cancel();return}
    speechSynthesis.cancel();const u=speakText(m.t),ic=b.querySelector('i'),done=()=>{ic.className='bi bi-play';b.title='Listen';if(SPK&&SPK.b===b)SPK=null};
    SPK={b};ic.className='bi bi-stop-fill';b.title='Stop';u.onend=done;u.onerror=done;speechSynthesis.speak(u)});
  const up=B('hand-thumbs-up','Good response',()=>fb2('up')),dn=B('hand-thumbs-down','Bad response',()=>fb2('down'));
  function paint(){up.classList.toggle('on',m.fb==='up');dn.classList.toggle('on',m.fb==='down');up.querySelector('i').className='bi bi-hand-thumbs-up'+(m.fb==='up'?'-fill':'');dn.querySelector('i').className='bi bi-hand-thumbs-down'+(m.fb==='down'?'-fill':'')}
  function fb2(v){m.fb=m.fb===v?'':v;persist();paint();if(m.fb)toast(m.fb==='up'?'Thanks for the feedback':'Thanks, noted. Try Retry for another answer.')}
  paint();
  B('arrow-repeat','Retry',()=>{if(busy){toast('Stop the current reply first');return}
    const i=cur.msgs.indexOf(m);if(i<1)return;let u=i-1;while(u>=0&&cur.msgs[u].r!=='u')u--;if(u<0)return;
    const um=cur.msgs[u],im=(um.i||[]).slice();cur.msgs=cur.msgs.slice(0,u);touch();openConv(cur);pimg=im;guard(()=>handle(um.t))});
  d.appendChild(bar);const n=document.createElement('div');n.className='abn';n.textContent='AI Lab is AI and can make mistakes.';d.appendChild(n)}
async function showText(el,an,t){
  const lm0=cur.msgs[cur.msgs.length-1];el._ts=lm0&&lm0.t===t?lm0.ts:Date.now();el.innerHTML=txHead(an)+'<div class="tx">'+fmtTx(t)+'</div>'+metaHtml(an,true);
  await typeInto(el.querySelector('.tx'));
  const mt=el.querySelector('.rmeta');if(mt)mt.hidden=false;const lm=cur.msgs[cur.msgs.length-1];if(lm&&lm.k==='text'&&lm.t===t)addBar(el,lm);scrollEnd()}
/* activity log: what each AI is doing, live, then a collapsed summary you can open (same idea as a tool-call log) */
const DOING={director:'Planning the brief and design direction',image:'Generating the image',vector:'Drawing the vector design',video:'Rendering the video',writer:'Writing the text',frontend:'Writing the page (HTML, CSS, JavaScript)',backend:'Writing the PHP and MySQL code',security:'Reviewing the code against the security checklist',ux:'Designing the UI/UX (flows, layout, design tokens, accessibility)',qa:'Writing the test plan and checking for bugs'};
function stepNote(d){if(!d)return'';if(d.note)return d.note;if(d.html)return'Built '+Math.max(1,Math.round(d.html.length/1024))+' KB of HTML';
  if(d.output&&typeof d.output==='string'){const o=d.output.replace(/\s+/g,' ').trim();return o.length>260?o.slice(0,260)+'…':o}return''}
function stepsHtml(pl,done,c,st){
  const lg=(done&&done.log)||[],fin=c<0,errs=done.filter(x=>x&&x.status==='error').length+lg.filter(x=>x.st==='err').length;
  const ds=st&&st.dataset,open=ds&&ds.open!==undefined?ds.open==='1':(!fin||errs>0),rows=new Set(((ds&&ds.rows)||'').split(',').filter(Boolean)),t0=+((ds&&ds.t)||0)||Date.now();
  const ms=done.reduce((n,x)=>n+((x&&x.ms)||0),0)+lg.reduce((n,x)=>n+(x.ms||0),0),cnt=pl.length+lg.length;
  const head=`<button type="button" class="alh"><i class="bi bi-chevron-down alc"></i>${fin?'':'<span class="sp sm" style="--d:-'+(Date.now()%2400)+'ms"></span>'}<span class="alt">${fin?'Ran '+cnt+' step'+(cnt===1?'':'s')+(errs?' · '+errs+' failed':'')+(ms?' · '+(ms/1000).toFixed(1)+' s':''):'Working · step '+(Math.min(c+1,pl.length))+' of '+pl.length}</span></button>`;
  const row=(k,cls,tag,text,right,detail,after)=>`<div class="ar s-${cls}${rows.has(k)?' open':''}" data-k="${k}"><button type="button" class="arh"><i class="dot"></i>${tag?'<b>'+tag+'</b>':''}<span class="at">${esc(text)}</span><small>${right}</small><i class="bi bi-chevron-right arc"></i></button><div class="ard">${detail}</div></div>${after||''}`;
  const dl=(a,b)=>b?`<div><span>${a}</span>${esc(b)}</div>`:'';
  let body='';
  pl.forEach(([a,p],i)=>{const d=done[i],k=d?(d.status==='error'?'err':d.failover_used?'fo':'ok'):i===c?'run':'';
    const right=d?aiIc(d.used)+esc(nm(d.used))+(d.failover_used?' (failover)':'')+' · '+d.ms+' ms':i===c?aiIc(p)+esc(nm(p))+' · <span data-t0="'+t0+'">0 s</span>':aiIc(p)+esc(nm(p));
    const det=d?dl('AI',nm(d.used)+(d.failover_used?' (failover from '+nm(d.requested||p)+')':''))+dl('Time',d.ms+' ms')+dl('Result',stepNote(d))+(d.error?dl('Raw error',String(d.error).slice(0,400)):''):(i===c?'<div><span>Status</span>Working on it…</div>':'<div><span>Status</span>Waiting</div>');
    const fr=d&&d.status==='error'&&d.error?`<div class="sre" title="${esc(String(d.error).slice(0,300))}">${esc(friendlyErr(d.error,d.agent||a))}</div>`:'';
    body+=row('s'+i,k,IC[a]||'',(DOING[a]||ROLE[a]||a),right,det,fr);
    lg.forEach((x,xi)=>{if(x.after===i)body+=row('x'+xi,x.st||'ok','',x.t,x.ms?x.ms+' ms':(x.st==='run'?'working…':''),dl('Result',x.n||''))})});
  return `<div class="alog${open?' open':''}">${head}<div class="alb">${body}</div></div>`}
