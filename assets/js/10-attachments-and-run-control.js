async function addFiles(list){list=[...list];const im=list.filter(f=>/^image\//.test(f.type));if(im.length){await addImages(im);list=list.filter(f=>!/^image\//.test(f.type))}const recs=[];for(const f of list){
  try{
    let head=new Uint8Array(await f.slice(0,4).arrayBuffer());
    if(/\.zip$/i.test(f.name)||(head[0]===0x50&&head[1]===0x4b&&head[2]===3&&head[3]===4)){try{const z=await readZip(f);recs.push(...z);toast(f.name+': unpacked '+(z.length-1)+' text file'+(z.length===2?'':'s'));continue}catch(x){}}
    let t=await f.text();
    if(/\u0000/.test(t.slice(0,3000)))t='[Binary file: '+f.name+', '+f.size+' bytes'+(f.type?', '+f.type:'')+'. Its contents cannot be read as text, only its name and size are shared with the AI.]';
    recs.push({name:f.name,text:t})}catch(e){toast(f.name+': could not be read')}}addRecs(recs)}
function addRecs(recs){for(const r of recs){
  cur.files=cur.files.filter(x=>x.name!==r.name).concat({name:r.name,text:r.text});if(!pend.includes(r.name))pend.push(r.name)}touch();drawFiles()}
function fileData(){let b=400000,o='';for(const f of cur.files){if(b<=0)break;const s=f.text.slice(0,b);b-=s.length;o+=`### ${f.name}\n${s}${s.length<f.text.length?'\n[truncated]':''}\n\n`}return o}
function analystCtx(){let c='Category chosen by the user: '+cat+'\n'+(ACTIMG.length?'Images attached to this message: '+ACTIMG.length+'\n':'')+'Existing page: '+(lastHtml?'yes':'no')+'\nTarget stack: '+STK($('stack').value).label+'\nLanguage: '+$('lang').selectedOptions[0].text+'\nRun on: '+SRV($('srv').value).label+' ('+envMode+')\nStyling: '+(TG.styles&&TG.styles[$('css').value]?TG.styles[$('css').value].label:'Auto')+'\n'+(typeof coText==='function'&&coText(cat)?'Build options: '+coText(cat)+'\n':'')+(typeof advSummary==='function'&&advSummary()?'Advanced build settings: '+advSummary()+'\n':'');
  if(cur.files.length){c+='Attached files:\n';let b=28000;cur.files.forEach(f=>{const per=Math.min(8000,Math.max(2000,Math.floor(b/Math.max(1,cur.files.length))));const s=f.text.slice(0,Math.min(per,b));b-=s.length;c+=`- ${f.name} (${f.text.length} chars${s.length<f.text.length?', showing first '+s.length:''}):\n${s}\n\n`})}
  const rec=cur.msgs.slice(-7,-1).map(m=>(m.r==='u'?'User: ':'Assistant: ')+String(m.t||(m.an&&m.an.summary)||'built a page').slice(0,200));
  return rec.length?c+'\nRecent conversation:\n'+rec.join('\n'):c}
/* sending */
const stoppedMsg=(el,an)=>{const t='Stopped. Nothing more was run for this message.';el.innerHTML=anHtml(an)+'<div class="tx">'+esc(t)+'</div>';pushMsg(cur,{r:'a',k:'text',t,an});touch();scrollEnd()};
async function gate(){if(stopped)throw new Error('STOP');if(paused){toast('Paused: tap play to continue');await new Promise(r=>{resumeFn=r});resumeFn=null}if(stopped)throw new Error('STOP')}
function pzUI(){const b=$('pause');b.classList.toggle('on',paused);b.innerHTML='<i class="bi bi-'+(paused?'play-fill':'pause-fill')+'"></i>';b.title=paused?'Resume':'Pause after the current step';b.setAttribute('aria-label',paused?'Resume':'Pause')}
/* files attached to the message being written (pictures are in pimg, files and zips are named in pend) */
function pendCount(){return cur&&cur.files?cur.files.filter(f=>pend.includes(f.name)).length:0}
function attText(){const f=pendCount(),z=pend.some(n=>/\.zip(?: \(file list\)|\/)/i.test(n)),im=pimg.length;
 if(f&&im)return 'Use the attached files and image'+(im>1?'s':'')+'.';
 if(f)return z?'Use the attached project.':'Use the attached file'+(f>1?'s':'')+'.';
 return 'Use the attached image'+(im>1?'s':'')+'.'}
function syncBtn(){const b=$('run'),has=!!$('prompt').value.trim()||pimg.length>0||pendCount()>0;
  if(busy&&!has){b.classList.add('stop');b.innerHTML='<i class="bi bi-stop-fill"></i><span>Stop</span>';b.title=STREAM?'Stop generating':'Stop';b.setAttribute('aria-label',STREAM?'Stop generating':'Stop')}
  else{b.classList.remove('stop');b.innerHTML='<i class="bi bi-send-fill"></i><span>'+(busy?'Queue':'Send')+'</span>';b.title=busy?'Queue this message':'Send';b.setAttribute('aria-label',busy?'Queue message':'Send')}}
function stopRun(){if(!busy)return;stopped=true;paused=false;pzUI();if(resumeFn)resumeFn();
  if(STREAM){stopStream();return}   // the reply is being written on the server: stop it THERE first, then close the local reader
  if(ctl)ctl.abort()}
function togglePause(){if(!busy)return;paused=!paused;pzUI();if(!paused&&resumeFn)resumeFn();toast(paused?'Will pause after the current step finishes':'Resumed')}
function qSave(){const m=(img)=>queue.map(q=>({t:q.t,f:q.f||[],i:img?(q.i||[]):[],cv:q.cv&&q.cv.id}));try{localStorage.setItem('tri_queue',JSON.stringify(m(true)))}catch(e){try{localStorage.setItem('tri_queue',JSON.stringify(m(false)))}catch(x){}}}
function qLoad(){try{const a=JSON.parse(localStorage.getItem('tri_queue')||'[]');if(Array.isArray(a))queue=a.filter(q=>q&&typeof q.t==='string').map(q=>({t:q.t,f:Array.isArray(q.f)?q.f:[],i:Array.isArray(q.i)?q.i:[],cv:convs.find(c=>c.id===q.cv)||null}))}catch(e){queue=[]}}
function runNext(){if(busy||leaving||!queue.length)return;const n=queue.shift();drawQueue();if(n.cv&&n.cv!==cur&&convs.includes(n.cv))openConv(n.cv);pend=(n.f||[]).slice();pimg=(n.i||[]).slice();drawFiles();setTimeout(()=>guard(()=>handle(n.t)),0)}
function drawQueue(){qSave();qView()}
/* each chat shows only ITS OWN queued messages (the list keeps the real index for edit and remove) */
function qView(){const q0=$('qlist');if(!q0)return;const v=queue.map((q,i)=>[q,i]).filter(([q])=>!q.cv||q.cv===cur);
  q0.innerHTML=v.map(([q,i],n)=>{const nf=((q.f||[]).length)+((q.i||[]).length),first=n===0;
    return `<div class="qi${first?' nx':''}"><span class="qn" aria-hidden="true">${first?'<i class="bi bi-arrow-return-right"></i>':n+1}</span><div class="qb"><small class="ql">${first?'Next request':'Next in line · #'+(n+1)}</small><span class="qt">${esc(q.t)}</span></div>${nf?'<span class="qf" title="Attached files"><i class="bi bi-paperclip"></i>'+nf+'</span>':''}<button type="button" data-qe="${i}" aria-label="Edit queued message" title="Edit"><i class="bi bi-pencil"></i></button><button type="button" data-qx="${i}" aria-label="Remove queued message" title="Remove"><i class="bi bi-x-lg"></i></button></div>`}).join('')}
async function guard(fn){if(busy)return;busy=true;stopped=false;paused=false;ctl=new AbortController();$('pause').hidden=false;pzUI();syncBtn();
  try{await fn()}catch(e){
    if(stopped||(e&&(e.name==='AbortError'||e.message==='STOP'))){const t='Stopped.';bub('a','<div class="tx">'+t+'</div>');pushMsg(cur,{r:'a',k:'text',t});touch()}
    else{const raw=String(e&&e.message||e||''),t=friendlyErr(raw)||('Something went wrong. '+(raw?raw.slice(0,160):'Please try again.'));const d=bub('a','<div class="tx" title="'+esc(raw.slice(0,300))+'">'+esc(t)+'</div>');pushMsg(cur,{r:'a',k:'text',t});touch()}}
  busy=false;ctl=null;stopped=false;paused=false;resumeFn=null;$('pause').hidden=true;syncBtn();
  runNext()}
function send(){let t=$('prompt').value.trim();if(!t&&!pimg.length&&!pendCount())return;if(matchMedia('(pointer:coarse)').matches)$('prompt').blur();if(!t)t=attText();
  if(busy){queue.push({t,f:pend.slice(),i:pimg.slice(),cv:cur});pend=[];pimg=[];drawFiles();$('prompt').value='';grow();syncBtn();drawQueue();toast('Queued: it runs right after the current reply');return}
  $('prompt').value='';grow();syncBtn();guard(()=>handle(t))}
function startEdit(d){const m=d&&d._m;if(!m)return;if(busy){toast('Stop the current reply first');return}
  d.classList.add('editing');d.innerHTML='<textarea class="eta" rows="3" aria-label="Edit message"></textarea><div class="eb"><button type="button" class="mini ec">Cancel</button><button type="button" class="mini es">Save and resend</button></div>';
  const ta=d.querySelector('textarea');ta.value=m.t;ta.focus();ta.setSelectionRange(ta.value.length,ta.value.length)}
function editResend(d){const m=d._m,text=d.querySelector('textarea').value.trim();if(!text||busy)return;
  const i=cur.msgs.indexOf(m);if(i<0)return;const f=(m.f||[]).slice(),im=(m.i||[]).slice();
  cur.msgs=cur.msgs.slice(0,i);if(i===0)cur.title=text.slice(0,44);touch();openConv(cur);pend=f;pimg=im;guard(()=>handle(text))}
const KW=[['logo',/\blogo\b/],['banner',/\bbanner\b|\bheader graphic\b/],['video',/\bvideo\b|\banimation\b/],['image',/\b(image|picture|photo|illustration|poster)\b/]];
/* every kind of deliverable named in the text, in the order it was written */
function kindsIn(t){const l=t.toLowerCase();return KW.map(([k,re])=>[k,l.search(re)]).filter(x=>x[1]>=0).sort((a,b)=>a[1]-b[1]).map(x=>x[0])}
function taskList(text,ks,by){return ks.map(k=>({intent:k,summary:'Create the '+k+' from your request',brief:text+'\n\nCreate ONLY the '+k+' part of this request.',reply:'',by}))}
const fb=(text,why)=>{
  const w=String(why||''),t=text.trim(),l=t.toLowerCase(),words=t.split(/\s+/).filter(Boolean).length;
  const tip=friendlyErr(w,'analyst')||'';
  const ks=kindsIn(t),base={brief:t,reply:'',fallback:true,by:tip||w.slice(0,120)};
  if(ks.length>1)return{...base,intent:ks[0],summary:'Analyzer unavailable — doing each part of your request: '+ks.join(' + '),tasks:taskList(t,ks,(tip||w).slice(0,90))};
  if(ks.length)return{...base,intent:ks[0],summary:'Analyzer unavailable — using the '+ks[0]+' request as written'};
  // Config / chat about AI Lab itself → treat as question, not a website refine
  const aboutLab=/\b(grok|gemini|claude|openai|chatgpt|api key|api keys|model|models|routing|failover|settings|config\.php|provider|analyzer|readme|how (do|does|to)|what (is|are)|explain|read (this|the) file)\b/.test(l);
  if(aboutLab)return{...base,intent:'question',summary:'Analyzer unavailable — answering from your message',reply:tip||('I could not fully analyze that, but it looks like a question about settings or files. Open Settings → API keys / Routing to change models, or rephrase your question.')};
  const build=/\b(website|web ?site|landing page|page|app|dashboard|form|login|shop|store|portfolio|blog|navbar|build|create|make|design)\b/.test(l)&&words>=4;
  const changePage=/\b(change|update|fix|refine|edit|modify)\b/.test(l)&&/\b(page|site|website|layout|section|colour|color|button|header|footer|style)\b/.test(l)&&words>=4;
  if(lastHtml&&changePage)return{...base,intent:'refine',summary:'Analyzer unavailable — applying your change directly'};
  if(build)return{...base,intent:'build',summary:'Analyzer unavailable — building your request directly'};
  const help=tip||'The Analyzer AI did not answer.';
  return{...base,intent:'question',summary:'Could not read your message',
    reply:help+' I tried every AI that is switched on and none could answer, so nothing was built. Open Settings → API keys, check one AI (Gemini and Groq both have free keys), press Test connection, then send your message again.'};
};
async function handle(text){const imgs=pimg.slice();pimg=[];ACTIMG=imgs;api.w=0;drawFiles();try{await handle0(text,imgs)}finally{ACTIMG=[]}}
async function handle0(text,imgs){
  runClear();
  if(!cur.msgs.length)$('msgs').innerHTML='';
  const um={r:'u',t:text,f:pend.slice(),i:imgs,inm:imgs.map((u,k)=>imgName(u,k))};pend=[];drawFiles();pushMsg(cur,um);if(cur.title==='New chat')cur.title=text.slice(0,44);
  $('msgs').appendChild(drawMsg(um));touch();scrollEnd();
  const ro=opts(),ael=bub('a','<div class="an"><span class="sp"></span><span>Analyzing your request…</span></div>');let an;
  if(cat==='auto'||cat==='chat'||cat==='website'){learnName(text);if(cat==='chat'||GREET.test(text.trim())||(cat==='auto'&&quickChat(text,imgs))||(cat==='website'&&SMALLTALK.test(text.trim())&&!imgs.length)){await runChat(ael,text,ro);return}}   /* a greeting or thanks is answered as chat in every category, never sent to the analyzer */
  if(CREATIVE.includes(cat)){const ks=kindsIn(text);if(ks.length>1&&ks.includes(cat)){await runTasks(ael,{intent:ks[0],summary:'',tasks:taskList(text,ks,'Category: '+cat)},text);return}
    if(cat==='support'){const h=supportHist(),r=await supportIntake(text,h,ro);if(stopped)return stoppedMsg(ael,null);
      const a0={intent:'support',summary:text.slice(0,160),brief:r.brief||h||text,reply:'',by:'Category: support'};
      if(!r.ready){pushMsg(cur,{r:'a',k:'text',t:r.reply,an:a0});touch();await showText(ael,a0,r.reply);return}
      ael.innerHTML=anHtml(a0)+'<div class="st"></div>';await runCreative(ael,a0,a0.brief);return}
    an={intent:cat,summary:text.slice(0,160),brief:text,reply:'',by:'Category: '+cat};ael.innerHTML=anHtml(an)+'<div class="st"></div>';await runCreative(ael,an,text);return}
  const aby=s=>(s.failover_used&&s.requested!==s.used?(NAMES[s.requested]||s.requested)+' unavailable \u2192 ':'')+(NAMES[s.used]||s.used)+' \u00b7 '+s.ms+' ms';
  if(!liveAIs().length)an=fb(text,'No AI is active');else try{const lv=liveAIs(),pv=ro.analyst&&lv.includes(ro.analyst)?ro.analyst:lv[0],s=await api('step',{agent:'analyst',provider:pv,n:0,prompt:text,ctx:analystCtx(),...ro}),j=s.status==='ok'?parseJSON(s.output):null;
    if(j&&ALLINT.includes(j.intent)&&cat==='website'&&j.intent!=='build'&&j.intent!=='refine'&&j.intent!=='question')j.intent='question';   /* Website category: a weaker analyzer sometimes answers other/image/logo for small talk. Only build, refine or question make sense here, and the writer would save the reply as a .txt file */
    if(j&&ALLINT.includes(j.intent))an={intent:j.intent==='refine'&&!lastHtml?'build':j.intent,summary:String(j.summary||text).slice(0,160),brief:String(j.brief||text),reply:String(j.reply||''),by:aby(s)};
    else if(s.status==='ok'&&s.output){/* the AI answered in plain words instead of JSON: use its words as the reply */const g=fb(text,'');an=g.intent==='question'?{intent:'question',summary:text.slice(0,160),brief:text,reply:String(s.output).trim(),by:aby(s)}:{...g,by:aby(s)}}
    else an=fb(text,s.error);
    if(j&&Array.isArray(j.tasks)){const by=aby(s),tl=j.tasks.filter(x=>x&&ALLINT.includes(x.intent)&&x.intent!=='question').slice(0,4).map(x=>({intent:x.intent==='refine'&&!lastHtml?'build':x.intent,summary:String(x.summary||x.brief||text).slice(0,160),brief:String(x.brief||text),reply:'',by}));if(tl.length>1)an.tasks=tl}
    if(!an.tasks&&!an.fallback){const ks=kindsIn(text);if(ks.length>1&&CREATIVE.includes(an.intent)&&ks.includes(an.intent))an.tasks=taskList(text,ks,an.by)}}
  catch(e){an=fb(text,e.message)}
  if(stopped)return stoppedMsg(ael,null);
  if(an.intent==='question'&&!String(an.reply||'').trim()&&!an.fallback&&!cur.files.some(f=>f.text&&f.text.length>4000)){await runChat(ael,text,ro);return}   /* the analyzer called it a question but wrote no answer: let the chat AI answer instead of showing its one-line summary */
  if(an.intent==='question'){
    // Large attached files: run a deeper review pass with more of the file content (writer agent)
    const big=cur.files.some(f=>f.text&&f.text.length>4000);
    if(big&&ro.creative){ael.innerHTML='<div class="an"><span class="sp"></span><span>Reading your files…</span></div>';
      try{const data=fileData(),s=await api('step',{n:1,agent:'writer',kind:'other',provider:ro.creative,prompt:text+(an.reply?'\n\nFirst-pass notes from the Analyzer:\n'+an.reply:''),data,ctx:'The user attached file(s) and asked for analysis or review. Use the attached data. Be specific: quote relevant lines, name risky rules or patterns, and give concrete findings. If the file is truncated, say so.',...ro});
        if(stopped)return stoppedMsg(ael,an);
        const t=(s.status==='ok'&&s.output)?String(s.output).trim():(an.reply||an.summary);
        pushMsg(cur,{r:'a',k:'text',t,an:{...an,by:(an.by?an.by+' → ':'')+(NAMES[s.used]||ro.creative)+' · '+(s.ms||0)+' ms'}});touch();await showText(ael,cur.msgs[cur.msgs.length-1].an,t);return}
      catch(e){/* fall through to analyzer-only reply */}}
    const t=an.reply||an.summary;pushMsg(cur,{r:'a',k:'text',t,an});touch();await showText(ael,an,t);return}
  if(an.tasks&&an.tasks.length>1){await runTasks(ael,an,text);return}
  ael.innerHTML=anHtml(an)+'<div class="st"></div>';
  if(CREATIVE.includes(an.intent)){await runCreative(ael,an,text);return}
  await runPipeline(ael,an,text,an.intent==='refine')}
/* One message that asks for several things (for example a logo AND a banner): run each one in turn, each in its own reply. */
async function runTasks(ael,an,text){const list=an.tasks,n=list.length;
  for(let i=0;i<n;i++){if(stopped)break;const t={...list[i],summary:'('+(i+1)+'/'+n+') '+list[i].summary},el=i?bub('a',''):ael;
    el.innerHTML=anHtml(t)+'<div class="st"></div>';
    if(CREATIVE.includes(t.intent))await runCreative(el,t,t.brief||text);else await runPipeline(el,t,t.brief||text,t.intent==='refine')}}
function rebuild(run){guard(async()=>{const um={r:'u',t:'Rebuild: '+run.prompt.slice(0,80)};pushMsg(cur,um);$('msgs').appendChild(drawMsg(um));
  const an={intent:'build',summary:'Rebuilding from the saved brief',brief:run.brief||run.prompt},el=bub('a',anHtml(an)+'<div class="st"></div>');touch();await runPipeline(el,an,run.prompt,false)})}
async function runPipeline(el,an,text,refine,rs){
  {const pt=plugText();if(pt&&an&&typeof an.brief==='string'&&!an.brief.includes('Also include these plugins'))an={...an,brief:an.brief+pt}}
  const mode=$('fe').value,ro=opts(),feOn=pcOn('frontend'),fes=!feOn?[]:mode==='both'?capable('fe').slice(0,refine?1:2):(mode?[mode]:[]),data=fileData();lastReq={prompt:text,...ro};
  if(!rs&&refine&&!feOn)throw new Error('The Frontend Agent is turned off, so the page cannot be changed. Turn it on in Settings > Routing > Pipeline agents.');
  const fixed=rs?rs.fixed:[...(pcOn('ux')&&!refine?[['ux',ro.ux]]:[]),...fes.map(p=>['frontend',p]),...(pcOn('backend')?[['backend',ro.backend]]:[]),...(pcOn('security')?[['security',ro.security]]:[]),...(pcOn('qa')?[['qa',ro.qa]]:[])],lack=rs?null:((fes.length||!feOn)?fixed.find(([a,p])=>!p):['frontend']);
  if(!fixed.length)throw new Error('Every pipeline agent is turned off. Turn one on in Settings > Routing > Pipeline agents.');
  if(lack)throw new Error('No AI is assigned to the '+ROLE[lack[0]]+'. Open Settings > Routing > AI models and turn one on for it.');
  const conv=cur,here=()=>cur===conv,st=el.querySelector('.st'),done=rs?rs.done.slice():[];RUN={conv,el};
  if(rs){lastHtml=refine?(rs.lh||''):'';const f=[...done].reverse().find(x=>x&&x.agent==='frontend'&&(x.html||x.output));if(f){const h=f.html||exH(f.output);if(h){lastHtml=h;setPreview(h);$('pv').classList.add('has')}}}
  const cl={run_id:null,status:'running',failover_used:false,steps:[]};last=cl;sel=0;$('pkgcard').hidden=true;$('insp').textContent='Running…';
  const paint=c=>{st.innerHTML=stepsHtml(fixed,done,c,st);if(here()){drawPipe(fixed.map(([a,p],i)=>done[i]||{a,p,live:i===c}),true);scrollEnd()}};
  try{
    const rid=rs?rs.rid:(await api('begin',{prompt:text,...ro})).run_id;let fe=rs?rs.fe||'':'',be=rs?rs.be||'':'',ux=((done.find(x=>x&&x.agent==='ux')||{}).output)||'',fi=done.filter(x=>x&&x.agent==='frontend').length;
    const ck=()=>runSave({cid:conv.id,text,an,refine,rid,fixed,done:done.filter(Boolean),fe,be,lh:refine?(rs?rs.lh:lastHtml)||'':''});ck();
    for(let i=rs?done.length:0;i<fixed.length;i++){await gate();st.dataset.t=Date.now();paint(i);const [a,p]=fixed[i];let variant='draft',ctx='',ctx2='';
      if(a==='frontend'){ctx2=ux;if(refine){variant='refine';ctx=lastHtml;ctx2=''}else if(fi>0){variant='improve';ctx=fe}fi++}else if(a==='backend'){ctx=fe;ctx2=ux}else if(a==='security'||a==='qa'){ctx=fe;ctx2=be}
      const s=await api('step',{run_id:rid,n:i+1,agent:a,provider:p,variant,prompt:an.brief,data,ctx,ctx2,...ro});
      done[i]=s;if(here()){last=cl;cl.steps=done.filter(Boolean)}
      if(a==='frontend'){fe=s.output||'';if(s.html){if(here()){lastHtml=s.html;setPreview(s.html);$('pv').classList.add('has')}(done.log=done.log||[]).push({t:'Updated the live preview',after:i,st:'ok',n:Math.max(1,Math.round(s.html.length/1024))+' KB of HTML shown in the preview'})}}else if(a==='backend')be=s.output||'';else if(a==='ux')ux=s.output||'';
      ck();if(here()){drawInsp();pzImpl()}}
    const fo=done.some(x=>x.failover_used),stt=done.some(x=>x.status==='error')?'error':'ok';
    await api('finish',{run_id:rid,status:stt,failover_used:fo});
    const run={prompt:text,brief:an.brief,stack:ro.stack,run_id:rid,status:stt,failover_used:fo,steps:done.filter(Boolean)};runClear();RUN=null;
    paint(-1);addReply(el,run);el._ts=pushMsg(conv,{r:'a',k:'run',an,run}).ts;touchC(conv);
    if(here()){last=run;drawPipe(done);drawTl();sbar();drawInsp();pzImpl();pi=0;drawPkg();if(innerWidth<=900)toast('Preview ready: tap the preview button')}else toast('Your build is ready in \u201c'+conv.title+'\u201d')
  }catch(e){RUN=null;if(stopped){runClear();const t='Stopped. Nothing more was run for this message.';el.innerHTML=anHtml(an)+'<div class="tx">'+esc(t)+'</div>';pushMsg(conv,{r:'a',k:'text',t,an});touchC(conv);return}
    if(leaving||(/failed to fetch|networkerror|load failed|network request failed|aborted/i.test(String(e&&e.message||e))&&(await new Promise(r=>setTimeout(r,300)),leaving)))return;   // refresh in progress: keep the checkpoint, resume on load
    runClear();const raw=String(e&&e.message||e||''),t=friendlyErr(raw)||('Something went wrong. '+(raw?raw.slice(0,160):'Please try again.'));el.innerHTML=anHtml(an)+'<div class="tx" title="'+esc(raw.slice(0,300))+'">'+esc(t)+'</div>';pushMsg(conv,{r:'a',k:'text',t,an});touchC(conv)}}
function grow(){const p=$('prompt');p.style.height='auto';p.style.height=Math.min(p.scrollHeight,160)+'px'}
