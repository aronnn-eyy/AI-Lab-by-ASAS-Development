/* ---- Creative studio: image, logo, banner, video and other written content ---- */
const CREATIVE=['image','logo','banner','video','support','other'],ALLINT=['build','refine','question',...CREATIVE],ASP=['1:1','16:9','9:16','4:3','3:4','3:2','2:3','21:9'];
const KL={image:['image','Image'],logo:['logo','Logo'],banner:['banner','Banner'],video:['video','Video'],support:['support','Support bot'],other:['other','Write']};
const MN={pollinations:'Pollinations',veo:'Veo'},nm=x=>NAMES[x]||MN[x]||x;
Object.assign(IC,{director:'CD',image:'IM',vector:'SV',video:'VD',writer:'WR'});
Object.assign(ROLE,{director:'Creative Director',image:'Image Generator',vector:'Vector Designer',video:'Video Generator',writer:'Writer'});
const CATS=[['auto','Auto','magic'],['chat','Chat','chat-dots'],['website','Website','window'],['image','Image','image'],['logo','Logo','patch-check'],['banner','Banner','aspect-ratio'],['video','Video','camera-video'],['other','Other','chat-square-text']];
const PH={auto:'Ask anything',chat:'Say hi or ask anything',website:'Describe the website or page to build',image:'Describe the image you want',logo:'Brand name and style, for example: AI Lab, modern, blue, minimal',banner:'Banner purpose and text, for example: sale banner for a coffee shop',video:'Describe the video: scene, motion, mood (about 8 seconds)',support:'Business name, what you sell, persona, support email, live-agent link',other:'Ask for copy, captions, scripts, names, plans or documents'};
let cat='auto';try{cat=localStorage.getItem('tri_cat')||'auto'}catch(e){}if(!PH[cat])cat='auto';
function drawCats(){$('cats').innerHTML=CATS.map(([k,l,i])=>`<button type="button" class="cat ${k===cat?'on':''}" data-k="${k}" role="tab" aria-selected="${k===cat}"><i class="bi bi-${i}"></i>${l}</button>`).join('');$('prompt').placeholder=PH[cat];if(typeof drawTarget==='function'&&$('css'))drawTarget();drawNav();drawMode();const on=$('cats').querySelector('.on');if(on&&on.scrollIntoView)on.scrollIntoView({block:'nearest',inline:'nearest'})}
$('cats').onclick=e=>{const b=e.target.closest('.cat');if(!b)return;cat=b.dataset.k;try{localStorage.setItem('tri_cat',cat)}catch(x){}drawCats();$('prompt').focus()};
(function(){let t={};try{t=JSON.parse(localStorage.getItem('tri_media')||'{}')||{}}catch(e){}
 ['imgp','vdp','lgo'].forEach(id=>{if(t[id]&&[...$(id).options].some(o=>o.value===t[id]))$(id).value=t[id];$(id).onchange=()=>{t[id]=$(id).value;try{localStorage.setItem('tri_media',JSON.stringify(t))}catch(e){}}})})();
function mediaGuide(){return `<details class="g"><summary>Images, logos, banners, video <small class="free">free option</small></summary><div class="b"><ol><li><b>Free, no key:</b> choose Pollinations as the image model in Settings &gt; Routing. Prompts go to pollinations.ai, so keep private text out of them.</li><li><b>Gemini image or ChatGPT image</b> use the Gemini or ChatGPT key you already saved. If one fails, the app retries on Pollinations.</li><li><b>Logos and banners</b> can also come back as an editable SVG written by your Backend model. Any model works, including free Groq.</li><li><b>Video</b> uses Veo through your Gemini key (paid, a minute or more per clip, about 8 seconds long). Pick Storyboard only for a free shot list and a ready-to-paste prompt.</li><li>Files are saved <b>encrypted</b> in the private <code>.ai-lab/media</code> folder (outside the web folder) and deleted after 30 days. Model names are in <code>config/config.php</code> (MEDIA_MODELS).</li></ol></div></details>`}
/* Support bot intake: an AI reads every message so far, keeps the details already given and asks only for what is missing */
const SUPEX='Example: Business: Aron Gadgets, online store selling phones and accessories. Persona: friendly, patient Pinoy tech specialist. Support email: support@arongadgets.com. Live agent link: arongadgets.com/live-chat';
function supportHist(){const o=[];for(let i=cur.msgs.length-1;i>=0&&o.length<8;i--){const m=cur.msgs[i];if(m.r==='a'){if(m.k==='media'&&m.kind==='support')break;if(!(m.an&&m.an.intent==='support'))break}else if(m.r==='u')o.unshift(m.t)}return o.join('\n')}
function supportBrief(f){const L=[['name','Website or business name'],['offer','What it sells or does'],['persona','Assistant persona'],['contact','Support email or contact link'],['live','Live-agent button or link']];return L.filter(([k])=>f&&String(f[k]||'').trim()).map(([k,l])=>l+': '+String(f[k]).trim()).join('\n')}
function supportLocal(h){const w=h.split(/\s+/).filter(Boolean).length,ok=w>=10&&/(sell|store|shop|business|website|service|app|offer)/i.test(h);
  return{ready:ok,brief:h,reply:ok?'':'I could not tell your business name and what it offers yet. Please send:\n\n1. Website or business name\n2. What you sell or offer\n3. Persona, support email and live-agent link (optional)\n\n'+SUPEX}}
async function supportIntake(text,h,ro){
  if(!ro.creative)return supportLocal(h||text);
  try{const s=await api('step',{n:1,agent:'writer',kind:'supportintake',provider:ro.creative,prompt:text,ctx:h||text,...ro}),j=s.status==='ok'?parseJSON(s.output):null;
    if(!j||typeof j!=='object')return supportLocal(h||text);
    const f=j.fields&&typeof j.fields==='object'?j.fields:{},ready=j.ready===true&&String(f.name||'').trim()&&String(f.offer||'').trim();
    if(ready)return{ready:true,brief:supportBrief(f)||h||text,reply:''};
    const rp=String(j.reply||'').trim();return{ready:false,brief:'',reply:rp||supportLocal(h||text).reply}}
  catch(e){return supportLocal(h||text)}}
/* Chat: instant greeting that knows your name, and a fast direct reply with no analyzer step */
/* Text files (.txt) are plain text: no Markdown symbols such as #, **, ***, --- or backticks. Applied when a text file is shown, copied or saved. */
function plainText(s){
 let t=String(s==null?'':s).replace(/\r\n?/g,'\n').replace(/```[a-zA-Z0-9_-]*[ \t]*\n?/g,'');
 t=t.split('\n').map(l=>{
  if(/^\s*([*_-]\s*){3,}$/.test(l))return'';                                        // *** --- ___ lines
  if(/^\s*\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)*\|?\s*$/.test(l)&&l.includes('-'))return'\u0000';   // table divider rows (dropped below)
  l=l.replace(/^\s{0,3}#{1,6}\s*/,'').replace(/^\s{0,3}>\s?/,'').replace(/^(\s*)[*+]\s+/,'$1').replace(/^(\s*)-\s+(?=\S)/,'$1');
  if(/^\s*\|.*\|\s*$/.test(l))l=l.replace(/^\s*\|\s*/,'').replace(/\s*\|\s*$/,'').replace(/\s*\|\s*/g,' - ');
  return l}).filter(l=>l!=='\u0000').join('\n');
 t=t.replace(/!\[([^\]]*)\]\([^)]*\)/g,'$1').replace(/\[([^\]]+)\]\(([^)\s]+)\)/g,'$1 ($2)')
  .replace(/\*\*\*([^*\n]+)\*\*\*/g,'$1').replace(/\*\*([^*\n]+)\*\*/g,'$1').replace(/__([^_\n]+)__/g,'$1')
  .replace(/(^|[\s(])\*([^*\s][^*\n]*?)\*(?=[\s).,!?:;]|$)/g,'$1$2').replace(/(^|[\s(])_([^_\s][^_\n]*?)_(?=[\s).,!?:;]|$)/g,'$1$2')
  .replace(/~~([^~\n]+)~~/g,'$1').replace(/`([^`\n]+)`/g,'$1');
 return t.replace(/[ \t]+$/gm,'').replace(/\n{3,}/g,'\n\n').trim()}
/* The name the AI may use is kept per conversation: only a name this same chat gave ("my name is ...", "call me ...") is used.
   It is never shared with other chats, and the account or workspace label is not treated as the person's name. */
const NAMERE=/\b(?:my name is|call me|ako si|ako po si|ang pangalan ko ay|tawagin mo akong)\s+([A-Za-z\u00C0-\u024F][A-Za-z\u00C0-\u024F.-]{1,24})\b/i;
const NOTNAME=/^(later|back|now|soon|tomorrow|tonight|today|when|if|please|maybe|anytime|sometime|again|ok|okay|asap|crazy|stupid|names?)$/i;   // "call me later" is not a name
const nameOf=t=>{const m=String(t||'').match(NAMERE);return m&&!NOTNAME.test(m[1])?m[1][0].toUpperCase()+m[1].slice(1):''};
function userName(){if(typeof cur==='undefined'||!cur)return'';if(cur.uname)return cur.uname;
 for(let i=(cur.msgs||[]).length-1;i>=0;i--){const m=cur.msgs[i];if(m&&m.r==='u'){const n=nameOf(m.t);if(n){cur.uname=n;return n}}}return''}
function learnName(t){const n=nameOf(t);if(n&&typeof cur!=='undefined'&&cur)cur.uname=n;return n}
try{localStorage.removeItem('tri_name')}catch(e){}   /* older versions kept one name for every chat: drop it */
const GREET=/^(hi+|hello+|hey+|yo|hola|uy|oi|kumusta|kamusta|musta|kumusta ka|good (morning|afternoon|evening)|magandang (umaga|hapon|gabi)|hi there|hello there)[\s!.?,]*$/i;
const SMALLTALK=/^(thanks?|thank you( so much)?|ty|salamat( po)?|ok(ay)?|cool|nice|great|got it|how are you\??|kumusta( ka)?( na)?\??|who are you\??|what can you do\??|help|test(ing)?|ping)[\s!.?,]*$/i;
function chatAI(ro){const lv=liveAIs();return ro.creative&&lv.includes(ro.creative)?ro.creative:(ro.analyst&&lv.includes(ro.analyst)?ro.analyst:lv[0])}
/* Auto fast path: plain questions and small talk go straight to one AI; anything that looks like a build, a change or a creative job still goes through the Analyzer */
const BUILDY=/\b(build|create|make|generate|design|develop|code|program|implement|website|web ?site|web ?app|webpage|page|landing|app|application|dashboard|form|login|logo|banner|image|picture|photo|video|poster|illustration|refine|rebuild|redesign|change|update|modify|edit|fix|add|remove|replace|rename|convert|package|zip|stack|gumawa|lagyan|palitan|ayusin)\b/i;
const ASKY=/^(what|whats|what's|how|why|who|whom|when|where|which|can|could|would|should|is|are|am|do|does|did|will|tell|explain|define|meaning|ano|anong|paano|bakit|sino|saan|kailan|ilan|pwede|puwede|may|meron|okay|ok|thanks|thank|salamat|hi|hello|hey|kumusta|good)\b/i;
function quickChat(text,imgs){const t=text.trim();if(!t||t.length>400||(imgs&&imgs.length)||(cur.files&&cur.files.length)||BUILDY.test(t))return false;return /\?\s*$/.test(t)||ASKY.test(t)||t.split(/\s+/).length<=5}
