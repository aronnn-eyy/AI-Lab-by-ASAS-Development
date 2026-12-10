/* ---- Resumable chat ----
   The reply is written by a worker on the server and saved in MySQL as it grows. Refreshing or closing this page never stops it:
   the page reads it again (history, then a read-only stream or 1-second polling). Only the Stop button calls ?api=chat_stop. */
async function capi(a,body,q){const r=await fetch('?api='+a+(q||''),{method:body?'POST':'GET',headers:{'Content-Type':'application/json','X-CSRF':CSRF},body:body?JSON.stringify(body):undefined,cache:'no-store'});
  let j={};try{j=await r.json()}catch(e){}
  if(!r.ok){const er=new Error(j.error||('HTTP '+r.status));er.status=r.status;er.nodb=!!j.nodb;throw er}return j}
const byLine=j=>{const mt=j.meta||{},u=mt.used||j.provider;return u?(mt.failover_used&&mt.requested&&mt.requested!==u?(NAMES[mt.requested]||mt.requested)+' unavailable \u2192 ':'')+(NAMES[u]||u)+' \u00b7 '+(mt.ms||j.ms||0)+' ms'+(j.status==='stopped'?' \u00b7 stopped':''):'Chat'};
function paintChat(el,m){const gen=m.st==='generating';
  if(gen&&!m.t){el.innerHTML='<div class="an"><span class="sp"></span><span>Thinking…</span></div>';return}
  el._ts=m.ts;el.innerHTML=txHead(m.an)+'<div class="tx">'+fmtTx(m.t)+(gen?'<span class="tcur"></span>':'')+'</div>'+(m.err&&m.t?'<div class="tx">'+esc(friendlyErr(m.err,'writer')||m.err)+'</div>':'')+metaHtml(m.an,gen)}
/* Follow one generation until it is completed, stopped or failed. Used right after sending AND after a page load. Resolves when it ends. */
function followStream(el,m,o){return new Promise(resolve=>{
  const S={sid:m.sid,m,es:null,tm:0,wd:0,pt:0,fin:false,stopping:false};STREAM=S;$('pause').hidden=true;syncBtn();
  const near=()=>{const b=$('msgs');return b.scrollHeight-b.scrollTop-b.clientHeight<140};
  const paint=()=>{S.pt=0;if(S.fin)return;const n=near();paintChat(el,m);if(n)scrollEnd()};
  const soon=()=>{if(!S.pt)S.pt=setTimeout(paint,80)};
  const close=()=>{if(S.es){S.es.close();S.es=null}clearTimeout(S.tm);clearTimeout(S.wd);clearTimeout(S.pt);S.pt=0};
  S.end=j=>{if(S.fin)return;S.fin=true;close();
    const st=(j&&j.status)||'stopped';if(j&&typeof j.content==='string')m.t=j.content;
    m.st=st;m.err=(j&&j.error)||'';m.an={...m.an,by:byLine(j||{status:st})};
    if(!m.t){m.t=st==='stopped'?'Stopped before any text arrived.':(friendlyErr(m.err,'writer')||'The AI did not answer. Try again.');m.err=''}
    paintChat(el,m);addBar(el,m);if(STREAM===S)STREAM=null;touch();syncBtn();scrollEnd();resolve()};
  const got=j=>{if(S.fin)return;if(j.status==='generating'){if(j.content!==m.t){m.t=j.content;soon()}}else S.end(j)};
  const poll=async()=>{if(S.fin)return;
    try{got(await capi('chat_status',null,'&id='+S.sid))}catch(e){if(e.status===404){S.end({status:'error',content:m.t,error:'This reply is no longer on the server.',meta:{}});return}}
    if(!S.fin)S.tm=setTimeout(poll,1000)};
  const live=()=>{if(typeof EventSource==='undefined')return poll();let ok=false;
    try{S.es=new EventSource('?api=chat_stream&id='+S.sid)}catch(e){return poll()}
    const fall=()=>{if(S.fin)return;if(S.es){S.es.close();S.es=null}clearTimeout(S.wd);poll()};   // stream blocked, buffered or dropped: poll instead (the server keeps writing either way)
    S.wd=setTimeout(()=>{if(!ok)fall()},5000);
    S.es.addEventListener('snap',e=>{ok=true;clearTimeout(S.wd);m.t=JSON.parse(e.data).content;soon()});
    S.es.addEventListener('delta',e=>{ok=true;m.t+=JSON.parse(e.data).t;soon()});
    S.es.addEventListener('done',e=>{ok=true;S.end(JSON.parse(e.data))});
    S.es.addEventListener('gone',()=>S.end({status:'error',content:m.t,error:'This reply is no longer on the server.',meta:{}}));
    S.es.onerror=fall};
  paint();live();
  if(o&&o.stopNow)stopStream()})}
/* Stop button: tell the server FIRST (it aborts the upstream AI call and saves the partial text), then close the local reader. */
async function stopStream(){const S=STREAM;if(!S||S.stopping||S.fin)return;S.stopping=true;let j;
  try{j=await capi('chat_stop',{},'&id='+S.sid)}
  catch(e){if(e.status===404){S.end({status:'stopped',content:S.m.t,meta:{}});return}S.stopping=false;stopped=false;toast('Could not stop the reply: '+e.message);return}
  S.end(j)}
/* Page load / switching chats: read the saved conversation from MySQL. A reply that is still "generating" is shown with what it has so far and followed to the end. */
async function chatResume(c){
  if(DEMO||!c||busy)return;let h;
  try{h=await capi('chat_history',null,'&conv='+encodeURIComponent(c.id))}catch(e){return}
  if(cur!==c||busy)return;   // switched chats or started a new message meanwhile
  const rows=(h.messages||[]),asst=rows.filter(r=>r.role==='assistant'&&r.stream_id),elOf=m=>[...$('msgs').children].find(x=>x._m===m);
  c.msgs.filter(x=>x.sid&&x.st==='generating'&&!asst.some(r=>r.stream_id===x.sid)).forEach(m=>{   // the server no longer has it (database was reset)
    m.st='error';m.t=m.t||'This reply is no longer on the server.';const e=elOf(m);if(e)e.replaceWith(drawMsg(m))});
  asst.forEach(r=>{const m=c.msgs.find(x=>x.sid===r.stream_id);
    if(!m||m.st!=='generating'||r.status==='generating')return;
    m.t=r.content;m.st=r.status;m.err=r.error||'';m.an={...m.an,by:byLine(r)};   // it finished while this page was closed
    if(!m.t){m.t=r.status==='stopped'?'Stopped before any text arrived.':(friendlyErr(m.err,'writer')||'The AI did not answer. Try again.');m.err=''}
    const e=elOf(m);if(e)e.replaceWith(drawMsg(m))});
  const lastRow=rows[rows.length-1],lastMsg=c.msgs[c.msgs.length-1];
  if(lastRow&&lastRow.role==='assistant'&&lastRow.stream_id&&lastMsg&&lastMsg.r==='u'&&!c.msgs.some(x=>x.sid===lastRow.stream_id)){   // the page was reloaded before it saved this reply
    const prev=rows[rows.length-2];
    if(lastRow.status==='generating'||(prev&&prev.role==='user'&&prev.content===lastMsg.t)){
      const m={r:'a',k:'text',t:lastRow.content,an:{intent:'question',summary:'',brief:'',reply:'',by:byLine(lastRow)},sid:lastRow.stream_id,st:lastRow.status,err:lastRow.error||''};
      pushMsg(c,m);$('msgs').appendChild(drawMsg(m))}}
  persist();
  const m=c.msgs[c.msgs.length-1],row=m&&m.sid?asst.find(r=>r.stream_id===m.sid):null;
  if(m&&m.sid&&row&&row.status==='generating'){   // still running: show what it has and follow it (this is what makes a refresh harmless)
    m.t=row.content;m.st='generating';let e=elOf(m);if(!e){e=drawMsg(m);$('msgs').appendChild(e)}else paintChat(e,m);
    guard(()=>followStream(e,m))}}
async function runChat(ael,text,ro){
  const p=chatAI(ro);
  if(!p){const a0={intent:'question',summary:text.slice(0,160),brief:text,reply:'',by:'Chat'},t0='No AI is switched on. Open Settings > API keys, save a key (Groq and Gemini are free) and try again.';pushMsg(cur,{r:'a',k:'text',t:t0,an:a0});touch();await showText(ael,a0,t0);return}
  ael.innerHTML='<div class="an"><span class="sp"></span><span>Thinking…</span></div>';
  const hist=cur.msgs.slice(-13,-1).filter(m=>(m.r==='u'&&m.t)||(m.r==='a'&&m.k==='text'&&m.t)).map(m=>(m.r==='u'?'User: ':'Assistant: ')+String(m.t).slice(0,1200)).join('\n'),
    ctx=(userName()||'(name unknown)')+'\n'+hist+(coText('chat')?'\n\nResponse preferences from the user (these override the default brevity): '+coText('chat'):'');
  let st=null,s=null;
  try{st=await capi('chat',{conv:cur.id,prompt:text,ctx,data:fileData(),images:ACTIMG,provider:p,...ro})}   // saved + started on the server: it no longer depends on this page
  catch(e){
    if(e.nodb||e.status===503){try{s=await api('step',{n:1,agent:'writer',kind:'chat',provider:p,prompt:text,ctx,data:fileData(),...ro})}catch(e2){s={status:'error',error:e2.message}}}   // no MySQL: the old one-shot call
    else s={status:'error',error:e.message}}
  if(!st){if(stopped)return stoppedMsg(ael,null);
    const ok=s.status==='ok'&&s.output,t=ok?String(s.output).trim():(friendlyErr(s.error,'writer')||'The AI did not answer. Try again.');
    const a0={intent:'question',summary:text.slice(0,160),brief:text,reply:'',by:ok?(NAMES[s.used]||s.used)+' \u00b7 '+s.ms+' ms':'Chat'};
    pushMsg(cur,{r:'a',k:'text',t,an:a0});touch();await showText(ael,a0,t);return}
  const a0={intent:'question',summary:text.slice(0,160),brief:text,reply:'',by:'Chat'},m={r:'a',k:'text',t:'',an:a0,sid:st.stream_id,st:'generating'};
  pushMsg(cur,m);touch();   // saved at once, so a refresh finds it and resumes
  await followStream(ael,m,{stopNow:stopped})}
function creativePlan(kind,ro){
  if(!ro.creative)throw new Error('No AI is assigned to the Creative function (director, SVG, writer). Open Settings > Routing > AI models and turn one on for it.');
  if(kind==='other'||kind==='support')return[['writer',ro.creative]];
  const d=['director',ro.creative];
  if(kind==='video')return[d,ro.vdp==='storyboard'?['writer',ro.creative]:['video','veo']];
  const o=[d];
  if(kind==='logo'||kind==='banner'){if(ro.lgo!=='svg')o.push(['image',ro.imgp]);if(ro.lgo!=='image')o.push(['vector',ro.creative])}
  else o.push(['image',ro.imgp]);
  return o}
async function pollVideo(op,tick){for(let i=0;i<110;i++){await sleep(i<2?4000:8000);if(stopped)throw new Error('STOP');const r=await api('video_poll',{op});if(r.status==='done')return r;if(r.status==='error')throw new Error(r.error||'Video failed');tick(i)}throw new Error('The video is taking too long. Try again later.')}
async function runCreative(el,an,text){
  const ro=opts(),kind=an.intent,plan=creativePlan(kind,ro),st=el.querySelector('.st'),done=[],items=[],t0=Date.now();
  const defA=coAspect(kind)||{logo:'1:1',banner:'21:9',video:'16:9',image:'1:1'}[kind]||'1:1',brief=withOpts(kind,an.brief);let dir={prompt:brief,aspect:defA,title:kind,notes:''};
  const paint=c=>{st.innerHTML=stepsHtml(plan,done,c,st);scrollEnd()};
  for(let i=0;i<plan.length;i++){try{await gate()}catch(e){return stoppedMsg(el,an)}st.dataset.t=Date.now();paint(i);const [a,p]=plan[i];let s;const t1=Date.now();
    try{
      if(a==='director'){s=await api('step',{n:i+1,agent:'director',kind,provider:p,prompt:brief,...ro});
        const j=s.status==='ok'?parseJSON(s.output):null;
        if(j&&j.prompt){dir={prompt:String(j.prompt).slice(0,1800),aspect:ASP.includes(j.aspect)?j.aspect:defA,title:String(j.title||kind).slice(0,60),notes:String(j.notes||'').slice(0,200),text:String(j.text||'').slice(0,160)}}
        if(kind==='logo')dir.aspect='1:1';if(kind==='video'&&!['16:9','9:16'].includes(dir.aspect))dir.aspect='16:9';const pa=coAspect(kind);if(pa)dir.aspect=pa;coApply(kind,dir)}
      else if(a==='writer'){const sb=kind==='video';s=await api('step',{n:i+1,agent:'writer',kind:sb?'storyboard':(kind==='support'?'support':'other'),provider:p,prompt:sb?dir.prompt:brief,data:fileData(),...ro});
        if(s.status==='ok'&&s.output){let tt=s.output.trim(),ex='';if(kind==='support'){const fm=tt.match(/```[a-z]*\r?\n([\s\S]*?)```/i);if(fm){ex=tt.replace(fm[0],'').trim();tt=fm[1].trim()}}items.push({type:'text',t:tt,extra:ex})}}
      else if(a==='vector'){
        const bgItem=kind==='banner'?items.find(x=>x.type==='image'&&!/vector|final/.test(x.title||'')):null,ov=bgItem?'overlay':'';
        const vp=brief+(dir.text?'\n\nExact text to show (spell it exactly): "'+dir.text+'"':'')+(dir.notes?'\n\nStyle notes: '+dir.notes:'');
        s=await api('step',{n:i+1,agent:'vector',kind,provider:p,prompt:vp,ctx:ov,...ro});
        if(!s.svg){(done.log||(done.log=[])).push({t:'The Vector Designer returned no SVG, retrying with a simpler brief',after:i,st:'err',n:String(s.error||s.output||'').slice(0,200)});paint(i);
          s=await api('step',{n:i+1,agent:'vector',kind,provider:p,prompt:vp+'\n\nKeep it very simple: a background, the text and 2 or 3 shapes. Reply with the ```svg block first.',ctx:ov,...ro})}
        if(!s.svg)throw new Error('No SVG returned by the Vector Designer');
        const lg=done.log||(done.log=[]),le={t:bgItem?'Placing the text over the background image and saving a JPEG (2400 px)':'Rendering the SVG to a JPEG (2400 px, white background)',after:i,st:'run',n:'',ms:0},tj=Date.now();lg.push(le);paint(i);
        try{const jp=await svgJpeg(s.svg,dir.aspect,bgItem?bgItem.url:''),u=await api('media_jpeg',{data:jp});
          if(bgItem)items.unshift({type:'image',url:u.url,title:dir.title+' final'});else items.push({type:'image',url:u.url,title:dir.title+' vector'});le.n='Saved '+u.url;le.st='ok'}
        catch(e){le.st='err';le.n=e.message;toast('JPEG export failed: '+e.message+'. The SVG is still available.')}
        le.ms=Date.now()-tj;paint(i);
        items.push({type:'svg',svg:s.svg,title:dir.title+(ov?' text overlay':'')})}
      else if(a==='image'){const nv=coCount(kind);let ok=0;
        for(let v=0;v<nv;v++){if(v){try{await gate()}catch(e){break}}
          try{s=await api('image',{prompt:dir.prompt,aspect:dir.aspect,kind,provider:p,fallback:true});if(s.url){items.push({type:'image',url:s.url,title:dir.title+(nv>1?' '+(v+1):'')});ok++}}
          catch(e){if(!ok)throw e;toast('Variation '+(v+1)+' failed: '+e.message)}}}
      else if(a==='video'){const v=await api('video_start',{prompt:dir.prompt,aspect:dir.aspect});
        const r=await pollVideo(v.op,()=>{const sm=st.querySelector('.s-run small');if(sm)sm.textContent='Veo rendering… '+Math.round((Date.now()-t1)/1000)+' s'});
        s={status:'ok',used:'veo',requested:'veo',ms:Date.now()-t1};items.push({type:'video',url:r.url,demo:!!r.demo,title:dir.title})}
    }catch(e){if(stopped)return stoppedMsg(el,an);s={status:'error',used:p,requested:p,failover_used:false,ms:Date.now()-t1,error:e.message}}
    const note=a==='director'?'Aspect '+dir.aspect+' · '+String(dir.prompt).slice(0,220):a==='image'?(s.url?'Saved '+s.url:''):a==='vector'?(s.svg?'SVG, '+(Math.round(s.svg.length/102.4)/10)+' KB':''):a==='video'?(items.some(x=>x.type==='video')?'Video file saved':''):a==='writer'?String(s.output||'').slice(0,220):'';
    done[i]={agent:a,requested:p,used:s.used||p,failover_used:!!s.failover_used,status:s.status||'ok',ms:s.ms||0,error:s.error||null,note};
    if(a==='video'&&s.status==='error'&&ro.vdp==='veo'){/* keep going: user still sees the prompt */}
  }
  (done.log||(done.log=[])).push({t:items.length?'Prepared '+items.length+' file'+(items.length===1?'':'s')+' for preview and download':'No files were produced',after:plan.length-1,st:items.length?'ok':'err',n:items.map(it=>it.type==='svg'?'SVG':it.type==='image'?EXT(it.url,'png').toUpperCase():it.type==='video'?'Video':'Text').join(' · ')});
  paint(-1);
  const m={r:'a',k:'media',an,kind,prompt:text,dir:{title:dir.title,notes:dir.notes,prompt:dir.prompt,aspect:dir.aspect},items,steps:done,log:done.log};
  pushMsg(cur,m);touch();const nd=drawMsg(m);el.replaceWith(nd);scrollEnd()}
function mkBtn(label,icon,fn){const b=document.createElement('button');b.type='button';b.className='mini';b.innerHTML='<i class="bi bi-'+icon+'"></i> '+label;b.onclick=fn;return b}
function mkLink(label,icon,href,dlname){const a=document.createElement('a');a.className='mini';a.href=href;a.innerHTML='<i class="bi bi-'+icon+'"></i> '+label;if(dlname!==undefined)a.download=dlname;else{a.target='_blank';a.rel='noopener'}return a}
function saveBlob(name,blob){const u=URL.createObjectURL(blob),a=document.createElement('a');a.href=u;a.download=name;document.body.appendChild(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(u),2000)}
async function copyText(t){let ok=false;try{await navigator.clipboard.writeText(t);ok=true}catch(e){try{const a=document.createElement('textarea');a.value=t;a.setAttribute('readonly','');a.style.cssText='position:fixed;top:0;left:0;opacity:0';document.body.appendChild(a);a.select();a.setSelectionRange(0,t.length);ok=document.execCommand('copy');a.remove()}catch(e2){}}toast(ok?'Copied':'Could not copy. Select the text and copy it');return ok}
function slug(s){return String(s||'ai-lab').toLowerCase().replace(/[^a-z0-9]+/g,'-').replace(/^-|-$/g,'').slice(0,40)||'ai-lab'}
const EXT=(u,d)=>{const m=String(u).match(/\.(png|jpe?g|webp|gif|svg|mp4|webm)(\?|$)/i);if(m)return m[1].toLowerCase().replace('jpeg','jpg');if(/^data:image\/svg/.test(u))return 'svg';if(/^data:image\/(png|jpe?g|webp|gif)/.test(u))return RegExp.$1.replace('jpeg','jpg');return d};
function itemInfo(it,m,idx){const base=slug((it.title&&it.title!==m.kind?it.title:'')||(m.dir&&m.dir.title)||m.kind),tag=(m.items.length>1&&(m.items.filter(x=>x.type===it.type).length>1))?'-'+(idx+1):'';
  if(it.type==='svg')return{name:base+tag+'.svg',kind:'SVG vector'};
  if(it.type==='video')return{name:base+tag+'.'+EXT(it.url||'','mp4'),kind:'Video'};
  if(it.type==='text')return{name:base+tag+'.txt',kind:'Text'};
  const e=EXT(it.url||'','png');return{name:base+tag+'.'+e,kind:e.toUpperCase()+' image'}}
function thumb(it){const t=document.createElement('span');t.className='th';
  if(it.type==='svg'){t.classList.add('sv');const im=new Image();im.alt='';im.src='data:image/svg+xml;charset=utf-8,'+encodeURIComponent(it.svg);t.appendChild(im)}
  else if(it.type==='image'){const im=new Image();im.alt='';im.loading='lazy';im.src=it.url;im.onerror=()=>{t.className='th ic';t.innerHTML='<i class="bi bi-image"></i>'};t.appendChild(im)}
  else if(it.type==='video'){t.classList.add('ic','k-video');t.innerHTML='<i class="bi bi-play-circle-fill"></i>'}
  else{t.classList.add('ic','k-text');t.innerHTML='<i class="bi bi-file-earmark-text"></i>'}
  return t}
function fileRow(it,m,idx){const inf=itemInfo(it,m,idx),b=document.createElement('button');b.type='button';b.className='fl';b.title='Preview '+inf.name;
  b.appendChild(thumb(it));const n=document.createElement('span');n.className='nm';n.innerHTML='<b>'+esc(inf.name)+'</b><small>'+esc(inf.kind)+' · tap to preview</small>';b.appendChild(n);
  const g=document.createElement('i');g.className='bi bi-arrows-angle-expand go';b.appendChild(g);b.onclick=()=>openItem(it,m,idx);return b}
function openItem(it,m,idx){const inf=itemInfo(it,m,idx),dl=$('pvdlg'),st=dl.querySelector('.stage'),ac=dl.querySelector('.acts');
  dl.querySelector('.hd b').textContent=inf.name;st.className='stage';st.innerHTML='';ac.innerHTML='';
  const ph=t=>{const d=document.createElement('div');d.className='ph';d.innerHTML=t;return d};
  if(it.type==='text'){const pt=plainText(it.t);st.classList.add('txt');const d=document.createElement('div');d.className='tx';d.textContent=pt;st.appendChild(d);
    ac.append(mkBtn('Copy','clipboard',()=>copyText(pt)),mkBtn('Save .txt','download',()=>saveBlob(inf.name,new Blob([pt],{type:'text/plain'}))))}
  else if(it.type==='svg'){const im=new Image();im.alt=inf.name;im.src='data:image/svg+xml;charset=utf-8,'+encodeURIComponent(it.svg);st.appendChild(im);
    ac.append(mkBtn('Download SVG','download',()=>saveBlob(inf.name,new Blob([it.svg],{type:'image/svg+xml'}))),mkBtn('Copy code','clipboard',()=>copyText(it.svg)))}
  else if(it.type==='video'){if(it.demo||!it.url)st.appendChild(ph('<i class="bi bi-camera-video" style="font-size:26px"></i>No video file was returned. Check the Veo setup in Settings, or use Storyboard only.'));
    else{const v=document.createElement('video');v.src=it.url;v.controls=true;v.playsInline=true;v.autoplay=true;st.appendChild(v);ac.append(mkLink('Download','download',it.url,inf.name),mkLink('Open','box-arrow-up-right',it.url))}}
  else{const im=new Image();im.alt=inf.name;im.src=it.url;im.onerror=()=>im.replaceWith(ph('This file is gone from the media folder (files are deleted after 30 days). Regenerate it.'));st.appendChild(im);
    ac.append(mkLink('Download','download',it.url,inf.name),mkLink('Open','box-arrow-up-right',it.url))}
  if(!dl.open)dl.showModal()}
function fillMedia(d,m){
  d.innerHTML=anHtml(m.an)+'<div class="st">'+stepsHtml(m.steps.map(s=>[s.agent,s.requested||s.used]),Object.assign(m.steps.slice(),{log:m.log||[]}),-1)+'</div>'+(m.dir&&m.dir.notes?'<p class="note">'+esc(m.dir.notes)+'</p>':'')+'<div class="gal"></div><div class="act"></div>';
  const g=d.querySelector('.gal'),act=d.querySelector('.act');
  if(m.kind==='support'){m.items.forEach((it,i)=>{if(it.type!=='text'){g.appendChild(fileRow(it,m,i));return}
    const pre=document.createElement('div');pre.className='spr';pre.textContent=it.t;g.appendChild(pre);
    if(it.extra){const n=document.createElement('p');n.className='note';n.textContent=it.extra;g.appendChild(n)}
    act.append(mkBtn('Copy','clipboard',()=>copyText(it.t)),mkBtn('Save .txt','download',()=>saveBlob('support-assistant-prompt.txt',new Blob([it.t],{type:'text/plain'}))),mkBtn('Expand','arrows-angle-expand',()=>openItem(it,m,i)))})}
  else m.items.forEach((it,i)=>g.appendChild(fileRow(it,m,i)));
  if(!m.items.length){const fs=m.steps.find(s=>s.status==='error'&&s.error)||{};const x=document.createElement('div');x.className='tx';x.textContent='Nothing was created.'+(fs.error?' '+friendlyErr(fs.error,fs.agent):'');if(fs.error)x.title=String(fs.error).slice(0,300);d.insertBefore(x,act)}
  if(m.kind==='video'&&m.dir&&m.dir.prompt&&!m.items.some(i=>i.type==='video')){const x=document.createElement('p');x.className='note';x.innerHTML='<b>Prompt used:</b> '+esc(m.dir.prompt);d.insertBefore(x,act)}
  act.appendChild(mkBtn('Regenerate','arrow-repeat',()=>regen(m)))}
function regen(m){guard(async()=>{const um={r:'u',t:'Regenerate: '+m.prompt.slice(0,80)};pushMsg(cur,um);$('msgs').appendChild(drawMsg(um));
  const an={...m.an,fallback:false},el=bub('a',anHtml(an)+'<div class="st"></div>');touch();await runCreative(el,an,m.prompt)})}
/* wiring */
document.addEventListener('click',e=>{const h=e.target.closest('.alh');
  if(h){const lg=h.parentElement,box=h.closest('.st'),o=!lg.classList.contains('open');lg.classList.toggle('open',o);if(box)box.dataset.open=o?'1':'0';return}
  const r=e.target.closest('.arh');if(r){const row=r.parentElement,box=r.closest('.st');row.classList.toggle('open');
    if(box){const set=new Set((box.dataset.rows||'').split(',').filter(Boolean));row.classList.contains('open')?set.add(row.dataset.k):set.delete(row.dataset.k);box.dataset.rows=[...set].join(',')}}});
setInterval(()=>document.querySelectorAll('[data-t0]').forEach(n=>{n.textContent=Math.max(0,Math.round((Date.now()-n.dataset.t0)/1000))+' s'}),1000);
document.addEventListener('click',e=>{
  const cp=e.target.closest('[data-copy]');if(cp){const pre=cp.parentElement&&cp.parentElement.querySelector('pre');if(pre&&!cp.dataset.busy){cp.dataset.busy='1';copyText(pre.textContent).then(ok=>{cp.innerHTML=ok?'<i class="bi bi-check2"></i> Copied':'<i class="bi bi-x-lg"></i> Failed';setTimeout(()=>{cp.innerHTML='<i class="bi bi-clipboard"></i> Copy';delete cp.dataset.busy},1500)})}return}
  const ed=e.target.closest('.m.u .ed');if(ed){startEdit(ed.closest('.m.u'));return}
  const ec=e.target.closest('.m.u .ec');if(ec){const d=ec.closest('.m.u');d.replaceWith(drawMsg(d._m));return}
  const es=e.target.closest('.m.u .es');if(es){editResend(es.closest('.m.u'));return}
  const qx=e.target.closest('[data-qx]');if(qx){queue.splice(+qx.dataset.qx,1);drawQueue();return}
  const qe=e.target.closest('[data-qe]');if(qe){const q=queue.splice(+qe.dataset.qe,1)[0];if(q){$('prompt').value=q.t;pend=q.f.slice();pimg=(q.i||[]).slice();drawFiles();grow();syncBtn();$('prompt').focus()}drawQueue();return}
  const zi=e.target.closest('img[data-zoom]');if(zi){zoomImg(zi.src,zi.dataset.name||'');return}
  const ri=e.target.closest('[data-ri]');if(ri){pimg.splice(+ri.dataset.ri,1);drawFiles();syncBtn();return}
  const rmz=e.target.closest('[data-rmz]');if(rmz){const z=rmz.dataset.rmz,mine=n=>n===z+' (file list)'||n.startsWith(z+'/');pend=pend.filter(n=>!mine(n));cur.files=cur.files.filter(x=>!mine(x.name));touch();drawFiles();return}
  const rm=e.target.closest('[data-rm]');if(rm){const name=rm.dataset.rm;pend=pend.filter(n=>n!==name);cur.files=cur.files.filter(x=>x.name!==name);touch();drawFiles();return}
  const fp=e.target.closest('.fc[data-fp],.fc[data-fpz]');if(fp){previewFile(fp.dataset.fp||fp.dataset.fpz,!!fp.dataset.fpz);return}
  const dc=e.target.closest('[data-del]');if(dc){const id=dc.dataset.del;
    if(dc.dataset.arm){convs=convs.filter(c=>c.id!==id);persist();if(cur.id===id)openConv(mk());else drawSide()}
    else{dc.dataset.arm='1';dc.textContent='Delete?';dc.classList.add('arm');setTimeout(()=>{dc.dataset.arm='';dc.innerHTML='<i class="bi bi-x-lg"></i>';dc.classList.remove('arm')},2500)}return}
  const c=e.target.closest('[data-c]');if(c){const x=convs.find(v=>v.id===c.dataset.c);if(busy&&!RUN&&x&&x!==cur){toast('Stop the current reply before switching chats');return}if(x&&x!==cur)openConv(x);document.body.classList.remove('showside')}});
$('cl').addEventListener('keydown',e=>{if((e.key==='Enter'||e.key===' ')&&e.target.dataset.c){e.preventDefault();e.target.click()}});
$('q').oninput=drawSide;$('newc').onclick=()=>{if(busy&&!RUN){toast('Stop the current reply before starting a new chat');return}openConv(mk());document.body.classList.remove('showside');$('prompt').focus()};
$('sall').onclick=()=>{sideAll=!sideAll;drawSide()};
$('snav').addEventListener('click',e=>{const b=e.target.closest('[data-sn]');if(!b)return;const k=b.dataset.sn;document.body.classList.remove('showside');
  openX(k)});
$('sqb').onclick=()=>{const o=$('side').classList.toggle('qopen');if(o)$('q').focus();else{$('q').value='';drawSide()}};
$('xclose').onclick=()=>$('xdlg').close();$('xdlg').addEventListener('click',e=>{if(e.target===$('xdlg')){$('xdlg').close();return}
  const pad=e.target.closest('[data-xadd]');if(pad){addOnline(+pad.dataset.xadd);return}
  const pdl=e.target.closest('[data-xdel]');if(pdl){delCustom(pdl.dataset.xdel);return}
  if(e.target.closest('#xsbtn')){searchOnline();return}
  const pa=e.target.closest('[data-xall]');if(pa){PLG=pa.dataset.xall==='on'?PLUGS.map(p=>p.id):[];try{localStorage.setItem('ai_plugins',JSON.stringify(PLG))}catch(x){}drawX();drawNav();return}
  const pg=e.target.closest('[data-xpg]');if(pg){const ids=PLUGS.filter(p=>(p.g||'Added online')===pg.dataset.xpg).map(p=>p.id);PLG=pg.dataset.v==='on'?[...new Set([...PLG,...ids,...ids.flatMap(i=>plugNeeds(i))])]:PLG.filter(x=>!ids.includes(x));try{localStorage.setItem('ai_plugins',JSON.stringify(PLG))}catch(x){}drawX();drawNav();return}
  const pl=e.target.closest('[data-xp]');if(pl){const id=pl.dataset.xp;PLG=PLG.includes(id)?PLG.filter(x=>x!==id):[...new Set([...PLG,id,...plugNeeds(id)])];try{localStorage.setItem('ai_plugins',JSON.stringify(PLG))}catch(x){}drawX();drawNav();return}
  const ex=e.target.closest('[data-xe]');if(ex){cat=ex.dataset.xe;try{localStorage.setItem('tri_cat',cat)}catch(x){}drawCats();$('xdlg').close();$('prompt').focus();return}
  const tp=e.target.closest('[data-xt]');if(tp){cat='website';try{localStorage.setItem('tri_cat',cat)}catch(x){}drawCats();$('prompt').value=TPLS[+tp.dataset.xt].p;grow();syncBtn();$('xdlg').close();$('prompt').focus()}});
matchMedia('(max-width:900px)').addEventListener&&matchMedia('(max-width:900px)').addEventListener('change',drawSide);
$('run').onclick=()=>{if(busy&&!$('prompt').value.trim())stopRun();else send()};$('pause').onclick=togglePause;$('prompt').addEventListener('input',()=>{grow();syncBtn()});
$('prompt').addEventListener('keydown',e=>{if(e.key==='Enter'&&!e.shiftKey&&!e.isComposing){e.preventDefault();send()}});
$('prompt').addEventListener('paste',e=>{const cd=e.clipboardData,pim=cd?[...cd.files].filter(f=>/^image\//.test(f.type)):[];if(pim.length){e.preventDefault();addImages(pim);return}const t=e.clipboardData&&e.clipboardData.getData('text');if(t&&t.length>1500){e.preventDefault();addRecs([{name:'pasted-data-'+(cur.files.length+1)+'.txt',text:t}])}});
const AMN=$('amenu');
function amClose(){if(AMN.hidden)return;AMN.hidden=true;$('attach').setAttribute('aria-expanded','false')}
function amOpen(){cmClose();const r=$('attach').getBoundingClientRect();AMN.hidden=false;AMN.style.left=Math.max(10,Math.min(r.left-4,innerWidth-AMN.offsetWidth-10))+'px';AMN.style.bottom=(innerHeight-r.top+10)+'px';$('attach').setAttribute('aria-expanded','true');const f=AMN.querySelector('.ami');if(f&&matchMedia('(pointer:fine)').matches)f.focus()}
$('attach').onclick=e=>{e.stopPropagation();AMN.hidden?amOpen():amClose()};
document.addEventListener('click',e=>{if(!AMN.hidden&&!e.target.closest('#amenu'))amClose()});
document.addEventListener('keydown',e=>{if(e.key==='Escape')amClose()});addEventListener('resize',amClose);
AMN.addEventListener('click',e=>{const b=e.target.closest('[data-am]');if(!b)return;const k=b.dataset.am;amClose();
  if(k==='cam')$('fcam').click();else if(k==='pho')$('fpho').click();else if(k==='file')$('file').click();else if(k==='zip')$('fzip').click();else openX(k)});
for(const id of ['file','fcam','fpho','fzip'])$(id).onchange=async e=>{await addFiles(e.target.files);e.target.value=''};
const cc=document.querySelector('.chatcol'),cmp=document.querySelector('.composer');let dzn=0;
cc.addEventListener('dragenter',e=>{e.preventDefault();dzn++;cmp.classList.add('dz')});cc.addEventListener('dragleave',()=>{if(--dzn<=0){dzn=0;cmp.classList.remove('dz')}});
cc.addEventListener('dragover',e=>e.preventDefault());
cc.addEventListener('drop',async e=>{e.preventDefault();dzn=0;cmp.classList.remove('dz');const dt=e.dataTransfer;if(!dt)return;
  if(dt.files&&dt.files.length){addFiles(dt.files);return}
  const u=(dt.getData('text/uri-list')||'').split('\n')[0].trim();   // an image dragged from another web page
  if(/^https?:/i.test(u)){try{const r=await fetch(u),b=await r.blob();if(/^image\//.test(b.type)){addImages([b]);return}}catch(x){}toast('That site blocks copying its image. Save it first, then drop the file.')}});
$('scrim').onclick=()=>document.body.classList.remove('showside');document.addEventListener('keydown',e=>{if(e.key==='Escape'&&!document.querySelector('dialog[open]'))document.body.classList.remove('showside','showout')});$('prev').addEventListener('load',()=>{const f=$('prev');f.classList.remove('fin');void f.offsetWidth;f.classList.add('fin')});
/* collapsed sidebar: chats show as C1, C2, ... and hovering/focusing/tapping one pops its title over the page */
(function(){const pop=document.createElement('div');pop.className='cpop';pop.setAttribute('role','tooltip');document.body.appendChild(pop);let hide=0,held=null;
function ttl(el){const c=convs.find(x=>String(x.id)===el.dataset.c);return c?c.title:(el.getAttribute('title')||el.dataset.t||'')}
function show(el){if(!(document.body.classList.contains('sidecol')&&innerWidth>900)||innerWidth<=900)return;clearTimeout(hide);
  if(el.hasAttribute('title')){el.dataset.t=el.getAttribute('title');el.removeAttribute('title')}
  held=el;pop.textContent=el.dataset.t||ttl(el);const r=el.getBoundingClientRect();pop.style.left=(r.right+10)+'px';pop.style.top='0px';
  const h=pop.offsetHeight;pop.style.top=Math.max(8,Math.min(innerHeight-h-8,r.top+r.height/2-h/2))+'px';pop.classList.add('show')}
function off(){pop.classList.remove('show');if(held&&held.dataset.t&&!held.hasAttribute('title'))held.setAttribute('title',held.dataset.t);held=null}
const cl=$('cl');
cl.addEventListener('pointerover',e=>{const el=e.target.closest('.ci');if(el)show(el)});
cl.addEventListener('pointerout',e=>{if(e.target.closest('.ci'))off()});
cl.addEventListener('focusin',e=>{const el=e.target.closest('.ci');if(el)show(el)});
cl.addEventListener('focusout',off);
cl.addEventListener('pointerdown',e=>{if(e.pointerType==='touch'){const el=e.target.closest('.ci');if(el){show(el);clearTimeout(hide);hide=setTimeout(off,1600)}}});
cl.addEventListener('scroll',off,{passive:true});
})();
function sideToggle(){if(innerWidth>900){const c=document.body.classList.toggle('sidecol');try{localStorage.setItem('ai_side',c?'0':'1')}catch(e){}sideState()}else document.body.classList.toggle('showside')}
function sideState(){const c=document.body.classList.contains('sidecol');$('menu').setAttribute('aria-expanded',String(!c));$('menu').title=c?'Expand sidebar':'Collapse sidebar';drawSide()}
try{if(localStorage.getItem('ai_side')==='0')document.body.classList.add('sidecol')}catch(e){}sideState();addEventListener('resize',()=>drawSide());
$('menu').onclick=sideToggle;$('vtog').onclick=()=>document.body.classList.toggle('showout');
$('setb').onclick=()=>openDlg('config');$('tbtn').onclick=()=>$('tdlg').showModal();$('tclose').onclick=()=>$('tdlg').close();$('tdone').onclick=()=>$('tdlg').close();$('tdlg').addEventListener('click',e=>{if(e.target===$('tdlg'))$('tdlg').close()});$('dclose').onclick=()=>$('dlg').close();$('pvclose').onclick=()=>$('pvdlg').close();$('pvdlg').addEventListener('click',e=>{if(e.target===$('pvdlg'))$('pvdlg').close()});$('pvdlg').addEventListener('close',()=>{const v=$('pvdlg').querySelector('video');if(v)v.pause()});$('dlg').addEventListener('click',e=>{if(e.target===$('dlg'))$('dlg').close()});
drawCats();loadConvs();let sid=null;try{sid=localStorage.getItem('ai_cur')}catch(e){}openConv(sid===null?(convs[0]||mk()):(convs.find(c=>c.id===sid)||mk()));
qLoad();drawQueue();setTimeout(runNext,1200);   // queued messages survive a refresh; if no build is resuming they start now
$('mode').textContent=DEMO?'Demo mode · simulated agents':'Live mode · PHP + MySQL';drawAcct();drawKeys();drawGuide();loadHist();sbar();
sbar();
