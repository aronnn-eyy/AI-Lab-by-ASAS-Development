/* ---- Access backup ---- */
const AB_NAMES={pipeline_runs:'Runs',agent_trace_logs:'Agent steps',usage_log:'Usage log'};
async function abStatus(){const T=$('abtiles'),N=$('abnote');
  try{const j=await api('access_status');
    T.innerHTML=Object.keys(AB_NAMES).map(k=>`<div class="ustile"><small>${AB_NAMES[k]}</small><b>${fmtN(j.counts[k]||0)}</b><span>rows</span></div>`).join('');
    $('abdb').disabled=!j.com;$('abkit').disabled=!j.zip;
    N.textContent=(j.db?'':'MySQL is not running: only the usage log can be backed up right now. ')+(j.com?'Direct .accdb is available on this server.':'Direct .accdb is not available on this server ('+j.os+'): use the Access kit.')+(j.zip?'':' The kit needs extension=zip in php.ini.')}
  catch(e){N.textContent='Could not read the backup status: '+e.message}}
async function abGet(mode){if(DEMO)return toast('Demo: the PHP server creates the backup');const b=$(mode==='accdb'?'abdb':'abkit');b.disabled=true;
  try{const r=await fetch('?api=access_backup',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF':CSRF},body:JSON.stringify({mode})});
    if(!r.ok){let m='Backup failed';try{m=(await r.json()).error||m}catch(e){}throw new Error(m)}
    const nm=(/filename="([^"]+)"/.exec(r.headers.get('Content-Disposition')||'')||[])[1]||('ai-lab-access-'+mode);
    const u=URL.createObjectURL(await r.blob()),a=document.createElement('a');a.href=u;a.download=nm;a.click();setTimeout(()=>URL.revokeObjectURL(u),2000);toast('Backup downloaded')}
  catch(e){toast(e.message)}
  abStatus()}
$('abdb').onclick=()=>abGet('accdb');$('abkit').onclick=()=>abGet('kit');
$('shome').addEventListener('click',e=>{const b=e.target.closest('[data-go]');if(!b)return;const g=b.dataset.go;dtab(g)});
$('dback').onclick=()=>{const d=$('dlg');if(d.dataset.mode==='config'&&innerWidth<=700&&d.dataset.view==='page'){d.dataset.view='home';setDT();d.scrollTo({top:0})}else $('dclose').click()};
$('dtabs').addEventListener('click',e=>{const b=e.target.closest('.dt');if(b&&b.dataset.t!==DTAB)dtab(b.dataset.t)});
let usFT=null;
$('usflt').addEventListener('click',e=>{const b=e.target.closest('[data-f]');if(!b||b.dataset.f===USF)return;USF=b.dataset.f;
  document.querySelectorAll('#usflt button').forEach(x=>x.classList.toggle('on',x===b));moveThumb($('usflt'),b,false);
  const L=$('uslist');clearTimeout(usFT);L.classList.add('out');L.classList.remove('anim');
  usFT=setTimeout(()=>{drawUsage(true);L.classList.remove('out');[...L.children].forEach((c,i)=>c.style.setProperty('--i',i));void L.offsetWidth;L.classList.add('anim');setTimeout(()=>L.classList.remove('anim'),700)},140)});
window.addEventListener('resize',()=>placeThumbs(true));
$('dlg').addEventListener('transitionend',e=>{if(e.target===$('dlg')&&$('dlg').open)placeThumbs(true)});
dtab(DTAB);

function plan(mode){const s=[];if(mode!=='gemini')s.push(['frontend','openai']);if(mode!=='openai')s.push(['frontend','gemini']);s.push(['backend','claude'],['security','claude']);return s}
function drawPipe(steps,running){
  $('pipe').innerHTML=steps.map((s,i)=>{
    const done=!running||s.output!==undefined;const used=s.used||s.p;
    const b=!s.output&&s.output!==''?'<span class="badge">waiting</span>':s.status==='error'?'<span class="badge err">error</span>':s.failover_used?'<span class="badge fo">Failover <i class="bi bi-arrow-right"></i> '+(NAMES[s.used]||s.used)+'</span>':'<span class="badge ok">OK</span>';
    return `<button class="step a-${s.agent||s.a} ${i===sel?'sel':''} ${running&&s.output===undefined&&s.live?'run':''}" data-i="${i}"><span class="num">${IC[s.agent||s.a]}</span><span><b>${ROLE[s.agent||s.a]}</b><small>${aiIc(s.requested||s.p)}${NAMES[s.requested||s.p]}${s.model&&!s.failover_used?' · '+esc(mLabel(s.requested||s.p,s.model)):''}${s.failover_used?' <i class="bi bi-x-lg"></i> <i class="bi bi-arrow-right"></i> '+aiIc(s.used)+NAMES[s.used]:''}${s.ms?' · '+s.ms+' ms':''}${(s.actions||[]).length?' · '+s.actions.map(a=>a.action==='update_preview'?'preview action':'file action').join(', '):''}</small></span>${b}</button>`}).join('');
  document.querySelectorAll('.step').forEach(el=>el.onclick=()=>{sel=+el.dataset.i;if(last){drawPipe(last.steps);drawInsp()}});
}
let lastReq={};
function handoff(){
  if(!last)return'Run the pipeline first.';
  const by=a=>last.steps.filter(s=>s.agent===a),txt=a=>(by(a).slice(-1)[0]||{}).output||'(none)';
  const used=last.steps.map(s=>`${ROLE[s.agent]}: ${NAMES[s.used]}${s.failover_used?' (failover from '+NAMES[s.requested]+')':''}`).join('; ');
  const fe=by('frontend').slice(-1)[0];
  return `# AI Lab by ASAS Development handoff\n\n- Feature prompt: ${lastReq.prompt}\n- Target stack: ${STK(lastReq.stack).label}\n- Run on: ${SRV(lastReq.server).label} (${SRV(lastReq.server).mode==='online'?'online':'localhost'})\n- Models used: ${used}\n- Failover used: ${last.failover_used?'yes':'no'}\n\n${by('ux').length?'## UI/UX spec\n'+txt('ux')+'\n\n':''}## Security findings\n${typeof pzSecMd==='function'?pzSecMd():txt('security')}\n\n## Backend plan\n${txt('backend')}${by('qa').length?'\n\n## QA plan\n'+txt('qa'):''}\n\n## Frontend\nGenerated HTML: ${fe&&fe.html?fe.html.length+' characters (see the live preview step output)':'none'}\n\n## Next steps for the receiving agent\nExtend the code above without losing context. Fix every security finding first.`}
function drawInsp(){if(!last)return;const s=last.steps[sel];if(!s)return;
  $('insp').textContent=tab==='hand'?handoff():tab==='out'?(s.output||'(empty)')+(s.error?'\n\n— '+s.error:''):JSON.stringify({run_id:last.run_id,status:last.status,failover_used:last.failover_used,step:{...s,output:(s.output||'').slice(0,160)+'…',html:undefined}},null,2)}
$('copy').onclick=async()=>{const t=handoff();try{await navigator.clipboard.writeText(t);toast('Handoff copied')}catch(e){tab='hand';drawInsp();$('copy').textContent='Select text above'}setTimeout(()=>$('copy').textContent='Copy handoff',1800)};
function drawTl(){const t=last.steps.reduce((a,s)=>a+s.ms,0);$('tl').innerHTML='<div class="tl">'+last.steps.map(s=>`<i class="${s.failover_used?'fo':''}" style="flex:${Math.max(s.ms,1)}" title="${ROLE[s.agent]} · ${NAMES[s.used]} · ${s.ms} ms"></i>`).join('')+`</div><p class="note">Total ${t} ms · ${last.failover_used?'failover used (orange)':'no failover'}</p>`}
document.querySelectorAll('.tabs button').forEach(b=>b.onclick=()=>{tab=b.dataset.t;document.querySelectorAll('.tabs button').forEach(x=>x.classList.toggle('on',x===b));drawInsp()});
async function loadHist(){}

const GUIDE={
 groq:{n:'Groq (free, failover)',u:'https://console.groq.com/keys',k:'GROQ_API_KEY',m:'openai/gpt-oss-20b',s:['Sign up at console.groq.com with just an email. No credit card is needed.','Open API Keys, Create API Key and copy it.','Paste it in the Groq field in API configuration, or set <code>API_KEYS[\'groq\']</code> in <code>config/config.php</code>.','Leave <code>MODELS[\'groq\']</code> as is, or pick another free model Groq lists (e.g. <code>openai/gpt-oss-120b</code> or <code>qwen/qwen3.8-27b</code>). Older Llama names are enterprise-only.','Press Test connection. Groq is the default failover, so test it first.']},
 github:{n:'GitHub Models (free, Copilot-style)',u:'https://github.com/settings/personal-access-tokens',k:'GITHUB_TOKEN',m:'openai/gpt-4.1',s:['GitHub Copilot chat itself has no public API for other apps. GitHub Models is the free GitHub route to GPT-4.1, Llama, DeepSeek and more, using only your GitHub account.','Create a fine-grained personal access token and give it the <b>Models: read</b> permission.','Paste it in the GitHub Models field, or set <code>API_KEYS[\'github\']</code>.','Model names look like <code>publisher/model</code>, for example <code>openai/gpt-4.1</code>.','Press Test connection. Free use has rate limits.']},
 openrouter:{n:'OpenRouter (free models)',u:'https://openrouter.ai/keys',k:'OPENROUTER_API_KEY',m:'meta-llama/llama-3.3-70b-instruct:free',s:['Sign up at openrouter.ai (email or Google).','Open Keys, Create Key and copy it.','Paste it in the OpenRouter field, or set <code>API_KEYS[\'openrouter\']</code>.','Free models have names ending in <code>:free</code>. The free list changes, so check openrouter.ai/models.','Press Test connection. Free models have daily request limits.']},
 cerebras:{n:'Cerebras (free tier)',u:'https://cloud.cerebras.ai',k:'CEREBRAS_API_KEY',m:'gpt-oss-120b',s:['Create an account at cloud.cerebras.ai.','Open API Keys, create a key and copy it.','Paste it in the Cerebras field, or set <code>API_KEYS[\'cerebras\']</code>.','Set <code>MODELS[\'cerebras\']</code> to a model your dashboard lists.','Press Test connection.']},
 mistral:{n:'Mistral (free Experiment tier)',u:'https://console.mistral.ai/api-keys',k:'MISTRAL_API_KEY',m:'mistral-small-latest',s:['Sign up at console.mistral.ai and choose the free Experiment plan.','Open API Keys, create a key and copy it.','Paste it in the Mistral field, or set <code>API_KEYS[\'mistral\']</code>.','Set <code>MODELS[\'mistral\']</code> to a model you can use.','Press Test connection.']},
 ollama:{n:'Ollama (free, runs on your PC)',u:'https://ollama.com/download',k:'(none)',m:'llama3.1',s:['Install Ollama and start it.','Run <code>ollama pull llama3.1</code> in a terminal.','No API key is needed. If Ollama is on another machine, change its URL in <code>PROVIDERS</code> in <code>config/config.php</code>.','Set <code>MODELS[\'ollama\']</code> to the model you pulled.','Press Test connection. Local models are slower and weaker than cloud ones.']},
 codex:{n:'OpenAI Codex (paid)',u:'https://platform.openai.com/api-keys',k:'OPENAI_API_KEY',m:'gpt-5.1-codex',s:['Codex models have no free API tier. They use the same OpenAI API key and billing as ChatGPT.','Leave the Codex field empty to reuse your ChatGPT key, or paste a separate key.','Codex models only work through the Responses API, which this app already uses for Codex.','Set <code>MODELS[\'codex\']</code> to a Codex model your account lists, since names change.','Press Test connection.']},
 grok:{n:'xAI Grok (paid)',u:'https://console.x.ai',k:'XAI_API_KEY',m:'grok-4',s:['Sign in at the xAI console and add credits to your team.','Open API Keys, create a key and copy it (it is shown once).','Paste it in the Grok field in API configuration, or set <code>API_KEYS[\'grok\']</code> in <code>config/config.php</code>.','Set <code>MODELS[\'grok\']</code> to a model your console lists.','Press Test connection.']},
 claude:{n:'Anthropic Claude (Backend + Security)',u:'https://console.anthropic.com/settings/keys',k:'ANTHROPIC_API_KEY',m:'claude-sonnet-5-5',s:['Create an Anthropic Console account and add API credits (separate from a Claude chat plan).','Open Settings, API keys, create a key and copy it.','Paste it in the Claude field, or set <code>API_KEYS[\'claude\']</code>.','Set <code>MODELS[\'claude\']</code> to a current model name. The request needs the <code>anthropic-version: 2023-06-01</code> header, which is already set.','Press Test connection.']},
 openai:{n:'OpenAI ChatGPT (Frontend)',u:'https://platform.openai.com/api-keys',k:'OPENAI_API_KEY',m:'gpt-4o',s:['Sign in to the OpenAI platform and add billing credit (a ChatGPT subscription does not include API use).','Open API keys, Create new secret key, and copy it.','Paste it in the ChatGPT field, or set <code>API_KEYS[\'openai\']</code>.','Set <code>MODELS[\'openai\']</code> to a model your account can use.','Press Test connection.']},
 gemini:{n:'Google Gemini (free tier)',u:'https://aistudio.google.com/apikey',k:'GEMINI_API_KEY',m:'gemini-2.5-flash',s:['Open Google AI Studio and sign in.','Choose Get API key, create a key and copy it. The free tier has rate limits, so keep retries low.','Paste it in the Gemini field, or set <code>API_KEYS[\'gemini\']</code>.','Set <code>MODELS[\'gemini\']</code> to a model AI Studio lists.','Press Test connection.']}};
function drawGuide(){
  const xp=`<details class="g"><summary><span class="gi" aria-hidden="true"><i class="bi bi-hdd-stack"></i></span><span class="gn">0. XAMPP setup (do this once)</span></summary><div class="b"><ol><li>Copy <code>ai-lab</code> to <code>htdocs</code>, start Apache and MySQL in the XAMPP panel.</li><li>In phpMyAdmin, import <code>database/schema.sql</code>.</li><li>Open <code>php.ini</code> (XAMPP panel, Apache, Config) and remove the leading <code>;</code> from <code>extension=curl</code>, <code>extension=openssl</code> and <code>extension=zip</code>. Restart Apache.</li><li>If a call fails with an SSL certificate error, download <code>cacert.pem</code> from curl.se and set <code>curl.cainfo="C:\\xampp\\php\\extras\\ssl\\cacert.pem"</code> in <code>php.ini</code>. Restart Apache.</li><li>Open <code>http://localhost/ai-lab/</code>.</li></ol></div></details>`;
  $('guide').innerHTML=xp+mediaGuide()+['groq','github','openrouter','cerebras','mistral','ollama','gemini','grok','claude','openai','codex'].map((p,i)=>{const g=GUIDE[p];return `<details class="g"><summary><span class="gi" style="--pc:${PCOL[p]||'var(--blue)'}" aria-hidden="true"><i class="bi bi-${PICON[p]||'key'}"></i></span><span class="gn">${i+1}. ${g.n}</span>${FREE[p]?' <small class="free">FREE</small>':''} <i class="dot ${HAS[p]?'on':''}"></i></summary><div class="b"><p class="note">Get a key: <a href="${g.u}" target="_blank" rel="noopener">${g.u.replace('https://','')}</a> · env var <code>${g.k}</code> · example model <code>${g.m}</code></p><ol>${g.s.map(x=>'<li>'+x+'</li>').join('')}</ol><p class="note">Model: pick it in Settings &gt; API keys (list under this AI), then press Test connection.</p><button class="tst" data-p="${p}">Test connection</button><span class="res" id="r_${p}"></span></div></details>`}).join('');
  /* accordion: opening one guide closes the others */
  const gd=[...document.querySelectorAll('#guide > details.g')];
  gd.forEach(d=>d.addEventListener('toggle',()=>{if(!d.open)return;gd.forEach(o=>{if(o!==d)o.open=false});d.scrollIntoView({block:'nearest',behavior:'smooth'})}));
  document.querySelectorAll('.tst').forEach(b=>b.onclick=async()=>{const p=b.dataset.p,r=$('r_'+p);r.textContent='Testing…';try{const x=await api('test',{provider:p});const L=testLine(x,p);r.style.color=L.cls==='ok'?'var(--ok)':L.cls==='warn'?'var(--warn)':'var(--err)';r.textContent=L.text;r.title=x.error||''}catch(e){r.style.color='var(--err)';r.textContent='Not connected. '+e.message}})}
function toast(m){const t=$('toast');t.textContent=m;t.classList.add('on');clearTimeout(toast.t);toast.t=setTimeout(()=>t.classList.remove('on'),2000)}
const TH=['auto','light','dark'],TI={auto:'<i class="bi bi-circle-half"></i>',light:'<i class="bi bi-sun-fill"></i>',dark:'<i class="bi bi-moon-stars-fill"></i>'};let th='auto';try{th=localStorage.getItem('tri_theme')||'dark'}catch(e){}
function setTheme(t){if(document.readyState==='complete'){document.documentElement.classList.add('tchg');clearTimeout(setTheme.c);setTheme.c=setTimeout(()=>document.documentElement.classList.remove('tchg'),220)}th=t;document.documentElement.dataset.theme=t;$('theme').innerHTML=TI[t];document.documentElement.dataset.bsTheme=t==='light'||(t==='auto'&&matchMedia('(prefers-color-scheme: light)').matches)?'light':'dark';$('theme').title='Theme: '+t;themeNav();try{localStorage.setItem('tri_theme',t)}catch(e){}}
const sysLight=()=>matchMedia('(prefers-color-scheme: light)').matches;if(th==='auto')th=sysLight()?'light':'dark';
$('theme').onclick=()=>setTheme(th==='dark'?'light':'dark');$('snav').addEventListener('click',e=>{if(e.target.closest('#snTheme'))setTheme(th==='dark'?'light':'dark')});setTheme(th);
document.querySelectorAll('.seg button').forEach(b=>b.onclick=()=>{document.querySelectorAll('.seg button').forEach(x=>x.classList.toggle('on',x===b));document.querySelectorAll('.pane').forEach(p=>p.classList.toggle('on',p.id==='p-'+b.dataset.p))});
/* Live preview: the page is drawn at a real device size (desktop 1280 px, phone 390 x 844) and scaled to fit the panel, so media queries and layouts behave like the real thing. */
const PVD={tablet:{w:768,h:1024,n:'Tablet'},mobile:{w:360,h:640,n:'Mobile'}};   /* CSS size of the device; the phone is 1080 x 1920 pixels at 3x */
let pvW=0,pvH=0,pvRot=false;
const pvFs=()=>$('pvcard').classList.contains('pvfs');
function pvLayout(){const pv=$('pv'),st=$('pvs'),fr=$('pvf'),m=pv.dataset.mode||'desktop',fs=true,W=st.clientWidth,H=st.clientHeight;if(!W||!H)return;   // the preview always fills its panel (no page scrolling)
  let vw,vh,k,x=0,y=0,sh,lb;
  if(m==='desktop'){vw=fs?Math.max(1280,W):1280;k=Math.min(1,W/vw);sh=fs?H:Math.round(Math.max(300,Math.min(innerHeight*.62,720)));vh=Math.round(sh/k);lb='Desktop · '+vw+' px'}
  else{const d=PVD[m],bz=9,dw=pvRot?d.h:d.w,dh=pvRot?d.w:d.h,pw=dw+bz*2,ph=dh+bz*2;
    if(fs){k=Math.min(3,(W-32)/pw,(H-32)/ph);x=(W-pw*k)/2;y=(H-ph*k)/2;sh=H}
    else{k=Math.min(1,(W-24)/pw,720/ph);x=Math.max(0,(W-pw*k)/2);y=12;sh=Math.round(ph*k)+24}
    vw=pw;vh=ph;lb=d.n+' · '+(m==='mobile'?(pvRot?'1920 × 1080':'1080 × 1920'):(pvRot?d.h+' × '+d.w:d.w+' × '+d.h))}
  fr.style.width=vw+'px';fr.style.height=vh+'px';fr.style.transform='translate('+x+'px,'+y+'px) scale('+k+')';st.style.height=fs?'':sh+'px';
  $('pvrot').hidden=m==='desktop';$('pvlbl').textContent='preview://frontend-agent · '+lb+(Math.abs(k-1)>.01?' · '+Math.round(k*100)+'%':'')}
document.querySelectorAll('.dev button[data-m]').forEach(b=>b.onclick=()=>{document.querySelectorAll('.dev button[data-m]').forEach(x=>x.classList.toggle('on',x===b));$('pv').dataset.mode=b.dataset.m;pvLayout()});
$('pvrot').onclick=()=>{pvRot=!pvRot;$('pv').dataset.rot=pvRot?'1':'0';pvLayout()};
function pvFull(on){const c=$('pvcard');on=on===undefined?!pvFs():on;c.classList.toggle('pvfs',on);document.body.classList.toggle('pvlock',on);
  $('pvfsb').innerHTML=on?'<i class="bi bi-fullscreen-exit"></i>':'<i class="bi bi-arrows-fullscreen"></i>';$('pvfsb').title=$('pvfsb').ariaLabel=on?'Exit full screen (Esc)':'Full screen';
  if(on){if(c.requestFullscreen&&!document.fullscreenElement)c.requestFullscreen().catch(()=>{})}else if(document.fullscreenElement)document.exitFullscreen().catch(()=>{});
  pvLayout();setTimeout(pvLayout,80)}
$('pvfsb').onclick=()=>pvFull();
document.addEventListener('fullscreenchange',()=>{if(!document.fullscreenElement&&pvFs())pvFull(false)});
addEventListener('keydown',e=>{if(e.key==='Escape'&&pvFs()&&!document.fullscreenElement)pvFull(false)});
if(window.ResizeObserver)new ResizeObserver(()=>{const w=$('pvs').clientWidth,h=$('pvs').clientHeight;if(w!==pvW||h!==pvH){pvW=w;pvH=h;pvLayout()}}).observe($('pvs'));addEventListener('resize',pvLayout);pvLayout();
let pi=0,pk=[];
function sbar(){if(!$('sbmode'))return;const live=!DEMO;$('sbmode').textContent=live?'live':'demo';$('sbm').className='sg mode '+(live?'live':'demo');if(!last)return;const sv=(id,t)=>{$(id).querySelector('.v').textContent=t},t=last.steps.reduce((a,x)=>a+x.ms,0),u=!!last.failover_used;
  sv('sbstack',STK(lastReq.stack).label+' · '+SRV(lastReq.server).label);sv('sbfo',u?'failover used':'failover idle');$('sbfo').classList.toggle('warn',u);$('sbfo').querySelector('.bi').className='bi '+(u?'bi-arrow-repeat':'bi-shield-check');sv('sbrun','#'+(last.run_id||'\u2013'));sv('sbms',t>=1000?(t/1000).toFixed(1)+' s':t+' ms')}
/* edge fade on the category chips, and keep the chosen chip in view */
function fadeCats(){const c=$('cats');if(!c)return;const l=c.scrollLeft>4,r=c.scrollLeft+c.clientWidth<c.scrollWidth-4;c.style.setProperty('--fl',l?'26px':'0px');c.style.setProperty('--fr',r?'26px':'0px')}
$('cats').addEventListener('scroll',fadeCats,{passive:true});window.addEventListener('resize',fadeCats);
$('cats').addEventListener('click',e=>{if(!e.target.closest('.cat'))return;setTimeout(()=>{const on=$('cats').querySelector('.cat.on');if(on)on.scrollIntoView({inline:'center',block:'nearest',behavior:'smooth'});fadeCats()},40)});
new MutationObserver(fadeCats).observe($('cats'),{childList:true});setTimeout(fadeCats,60);
const DBPHP='<'+'?php\n// Starter PDO connection. Copy config.sample.php to config/config.php first.\n$cfg = require __DIR__ . "/config.php";\n$pdo = new PDO($cfg["dsn"], $cfg["user"], $cfg["pass"], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);\n';
const CFGPHP='<'+'?php\nreturn ["dsn" => "mysql:host=127.0.0.1;dbname=app;charset=utf8mb4", "user" => "root", "pass" => ""];\n';
const ROOTPHP=['<'+'?php',
'// Root entry for shared hosting (Hostinger, cPanel and similar).',
'// Upload everything in this package to public_html. Hosts look for index.php / index.html in the root folder, so this file serves the site from public/.',
'$web = __DIR__ . "/public";',
'if (is_file($web . "/index.php")) { chdir($web); require $web . "/index.php"; exit; }',
'$page = $web . "/index.html";',
'if (!is_file($page)) { http_response_code(500); exit("public/index.html is missing. Upload the whole package again."); }',
'$html = (string)file_get_contents($page);',
'header("Content-Type: text/html; charset=utf-8");',
'if (stripos($html, "<base ") === false) {',
'    // Relative links (css, js, images, ../api/...) keep working as if the page lived in public/.',
'    $inject = \'<base href="public/">\' . <<<\'JS\'',
'<script>document.addEventListener("click",function(e){var a=e.target.closest&&e.target.closest(\'a[href^="#"]\');if(!a)return;var id=a.getAttribute("href").slice(1),t=id&&document.getElementById(id);if(t){e.preventDefault();t.scrollIntoView({behavior:"smooth"});history.replaceState(null,"","#"+id)}});</script>',
'JS;',
'    $n = 0; $out = preg_replace("/<head([^>]*)>/i", "<head$1>" . $inject, $html, 1, $n);',
'    $html = $n ? $out : $inject . $html;',
'}',
'echo $html;',''].join('\n');
const HTACCESS=['# Hostinger / cPanel / any Apache or LiteSpeed host. Keep this file next to index.php in public_html.',
'DirectoryIndex index.php index.html',
'Options -Indexes',
'<IfModule mod_rewrite.c>',
'RewriteEngine On',
'# Optional: send visitors to https (turn on the free SSL certificate first, then remove the # in front of the next two lines).',
'# RewriteCond %{HTTPS} off',
'# RewriteRule ^(.*)$ https://%{HTTP_HOST}/$1 [R=301,L]',
'RewriteRule ^(database|docs)(/|$) - [F,L]',
'</IfModule>',
'# Settings, secrets, SQL dumps and notes are never downloadable.',
'<FilesMatch "^(\\.env.*|config\\.php|config\\.sample\\.php)$|\\.(sql|md|log|bak)$">',
'  <IfModule mod_authz_core.c>',
'    Require all denied',
'  </IfModule>',
'  <IfModule !mod_authz_core.c>',
'    Deny from all',
'  </IfModule>',
'</FilesMatch>',''].join('\n');
function blocks(t){const o=[];String(t||'').replace(/```(\w*)\n([\s\S]*?)```/g,(m,l,c)=>{o.push({l:l.toLowerCase(),c:c.trim()+'\n'});return m});return o}
/* project name as typed ("MyProject_001") and as a safe folder/file name ("MyProject_001") */
function pkSlug(){return String($('pkn').value||'').trim().replace(/[^a-z0-9_-]+/gi,'-').replace(/^-+|-+$/g,'')||'MyProject_001'}
function runSteps(){const n=pkSlug(),f=a=>a.map((x,i)=>(i+1)+'. '+x.replace(/\{n\}/g,n)).join('\n'),v=SRV(lastReq.server);return f(STK(lastReq.stack).run)+(STK(lastReq.stack).host?'\n\n### Host online (Hostinger, cPanel)\n'+f(STK(lastReq.stack).host):'')+(v.run&&v.run.length?'\n\n### Run on '+v.label+' ('+(v.mode==='online'?'online':'localhost')+')\n'+f(v.run):'')}
function readme(){return handoff()+'\n\n## How to run ('+STK(lastReq.stack).label+')\n'+runSteps()+'\n\n> Generated code is a starting point. Review docs/SECURITY.md and all code before using it.\n'}
function buildFiles(){
  if(!last)return[];
  const st=STK(lastReq.stack),n=pkSlug(),php=lastReq.stack==='php-mysql',inc=k=>$('pk_'+k).checked;
  const get=a=>last.steps.filter(s=>s.agent===a).slice(-1)[0]||{},fe=get('frontend'),be=get('backend'),se=get('security'),ux=get('ux'),qa=get('qa'),f=[],seen=new Set();
  const add=(path,content)=>{let q=path,i=2;while(seen.has(q))q=path.replace(/(\.\w+)?$/,'-'+(i++)+'$1');seen.add(q);f.push({path:q,content})};
  const safe=p=>{p=String(p||'').replace(/\\/g,'/').replace(/^\.?\/+/,'');return p&&!p.includes('..')&&/^[\w.\/-]+$/.test(p)?p:''};
  if(inc('fe')&&fe.html)add(st.fe.replace(/\{n\}/g,n),fe.html);
  if(inc('be')){add('docs/BACKEND.md','# Backend plan\n\n'+(be.output||'(empty)')+'\n');
    blocks(be.output).filter(b=>b.l!=='sql').forEach((b,i)=>{
      const nm=safe((b.c.match(/^\s*(?:<\?php\s*)?(?:\/\/|#|\/\*|<!--)\s*file:\s*([\w.\/-]+)/m)||[])[1]);
      if(!nm&&['html','','md','markdown','bash','sh','text','env'].includes(b.l))return;
      const ext={php:'php',js:'js',javascript:'js',jsx:'jsx',ts:'ts',tsx:'tsx',vue:'vue',json:'json',python:'py',py:'py',css:'css',blade:'blade.php',html:'html',prisma:'prisma'}[b.l]||'txt';
      add((nm||`${st.be}/handler-${i+1}.${ext}`).replace(/\{n\}/g,n),b.l==='json'?b.c.replace(/^\s*\/\/\s*file:[^\n]*\n/,''):b.c)})}
  if(inc('ux')&&ux.output)add('docs/UX.md','# UI/UX spec\n\n'+ux.output+'\n');
  if(inc('qa')&&qa.output){add('docs/QA.md','# QA plan\n\n'+qa.output+'\n');
    blocks(qa.output).forEach(b=>{const nm=safe((b.c.match(/^\s*(?:<\?php\s*)?(?:\/\/|#|\/\*|<!--)\s*file:\s*([\w.\/-]+)/m)||[])[1]);if(nm&&!['md','markdown'].includes(b.l))add(nm.replace(/\{n\}/g,n),b.c)})}
  if(inc('db')){const sql=blocks(be.output).filter(b=>b.l==='sql').map(b=>b.c).join('\n')||((be.output||'').match(/CREATE TABLE[\s\S]*?\);/gi)||[]).join('\n\n');if(sql)add('database/schema.sql',sql+'\n')}
  if(inc('se')){add('docs/SECURITY.md','# Security review\n\n'+String(se.output||'(empty)').replace(/```json[\s\S]*?```\s*/i,'')+'\n');if(se.checks&&se.checks.items&&se.checks.items.length&&typeof pzSecMd==='function')add('docs/SECURITY-CHECKLIST.md',pzSecMd(true))}
  if(inc('st')){
    if(php){add('api/db.php',DBPHP);add('api/config.sample.php',CFGPHP)}
    if(php&&st.web){add('index.php',ROOTPHP);add('.htaccess',HTACCESS)}
    add('docs/SETUP.md','# Setup: '+st.label+'\n\n'+runSteps()+'\n');
    if(st.env)add('.env.example',st.env)}
  last.steps.forEach(s=>(s.files||[]).forEach(x=>{const q=safe(x.path);if(q&&inc('be'))add(q,String(x.content||''))}));   // files an AI added through the add_file skill action
  if(inc('rd'))add('README.md',readme());
  if(inc('tr'))add('trace.json',JSON.stringify(last.steps.map(s=>({...s,html:undefined})),null,2));
  return f}
function drawPkg(){
  if(!last){$('pkgcard').hidden=true;return}
  $('pkgcard').hidden=false;pk=buildFiles();if(pi>=pk.length)pi=0;
  $('pkst').textContent=pk.length+' files · '+STK(lastReq.stack).label;
  $('ft').innerHTML=pk.map((f,i)=>`<button type="button" class="ff ${i===pi?'on':''}" data-i="${i}"><span><i class="bi bi-file-earmark-code"></i> ${esc(f.path)}</span><small>${(f.content.length/1024).toFixed(1)} KB</small></button>`).join('')||'<p class="note">Nothing selected.</p>';
  $('fpre').textContent=pk[pi]?pk[pi].content:'';$('fpre').hidden=!pk[pi]}
$('ft').onclick=e=>{const b=e.target.closest('.ff');if(b){pi=+b.dataset.i;drawPkg()}};
document.querySelectorAll('.opts input,#pkn').forEach(e=>e.oninput=()=>{pi=0;drawPkg()});
$('pcopy').onclick=async()=>{const f=pk[pi];if(!f)return;try{await navigator.clipboard.writeText(f.content);toast('File copied')}catch(e){toast('Select the text and copy it')}};
$('pko').querySelector('[value=folder]').disabled=DEMO;$('pbuild').textContent=DEMO?'Build package (PHP build only)':'Build package';
$('pbuild').onclick=async()=>{
  const files=buildFiles();if(!files.length)return toast('Select at least one item');
  if(DEMO)return toast('Demo: the PHP build downloads the ZIP. Click files to preview or copy them.');
  const body={name:$('pkn').value,files,output:$('pko').value},bb=$('pbuild'),lbl=bb.textContent;bb.disabled=true;bb.classList.add('busy');bb.textContent='Building…';
  try{
    if(body.output==='folder'){const r=await api('package',body);toast(`Saved ${r.count} files to ${r.saved}`)}
    else{const r=await fetch('?api=package',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF':CSRF},body:JSON.stringify(body)});
      if(!r.ok){let m='Build failed';try{m=(await r.json()).error||m}catch(e){}throw new Error(m)}
      const u=URL.createObjectURL(await r.blob()),a=document.createElement('a');a.href=u;a.download=(body.name||'site')+'.zip';a.click();setTimeout(()=>URL.revokeObjectURL(u),2000);toast('ZIP downloaded')}
  }catch(e){toast(e.message)}
  bb.disabled=false;bb.classList.remove('busy');bb.textContent=lbl};
