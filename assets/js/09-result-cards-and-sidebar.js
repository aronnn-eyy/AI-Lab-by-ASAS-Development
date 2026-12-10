/* ---- Result card: turns the agents' markdown notes into a clean, scannable summary (no raw markdown symbols) ---- */
const RC_KEYS=/\b(PDO|prepared statements?|SQL injection|XSS|CSRF|OWASP|password hashing|bcrypt|argon2|rate limiting|HTTPS|HSTS|CSP|input validation|sanitization|output escaping|authentication|authorization|session security|responsive|accessibility|SEO|checkout|shopping cart|admin dashboard|MySQL|XAMPP|cPanel)\b/gi;
function rcCut(s,n){s=String(s);if(s.length<=n)return s;const k=s.lastIndexOf('. ',n);return k>80?s.slice(0,k+1):s.slice(0,n).replace(/\s+\S*$/,'')}
function rcInline(t,nm0){
  let h=esc(String(t||'').replace(/\*\*(.+?)\*\*/g,'$1').replace(/__(.+?)__/g,'$1').replace(/(^|[\s(])\*(?!\s)([^*\n]+?)\*(?=[\s).,;:]|$)/g,'$1$2').replace(/^#+\s*/,''));
  h=h.replace(/`([^`]+)`/g,'<code class="rk">$1</code>');
  return nm0?h:h.split(/(<code class="rk">[^<]*<\/code>)/).map((x,i)=>i%2?x:x.replace(RC_KEYS,'<mark class="rm">$&</mark>')).join('')}
function rcParse(raw){
  const t=String(raw||'').replace(/```[\s\S]*?```/g,'\n').replace(/```[\s\S]*$/,'').replace(/<!doctype html[\s\S]*?<\/html>/i,'\n').replace(/<!doctype html[\s\S]*$/i,'').replace(/<html[\s>][\s\S]*$/i,''),intro=[],items=[];let head='';   /* an AI that forgot the ```html fence must not dump the whole page into the notes */
  t.split('\n').forEach(line=>{const l=line.trim();if(!l||/^[-_*=]{3,}$/.test(l))return;
    let m=l.match(/^#{1,6}\s*(.+)$/);if(m){head=m[1].replace(/[*_`:]+/g,'').trim();return}
    m=l.match(/^\*\*([^*]+)\*\*:?$/);if(m){head=m[1].replace(/[:]+$/,'').trim();return}
    m=l.match(/^(?:[-*+•]|\d+[.)])\s+(.+)$/);
    if(m){let b=m[1],lead='',x=b.match(/^\*\*(.+?)\*\*\s*[:\-–—]?\s*(.*)$/)||b.match(/^__(.+?)__\s*[:\-–—]?\s*(.*)$/);
      if(x){lead=x[1].replace(/[:*_`]+$/,'').trim();b=x[2]}else{const c=b.match(/^([^:.]{3,42}):\s+(.+)$/);if(c){lead=c[1].replace(/[*_`]/g,'');b=c[2]}}
      items.push({lead,body:b,head});return}
    m=l.match(/^\*\*(.+?)\*\*\s*[:\-–—]?\s*(.+)$/);
    if(m){items.push({lead:m[1].replace(/[:*_`]+$/,'').trim(),body:m[2],head});return}
    if(items.length)items[items.length-1].body+=' '+l;else intro.push(l)});
  return{intro,items,text:t.trim()}}
function rcItems(list,sev){let last='',o='';
  list.forEach(it=>{if(it.head&&it.head!==last){last=it.head;o+='<div class="rhd">'+esc(it.head)+'</div>'}
    let tag='';if(sev){const m=(it.lead+' '+it.body).match(/\b(critical|high|medium|low)\s*(?:severity|risk|priority)\b|[\[(](critical|high|medium|low)[\])]/i);if(m){const v=(m[1]||m[2]).toLowerCase();tag='<span class="rsv '+v+'">'+v+'</span>'}}
    o+='<div class="rit">'+(it.lead?'<div class="rlead">'+rcInline(it.lead,1)+tag+'</div>':'')+'<div class="rb">'+rcInline(it.body)+(it.lead?'':tag)+'</div></div>'});
  return o}
function rcSection(title,p,max,sev,badge){
  if(!p.intro.length&&!p.items.length)return '';
  const shown=p.items.slice(0,max),rest=p.items.slice(max);
  return '<div class="rsec"><div class="rsh"><h4>'+esc(title)+'</h4>'+(badge||'')+'</div>'+
    (p.intro.length?'<p class="rp0">'+rcInline(rcCut(p.intro.join(' '),360))+'</p>':'')+rcItems(shown,sev)+
    (rest.length?'<details class="rmore"><summary><span class="o">Show '+rest.length+' more</span><span class="c">Show less</span></summary>'+rcItems(rest,sev)+'</details>':'')+'</div>'}
function rcVerdict(t){t=String(t||'');
  if(/\b(critical|high[- ]risk|vulnerable|insecure|must fix|unsafe)\b/i.test(t.replace(/\b(no|without|not|zero)\s+(any\s+)?(critical|high[- ]risk|major|known)?\s*(vulnerabilit\w*|issues?|flaws?)/gi,'')))return['warn','Needs attention'];
  if(/\b(no (critical|major|high|known)|secure|passed|looks good|best practices|no vulnerabilit)/i.test(t))return['ok','No major issues found'];
  return['','Reviewed']}
function rcHtml(run){
  const S=run.steps||[],fe=[...S].reverse().find(x=>x.agent==='frontend'),be=S.find(x=>x.agent==='backend'),sec=S.find(x=>x.agent==='security');
  const bad=S.filter(x=>x.status==='error'),ms=S.reduce((n,x)=>n+((x&&x.ms)||0),0),fo=S.filter(x=>x.failover_used).length;
  const ais=[...new Set(S.map(x=>nm(x.used||x.requested)).filter(Boolean))],pg=fe&&(fe.html||exH(fe.output)),kb=pg?Math.max(1,Math.round(pg.length/1024)):0;
  const ok=!bad.length&&!!pg,cls=ok?'ok':(pg?'warn':'err'),
    lede=ok?'Your page is ready in the live preview. Tap View to open it full size.':(pg?'The page was built, but '+bad.length+' step'+(bad.length===1?'':'s')+' reported a problem. Check the notes below.':'No page came back from the Frontend Agent. Try Rebuild, or change the AI model in Settings.');
  const tile=(v,l,sub)=>'<div class="rs"><b>'+esc(v)+'</b><span>'+l+'</span>'+(sub?'<small>'+esc(sub)+'</small>':'')+'</div>';
  let h='<div class="rcard"><div class="rch"><span class="rbadge '+cls+'">'+(ok?'Build complete':(pg?'Finished with issues':'Build failed'))+'</span><div class="rlede">'+lede+'</div></div>'+
    '<div class="rst">'+tile(String(S.length),'Steps')+tile(ms?(ms/1000).toFixed(1)+' s':'n/a','Total time')+tile(kb?kb+' KB':'n/a','Page size')+tile(ais[0]||'n/a',ais.length>1?'AI used, plus '+(ais.length-1)+' more':'AI used',fo?fo+' failover'+(fo>1?'s':''):'')+'</div>';
  if(bad.length)h+='<div class="rsec"><div class="rsh"><h4>What went wrong</h4></div>'+bad.map(x=>'<div class="rit er"><div class="rlead">'+esc(ROLE[x.agent]||x.agent)+'</div><div class="rb">'+esc(friendlyErr(x.error,x.agent)||'This step did not finish.')+'</div></div>').join('')+'</div>';
  const pf=rcParse(fe&&fe.output),pb=rcParse(be&&be.output),ps=rcParse(sec&&sec.output);
  h+=rcSection('Highlights',pf,6,false);
  if(pb.items.length||pb.intro.length)h+=rcSection('Backend and database',pb,4,false);
  if(sec&&sec.output){const v=sec.checks&&sec.checks.reviewed&&typeof pzVerdict==='function'?pzVerdict(sec.checks):rcVerdict(sec.output);h+=rcSection('Security review',ps,5,true,'<span class="rbadge sm '+v[0]+'">'+v[1]+'</span>')}
  const full=[['Highlights',pf.text],['Backend and database',pb.text],['Security review',ps.text]].filter(x=>x[1]);
  if(full.length)h+='<div class="rsec"><details class="rfull"><summary><span class="o">Read the original notes</span><span class="c">Hide the original notes</span></summary><div class="rfb">'+full.map(x=>'<h5>'+x[0]+'</h5>'+fmtTx(x[1])).join('')+'</div></details></div>';
  return h+'<div class="act"><button type="button" class="mini" data-a="rb"><i class="bi bi-arrow-repeat"></i> Rebuild</button><button type="button" class="mini" data-a="vw">View</button></div></div>'}
function addReply(el,run){
  const d=document.createElement('div');d.className='rp';d.innerHTML=rcHtml(run);
  el.appendChild(d);d.querySelector('[data-a=rb]').onclick=()=>rebuild(run);d.querySelector('[data-a=vw]').onclick=()=>{showRun(run);showOut(true)}}
function drawMsg(m){const d=document.createElement('div');d._ts=m.ts;
  if(m.r==='u'){d.className='m u';d._m=m;d.innerHTML=esc(m.t)+(m.i&&m.i.length?'<div class="ui">'+m.i.map((u,k)=>{const n=imgName(u,k,m.inm);return '<figure class="uif"><img src="'+u+'" alt="'+esc(n)+'" data-name="'+esc(n)+'" data-zoom><figcaption title="'+esc(n)+'">'+esc(n)+'</figcaption></figure>'}).join('')+'</div>':m.ig?'<div class="uf"><span>'+m.ig+' image'+(m.ig>1?'s':'')+' removed to save space</span></div>':'')+(m.f&&m.f.length?'<div class="uf">'+sentFiles(m.f)+'</div>':'')+(/^(Rebuild|Regenerate): /.test(m.t)?'':'<button type="button" class="ed" aria-label="Edit message and resend"><i class="bi bi-pencil"></i> Edit</button>');return d}
  d.className='m a';
  if(m.k==='text'&&m.sid&&m.st==='generating'){d._m=m;paintChat(d,m);return d}   // a reply that is still being written on the server
  if(m.k==='text'){d._m=m;d.innerHTML=txHead(m.an)+'<div class="tx">'+fmtTx(m.t)+'</div>'+metaHtml(m.an,false);addBar(d,m);return d}
  if(m.k==='media'){fillMedia(d,m);return d}
  d.innerHTML=anHtml(m.an)+'<div class="st">'+stepsHtml(m.run.steps.map(s=>[s.agent,s.requested]),m.run.steps,-1)+'</div>';addReply(d,m.run);return d}
function showRun(run){last=run;lastReq={prompt:run.prompt,stack:run.stack,lang:$('lang').value,server:$('srv').value,css:$('css').value,frontend:$('fe').value,outage:'none'};sel=0;
  const f=[...run.steps].reverse().find(x=>x.agent==='frontend'&&x.html);
  if(f){lastHtml=f.html;setPreview(f.html);$('pv').classList.add('has')}else{setPreview('');$('pv').classList.remove('has')}
  drawPipe(run.steps);drawTl();sbar();drawInsp();if(typeof pzImpl==='function')pzImpl();pi=0;drawPkg()}   /* pzImpl is in a later script: not there yet while the page is first loading */
function openConv(c){cur=c;try{localStorage.setItem('ai_cur',c.id)}catch(e){}pend=[];pimg=[];last=null;sel=0;lastHtml='';resetOut();const m=$('msgs');m.innerHTML='';m.classList.remove('swap');void m.offsetWidth;m.classList.add('swap');
  if(!c.msgs.length)m.innerHTML='<div class="hero"><img class="hlogo" src="assets/img/asas-icon.png" alt=""><h1 class="hgreet">'+(function(){var h=new Date().getHours();return h<5?'Hey, night owl':h<12?'Good morning':h<18?'Good afternoon':'Good evening'})()+'</h1></div>';
  else c.msgs.forEach(x=>m.appendChild(drawMsg(x)));
  const runs=c.msgs.filter(x=>x.k==='run');if(runs.length)showRun(runs[runs.length-1].run);
  if(RUN&&RUN.conv===c&&!m.contains(RUN.el))m.appendChild(RUN.el);
  drawFiles();drawSide();qView();document.body.classList.remove('showside');scrollEnd();chatResume(c);if(document.readyState==='loading')addEventListener('DOMContentLoaded',()=>{if(cur!==c)return;if(runs.length)pzImpl();pipeResume(c)},{once:true});else pipeResume(c);
  if(window.OFC&&OFC.reset)OFC.reset()}   /* the Office view starts fresh for this chat: no replay, no old log */
let sideAll=false;const isMob=()=>matchMedia('(max-width:900px)').matches;
function drawSide(){const q=$('q').value.trim().toLowerCase(),l=convs.filter(c=>!q||c.title.toLowerCase().includes(q)),LIM=8,cut=!(document.body.classList.contains('sidecol')&&innerWidth>900)&&!q&&!sideAll&&l.length>LIM,show=cut?l.slice(0,LIM):l;
  $('cl').innerHTML=show.length?show.map((c,n)=>`<div class="ci ${cur&&c.id===cur.id?'on':''}" data-c="${c.id}" data-n="${n+1}" role="button" tabindex="0" title="${esc(c.title)}"><span>${esc(c.title)}</span><i data-del="${c.id}" title="Delete chat" role="button" aria-label="Delete chat"><i class="bi bi-x-lg"></i></i></div>`).join(''):'<p class="note">'+(q?'No matches.':'Your chats appear here.')+'</p>';
  const sa=$('sall');if(sa){const need=!(document.body.classList.contains('sidecol')&&innerWidth>900)&&!q&&l.length>LIM;sa.hidden=!need;sa.firstChild.textContent=sideAll?'Show less':'See all…'}}
$('xq').addEventListener('input',()=>{plq=$('xq').value.trim().toLowerCase();drawX()});
$('xq').addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();if($('xdlg').dataset.k==='plugins')searchOnline()}});
['gesturestart','gesturechange','gestureend'].forEach(g=>document.addEventListener(g,e=>e.preventDefault(),{passive:false}));
document.addEventListener('touchmove',e=>{if(e.touches.length>1)e.preventDefault()},{passive:false});
(function(){const vv=window.visualViewport;if(!vv)return;let mx=vv.height;const r=document.documentElement,dbg=/[?&]debug\b/.test(location.search)?document.body.appendChild(Object.assign(document.createElement('div'),{id:'dbg'})):null;
 function typing(){const a=document.activeElement;return !!a&&/^(TEXTAREA|INPUT)$/.test(a.tagName)}
 /* keep the latest message visible while the keyboard opens: remember if the chat was at the bottom, then re-pin it during the resize */
 let stick=false,stickUntil=0;const msgsEl=()=>document.querySelector('.msgs'),nearEnd=()=>{const m=msgsEl();return !!m&&m.scrollHeight-m.scrollTop-m.clientHeight<160};
 function pin(){const m=msgsEl();if(stick&&m&&Date.now()<stickUntil)m.scrollTo({top:m.scrollHeight,behavior:'instant'})}
 addEventListener('focusin',e=>{if(e.target&&e.target.id==='prompt'){stick=nearEnd();stickUntil=Date.now()+1500}},true);
 function fit(){const h=Math.round(vv.height),w=Math.round(vv.width);if(!typing())mx=Math.max(mx,h);
  const kb=typing()&&h<mx-120;document.body.classList.toggle('kbo',kb);
  r.style.setProperty('--vvh',h+'px');
  if(kb)r.style.setProperty('--vvw',w+'px');else r.style.removeProperty('--vvw');
  const t=Math.max(0,Math.round(vv.offsetTop));if(t>0)r.style.setProperty('--vvt',t+'px');else r.style.removeProperty('--vvt');
  pin();
  if(dbg)dbg.textContent='inner '+innerWidth+'x'+innerHeight+'\nvv '+w+'x'+h+' s'+vv.scale.toFixed(2)+'\nbody '+document.body.clientWidth+' dpr '+devicePixelRatio+' kb '+kb}
 vv.addEventListener('resize',fit);vv.addEventListener('scroll',fit);addEventListener('scroll',fit);
 addEventListener('orientationchange',()=>{setTimeout(()=>{mx=vv.height;fit()},400)});
 addEventListener('focusin',()=>setTimeout(fit,120));addEventListener('focusout',()=>setTimeout(fit,120));fit()})();
const NAV=[['plugins','Plugins','plug'],['skills','Skills','stars'],['ext','Create','magic'],['tpl','Templates','layout-text-window-reverse']];
const PLUGS=[{"id": "auth","g": "Accounts & security","icon": "person-lock","label": "Login & accounts","desc": "Register, log in, log out, password reset","spec": "user registration, login, logout and password reset with hashed passwords, sessions and CSRF protection"},
{"id": "roles","g": "Accounts & security","icon": "people","label": "Roles & permissions","desc": "Admin, staff and customer access levels","spec": "role based access control (admin, staff, customer) checked on the server for every page and action, with a roles table and one permission check helper","needs": ["auth"],"off": 1},
{"id": "twofa","g": "Accounts & security","icon": "shield-check","label": "Two-factor login","desc": "Authenticator app codes (TOTP)","spec": "optional two-factor login with a TOTP authenticator app: QR setup, 6 digit code check with a 30 second window, and 8 one-time recovery codes stored hashed","needs": ["auth"],"off": 1},
{"id": "social","g": "Accounts & security","icon": "box-arrow-in-right","label": "Google & Facebook login","desc": "Sign in with an existing account","spec": "sign in with Google and Facebook using the OAuth 2.0 authorization code flow with the state parameter checked, client id and secret in a server config file, and linking to an existing account only by verified email","needs": ["auth"],"off": 1},
{"id": "sec","g": "Accounts & security","icon": "shield-lock","label": "Security hardening","desc": "Prepared statements, rate limits, headers","spec": "prepared statements everywhere, input validation, login rate limiting and secure HTTP headers"},
{"id": "spam","g": "Accounts & security","icon": "bug","label": "Spam protection","desc": "Honeypot, rate limit, CAPTCHA","spec": "spam protection on every public form: a hidden honeypot field, a minimum fill time, per IP rate limiting, and an optional Cloudflare Turnstile or reCAPTCHA check verified on the server","off": 1},
{"id": "audit","g": "Accounts & security","icon": "journal-text","label": "Audit log","desc": "Who changed what, and when","spec": "an audit log table recording user, action, record, old and new values, IP and time for every create, update, delete and login, with a searchable admin page","needs": ["auth"],"off": 1},
{"id": "pay","g": "Store & payments","icon": "credit-card","label": "Online payments","desc": "Checkout page and payment records","spec": "a checkout flow with order and payment records and a clear payment status page"},
{"id": "stripe","g": "Store & payments","icon": "credit-card-2-front","label": "Stripe checkout","desc": "Cards through Stripe, confirmed by webhook","spec": "Stripe Checkout Session created on the server with the secret key from a config file, redirect to the hosted page, and a webhook endpoint that verifies the Stripe-Signature header (HMAC SHA256 with timestamp tolerance) before marking the order paid; store the payment intent id and ignore duplicate events","needs": ["pay"],"off": 1},
{"id": "paypal","g": "Store & payments","icon": "paypal","label": "PayPal checkout","desc": "Pay with PayPal, captured on the server","spec": "PayPal Orders v2: create the order on the server, approve in the PayPal popup, capture on the server, verify the captured amount and currency against the order, and handle the PAYMENT.CAPTURE.COMPLETED webhook with signature verification","needs": ["pay"],"off": 1},
{"id": "paymongo","g": "Store & payments","icon": "qr-code","label": "PayMongo (GCash, Maya, cards)","desc": "Philippine wallets and cards","spec": "PayMongo Checkout Sessions or payment links for GCash, Maya, GrabPay and cards (PHP cURL, secret key in a config file, amounts in centavos), and a webhook that verifies the Paymongo-Signature header before marking the order paid","needs": ["pay"],"off": 1},
{"id": "bank","g": "Store & payments","icon": "bank","label": "Manual payment & proof","desc": "Bank transfer or GCash QR with proof upload","spec": "a manual payment option for bank transfer or GCash QR: show the account details, let the customer upload a proof of payment (images only, size limited, stored outside the public folder) and an admin screen to approve or reject it","needs": ["pay"],"off": 1},
{"id": "cart","g": "Store & payments","icon": "cart3","label": "Shopping cart","desc": "Products, cart and orders","spec": "a product list, shopping cart and order history"},
{"id": "coupons","g": "Store & payments","icon": "tag","label": "Coupons & discounts","desc": "Codes with limits and expiry","spec": "coupon codes with percent or fixed amounts, minimum spend, usage limits and expiry, validated on the server when the total is computed","needs": ["cart"],"off": 1},
{"id": "invoices","g": "Store & payments","icon": "receipt","label": "Invoices & receipts","desc": "Numbered, printable, downloadable","spec": "an invoice or receipt for every paid order with a number sequence, line items, tax, a printable page and a download link for the customer","needs": ["pay"],"off": 1},
{"id": "subs","g": "Store & payments","icon": "arrow-repeat","label": "Subscriptions","desc": "Recurring plans with limits","spec": "recurring plans (monthly and yearly) with plan limits enforced on the server, upgrade, downgrade and cancel, and a grace period when a renewal payment fails","needs": ["pay","auth"],"off": 1},
{"id": "refunds","g": "Store & payments","icon": "arrow-counterclockwise","label": "Refunds","desc": "Full or partial, with history","spec": "admin refunds (full or partial) through the gateway API with a reason, status history and an option to return stock","needs": ["pay"],"off": 1},
{"id": "api","g": "API & data","icon": "braces","label": "REST API","desc": "Versioned JSON endpoints and docs","spec": "a versioned JSON REST API (/api/v1) with consistent success and error shapes, correct status codes, input validation, pagination and a short docs page","off": 1},
{"id": "apikeys","g": "API & data","icon": "key","label": "API keys & rate limits","desc": "Hashed keys, scopes, usage log","spec": "API keys generated once and stored hashed, per key scopes and rate limits (429 with Retry-After), a usage log and a page to create and revoke keys","needs": ["api"],"off": 1},
{"id": "webhooks","g": "API & data","icon": "broadcast","label": "Outgoing webhooks","desc": "Signed, retried, with a delivery log","spec": "outgoing webhooks: admins register URLs and events, each delivery is signed with an HMAC header, retried with backoff and shown in a delivery log with a resend button","off": 1},
{"id": "extapi","g": "API & data","icon": "cloud-arrow-down","label": "External API connector","desc": "Hidden key, cache, friendly errors","spec": "a server-side connector for third-party APIs: the key stays on the server, responses are cached for a few minutes, timeouts and rate limits are handled, and the page shows a friendly message when the API is down","off": 1},
{"id": "csv","g": "API & data","icon": "file-earmark-spreadsheet","label": "Import & export","desc": "CSV with preview and error report","spec": "CSV import with a preview, column mapping, row validation and an error report, and CSV export of every table with the current filters","off": 1},
{"id": "upload","g": "API & data","icon": "cloud-upload","label": "File uploads","desc": "Safe uploads with progress","spec": "safe file uploads: check size and real MIME type, allow-list extensions, random file names, store outside the public folder, serve through a script that checks permission, with drag and drop and progress","off": 1},
{"id": "search","g": "API & data","icon": "funnel","label": "Search & filters","desc": "Server-side search, sort, pagination","spec": "search with filters, sorting and pagination on the server (prepared statements), highlighted matches and a friendly empty state","off": 1},
{"id": "realtime","g": "API & data","icon": "bell","label": "Live notifications","desc": "Bell with unread count","spec": "live notifications with Server-Sent Events (fallback to polling every 15 seconds), a bell with an unread count and a list that can be marked as read","off": 1},
{"id": "mail","g": "Messaging","icon": "envelope-at","label": "Email notifications","desc": "SMTP emails with templates and log","spec": "email notifications through SMTP with PHPMailer (host, port and password in a config file), HTML and plain text versions, one template per message and a send log","off": 1},
{"id": "sms","g": "Messaging","icon": "chat-left-text","label": "SMS alerts","desc": "Order and booking updates by SMS","spec": "SMS alerts through an SMS gateway API (such as Semaphore or Twilio) for order and booking updates, with the API key on the server and a send log","off": 1},
{"id": "msgbtn","g": "Messaging","icon": "messenger","label": "Messenger & WhatsApp button","desc": "Floating contact button with a prefilled message","spec": "a floating Messenger and WhatsApp contact button with a prefilled message, placed so it does not cover the main buttons on phones","off": 1},
{"id": "admin","g": "Site & growth","icon": "speedometer2","label": "Admin dashboard","desc": "Protected panel to manage the site content","spec": "a login-protected admin dashboard with tables to add, edit and delete the site content"},
{"id": "form","g": "Site & growth","icon": "envelope-paper-heart","label": "Contact & booking form","desc": "Validated form saved to the database","spec": "a validated contact or booking form that saves to the database and shows a confirmation"},
{"id": "seo","g": "Site & growth","icon": "search","label": "SEO & sharing tags","desc": "Meta tags, sitemap, social previews","spec": "SEO meta tags, Open Graph tags, a sitemap.xml and semantic headings"},
{"id": "dark","g": "Site & growth","icon": "moon-stars","label": "Dark mode","desc": "Light and dark theme switch","spec": "a light and dark theme toggle that remembers the visitor choice"},
{"id": "lang","g": "Site & growth","icon": "translate","label": "Multi-language","desc": "Language switcher for the pages","spec": "a language switcher with all page text kept in one translation file"},
{"id": "chat","g": "Site & growth","icon": "robot","label": "Chat assistant widget","desc": "Floating help chat on every page","spec": "a floating chat assistant widget that is usable on phones and does not cover the main buttons"},
{"id": "stats","g": "Site & growth","icon": "graph-up","label": "Analytics dashboard","desc": "Charts of visits and activity","spec": "a dashboard with simple charts of visits and activity"},
{"id": "pwa","g": "Site & growth","icon": "phone","label": "Installable app (PWA)","desc": "Manifest, icons, offline page","spec": "a web app manifest, icons and a service worker that caches the shell so the site is installable and shows an offline page","off": 1},
{"id": "cookies","g": "Site & growth","icon": "cookie","label": "Cookie & privacy notice","desc": "Consent banner and privacy page","spec": "a cookie consent banner that blocks optional scripts until accepted, remembers the choice and links to a privacy policy page","off": 1},
{"id": "maps","g": "Site & growth","icon": "geo-alt","label": "Map & location","desc": "Embedded map, directions, hours","spec": "an embedded OpenStreetMap with the business location, a directions link and opening hours","off": 1}];
const EXTS=[['auto','Auto','magic','Let AI decide: build, refine, answer or create'],['chat','Chat','chat-dots','Quick answers and conversation, no analyzing step'],['website','Website','window','Build a full website or app'],['image','Image','image','Generate a picture from a description'],['logo','Logo','patch-check','Design a brand logo'],['banner','Banner','aspect-ratio','Wide banner or hero artwork'],['video','Video','camera-video','Storyboard and prompt for a video'],['other','Other','chat-square-text','Anything else, written output']];
const TPLS=[
 {g:'Starter',icon:'shop',t:'Business landing page',d:'Hero, services, pricing, contact',p:'Build a modern business landing page with a hero, services, pricing, testimonials and a contact form. Mobile first.'},
 {g:'Starter',icon:'person-badge',t:'Portfolio website',d:'Projects, about, resume, contact',p:'Build a personal portfolio website with an about section, project gallery, resume download and contact form.'},
 {g:'Starter',icon:'calendar-check',t:'Booking & scheduling',d:'Pick a date and time, admin approval',p:'Build a booking and scheduling system where visitors pick a date and time slot and an admin approves or declines the request.'},
 {g:'Starter',icon:'cart3',t:'Online store',d:'Products, cart, checkout, orders',p:'Build an online store with product pages, a cart, checkout and an admin page for products and orders.'},
 {g:'Starter',icon:'speedometer2',t:'Admin dashboard',d:'Login, tables, charts',p:'Build an admin dashboard with login, a sidebar, data tables with search and charts, working well on phones.'},
 {g:'Starter',icon:'cup-hot',t:'Restaurant menu & reservations',d:'Menu, photos, table booking',p:'Build a restaurant website with a menu, photo gallery, table reservation form and location map.'},
 {g:'Starter',icon:'newspaper',t:'Blog or news site',d:'Posts, categories, admin editor',p:'Build a blog with categories, a post page, search and an admin editor to write and publish posts.'},
 {g:'Starter',icon:'chat-dots',t:'Customer support chat',d:'Help widget with admin inbox',p:'Build a customer support chat widget for a website with an admin inbox to read and reply to messages.'}];
const PAYSAFE=' Payments: the gateway secret key lives only in a server config file (never in the page), amounts are integers in the smallest unit (centavos), the order is marked paid ONLY by the gateway webhook after verifying its signature (never by the redirect), webhooks are idempotent, and there is a sandbox/test mode switch with clear placeholders for the keys.';
const TPLS_PRO=[
 {g:'Payments & API',icon:'credit-card-2-front',t:'Store with payment gateway',d:'Cart, Stripe / PayPal / PayMongo, webhook orders',p:'Build an online store with product pages, a cart and a checkout that pays through a gateway (Stripe, PayPal or PayMongo with GCash and cards, chosen in one config file). Include order statuses (pending, paid, failed, refunded), an order confirmation page, email receipt text and an admin page for products and orders with a refund button.'+PAYSAFE},
 {g:'Payments & API',icon:'arrow-repeat',t:'Subscription & membership site',d:'Plans, recurring billing, member area',p:'Build a membership website with three plans (monthly and yearly), a pricing page, sign up and login, a gateway-hosted checkout for recurring billing, a member area that unlocks content by plan, a billing page to change or cancel the plan, and an admin view of members, plan status and failed payments.'+PAYSAFE},
 {g:'Payments & API',icon:'heart',t:'Donation & fundraising page',d:'Goal bar, one-time or monthly, receipts',p:'Build a donation page with a goal progress bar, preset and custom amounts, one-time or monthly giving, an optional message, a public donor wall that can hide names, a thank-you page with a receipt and an admin page with totals, a chart and a CSV export.'+PAYSAFE},
 {g:'Payments & API',icon:'receipt',t:'Invoicing & payment links',d:'Invoices, pay online, status, PDF',p:'Build an invoicing system: clients, invoices with line items, tax and discount, a unique payment link per invoice, online payment, status (draft, sent, paid, overdue), automatic overdue marking, a printable invoice page and a dashboard of unpaid and paid totals.'+PAYSAFE},
 {g:'Payments & API',icon:'ticket-perforated',t:'Event tickets with QR check-in',d:'Pay, get a QR ticket, scan at the door',p:'Build an event ticketing site with ticket types and limited stock, payment, a ticket page with a unique QR code, a ticket email text, and an organizer page with a scanner screen that validates a ticket once, shows attendee counts and exports the guest list.'+PAYSAFE},
 {g:'Payments & API',icon:'calendar2-check',t:'Booking with deposit payment',d:'Pick a slot, pay a deposit, admin approval',p:'Build a booking system where visitors choose a service, date and time slot, pay a deposit, and receive a confirmation. Include a cancellation policy with automatic refund rules, reminders text, an admin calendar and the remaining balance shown on each booking.'+PAYSAFE},
 {g:'Payments & API',icon:'download',t:'Digital downloads store',d:'Pay, then get a protected download link',p:'Build a store for digital products (ebooks, templates, software) with licence keys, a download link that is signed, expires after 24 hours and is limited to 5 downloads, an order history for the customer, and an admin page for files, orders and refunds.'+PAYSAFE},
 {g:'Payments & API',icon:'wallet2',t:'Wallet & credit top-up',d:'Top up by GCash/card, spend credits, ledger',p:'Build a prepaid wallet: users top up credits through a gateway (GCash, Maya or card), spend credits on services, see a ledger of every movement, and admins can adjust balances with a reason. Use a double-entry style ledger so the balance is always the sum of entries and can never go negative.'+PAYSAFE},
 {g:'Payments & API',icon:'key',t:'REST API with developer dashboard',d:'API keys, rate limits, docs, usage chart',p:'Build a small REST API (JSON) with a developer dashboard: sign up, create and revoke API keys (stored hashed, shown once), per-key rate limits, request logs, a usage chart, interactive API docs with copyable curl examples and consistent error responses. Include versioned routes (/v1) and pagination.'},
 {g:'Payments & API',icon:'broadcast',t:'Webhook receiver & event log',d:'Verify signatures, retry, replay events',p:'Build a webhook receiver and monitor: endpoints per provider, HMAC signature verification with a timestamp tolerance, an event log with payload viewer, status (received, processed, failed), automatic retries with backoff, a manual replay button and duplicate detection by event id.'},
 {g:'Payments & API',icon:'cloud-sun',t:'Live data dashboard (public API)',d:'Weather, currency or crypto with caching',p:'Build a live data dashboard that reads a public API (weather, exchange rates or crypto prices) through a server-side proxy that hides the API key, caches responses for a few minutes, handles rate limits and errors with a friendly message, and shows charts, a refresh button and a last-updated time.'},
 {g:'Payments & API',icon:'rocket-takeoff',t:'SaaS starter: auth, plans, billing',d:'Sign up, plan limits, billing page, admin',p:'Build a SaaS starter: landing page, sign up and login with email verification text, password reset, a workspace dashboard, plan limits (free, pro, business) enforced on the server, a billing page with upgrade and cancel, invoices list and an admin console with users, plans and revenue summary.'+PAYSAFE}];
TPLS.push(...TPLS_PRO);
function drawMode(){const b=$('catbtn');if(!b)return;const c=CATS.find(x=>x[0]===cat)||CATS[0];b.innerHTML='<i class="bi bi-'+c[2]+'"></i><span>'+c[1]+'</span><i class="bi bi-chevron-down"></i>'}
const CMN=$('cmenu');
function cmClose(){if(CMN.hidden)return;CMN.hidden=true;$('catbtn').setAttribute('aria-expanded','false')}
function cmOpen(){amClose();CMN.innerHTML=CATS.map(([k,l,i])=>`<button type="button" class="ami" role="menuitem" data-cm="${k}"><i class="bi bi-${i}"></i><span>${l}</span>${k===cat?'<i class="bi bi-check-lg ck"></i>':''}</button>`).join('');const r=$('catbtn').getBoundingClientRect();CMN.hidden=false;CMN.style.left=Math.max(10,Math.min(r.left,innerWidth-CMN.offsetWidth-10))+'px';CMN.style.bottom=(innerHeight-r.top+10)+'px';$('catbtn').setAttribute('aria-expanded','true')}
$('catbtn').onclick=e=>{e.stopPropagation();CMN.hidden?cmOpen():cmClose()};
document.addEventListener('click',e=>{if(!CMN.hidden&&!e.target.closest('#cmenu'))cmClose()});
document.addEventListener('keydown',e=>{if(e.key==='Escape')cmClose()});addEventListener('resize',cmClose);
CMN.addEventListener('click',e=>{const b=e.target.closest('[data-cm]');if(!b)return;cat=b.dataset.cm;try{localStorage.setItem('tri_cat',cat)}catch(x){}cmClose();drawCats();$('prompt').focus()});
$('sugg').addEventListener('click',e=>{const b=e.target.closest('[data-sg]');if(!b)return;const k=b.dataset.sg;if(k==='tpl'){openX('tpl');return}cat=k;try{localStorage.setItem('tri_cat',cat)}catch(x){}drawCats();$('prompt').focus()});
const escH=s=>String(s).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
let CPL=[];try{CPL=(JSON.parse(localStorage.getItem('ai_plugins_custom')||'[]')||[]).filter(c=>c&&typeof c.id==='string'&&typeof c.label==='string'&&typeof c.spec==='string')}catch(e){}
CPL.forEach(c=>{c.custom=1;PLUGS.push(c)});
function saveCPL(){try{localStorage.setItem('ai_plugins_custom',JSON.stringify(CPL))}catch(x){}}
function savePLG(){try{localStorage.setItem('ai_plugins',JSON.stringify(PLG))}catch(x){}}
let plq='',ONL=[];
let PLG=PLUGS.filter(p=>!p.off).map(p=>p.id);try{const sv=localStorage.getItem('ai_plugins');if(sv!==null)PLG=JSON.parse(sv)||[]}catch(e){}
function plugText(){const on=PLUGS.filter(p=>PLG.includes(p.id));if(!on.length)return'';let n=0,o=[],cut=0;
 on.forEach(p=>{const l='- '+p.label+': '+p.spec;if(n+l.length>PLUG_MAX){cut++;return}n+=l.length;o.push(l)});
 return'\n\nAlso include these plugins in the build:\n'+o.join('\n')+(cut?'\n(Skipped '+cut+' more plugin'+(cut>1?'s':'')+': too many switched on at once.)':'')}
const PLUG_MAX=2600;
/* every plugin a plugin needs, followed through the chain (a needs b needs c) */
function plugNeeds(id,seen=new Set()){const p=PLUGS.find(x=>x.id===id);if(!p||seen.has(id))return[];seen.add(id);return(p.needs||[]).flatMap(n=>[n,...plugNeeds(n,seen)])}
function plugSize(){return PLUGS.filter(p=>PLG.includes(p.id)).reduce((n,p)=>n+p.spec.length+p.label.length+4,0)}
function drawNav(){const n=$('snav');if(!n)return;n.innerHTML=NAV.map(([k,l,i])=>`<button type="button" class="sn" data-sn="${k}"><i class="bi bi-${i}"></i><span>${l}</span>${k==='plugins'&&PLG.length?'<em class="nb">'+PLG.length+' on</em>':''}${k==='skills'&&typeof SKL_ON==='function'&&SKL_ON().length?'<em class="nb">'+SKL_ON().length+' on</em>':''}</button>`).join('')+'<button type="button" class="sn snt" id="snTheme"></button>';themeNav()}
function themeNav(){const b=$('snTheme');if(b)b.innerHTML=th==='light'?'<i class="bi bi-moon-stars"></i><span>Dark mode</span>':'<i class="bi bi-brightness-high"></i><span>Light mode</span>'}
function renderOnline(err){const o=$('xres');if(!ONL.length){o.innerHTML='<p class="note">'+escH(err||'No packages found. Try another word.')+'</p>';return}
 o.innerHTML='<p class="note">Online results. Tap Add to switch one on for every build.</p>'+ONL.map((r,i)=>{const id='c_'+r.src+'_'+r.name.replace(/[^a-z0-9]+/gi,'_'),has=PLUGS.some(p=>p.id===id);return `<div class="xi xr"><i class="bi bi-box-seam"></i><span><b>${escH(r.name)}<em class="bd">${escH(r.src)}</em></b><small>${escH(r.desc||'No description')}</small><a href="${escH(r.url)}" target="_blank" rel="noopener noreferrer">View page</a></span><button type="button" class="xadd" data-xadd="${i}"${has?' disabled':''}>${has?'Added':'Add'}</button></div>`}).join('')}
async function searchOnline(){const q=$('xq').value.trim();if(q.length<2){toast('Type at least 2 letters');return}
 $('xres').innerHTML='<p class="note">Searching Packagist and npm…</p>';
 try{const r=await fetch('?api=plugin_search',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF':CSRF},body:JSON.stringify({q})});const j=await r.json();ONL=Array.isArray(j.results)?j.results:[];renderOnline(j.error)}catch(x){ONL=[];renderOnline('Could not search right now. Check your connection and try again.')}}
function addOnline(i){const r=ONL[i];if(!r)return;const id='c_'+r.src+'_'+r.name.replace(/[^a-z0-9]+/gi,'_');if(PLUGS.some(p=>p.id===id))return;
 const pm=r.src==='Packagist'?'composer':'npm',c={id,icon:'box-seam',label:r.name,desc:r.desc||('Package from '+r.src),custom:1,spec:'the '+r.src+' package "'+r.name+'" ('+(r.desc||'no description')+'), installed with '+pm+' and wired in with a small working example'};
 PLUGS.push(c);CPL.push(c);PLG.push(id);saveCPL();savePLG();renderOnline();drawX();drawNav();toast('Plugin added and switched on')}
function delCustom(id){const i=PLUGS.findIndex(p=>p.id===id&&p.custom);if(i<0)return;PLUGS.splice(i,1);CPL=CPL.filter(c=>c.id!==id);PLG=PLG.filter(x=>x!==id);saveCPL();savePLG();if(ONL.length)renderOnline();drawX();drawNav()}
function openX(kind){const T={plugins:['Plugins','Switch on features. They are added to every website build and change request.'],skills:['Skills','Switch on skills. Their instructions are merged into one prompt for whichever AI answers, including an AI that takes over after a failure.'],ext:['What to create','Choose what AI Lab creates next.'],tpl:['Templates','Tap one to fill the message box, then edit it or send.']}[kind];$('xt').textContent=T[0];$('xnote').textContent=T[1];$('xdlg').dataset.k=kind;plq='';ONL=[];$('xq').value='';$('xres').innerHTML='';$('xsearch').hidden=kind!=='plugins'&&kind!=='skills'&&kind!=='tpl';{const sb=$('xsbtn'),qi=$('xq'),loc=kind==='skills'||kind==='tpl';if(sb)sb.hidden=loc;if(qi)qi.placeholder=kind==='skills'?'Search skills':kind==='tpl'?'Search templates':'Search plugins, or find packages online'}drawX();if(!$('xdlg').open)$('xdlg').showModal()}
function tplHtml(){const q=(plq||'').trim(),m=[];let last='',o='';
 TPLS.forEach((t,n)=>{if(q&&!(t.t+' '+t.d+' '+(t.g||'')).toLowerCase().includes(q))return;
  if(t.g&&t.g!==last){last=t.g;o+='<div class="tplh">'+escH(t.g)+'</div>'}
  o+=`<button type="button" class="xi" data-xt="${n}"><i class="bi bi-${t.icon}"></i><span><b>${t.t}</b><small>${t.d}</small></span><i class="bi bi-chevron-right ck" style="color:var(--mut)"></i></button>`});
 return o||'<p class="note">No templates match "'+escH(q)+'".</p>'}
const PLGROUPS=['Accounts & security','Store & payments','API & data','Messaging','Site & growth'];
function plugHtml(){const q=(plq||'').trim(),L=PLUGS,nm=id=>(PLUGS.find(x=>x.id===id)||{}).label||id,nOn=L.filter(p=>PLG.includes(p.id)).length,all=nOn===L.length,big=plugSize()>PLUG_MAX;
 const bar=`<div class="skbar"><span><b>${nOn}</b> of ${L.length} switched on${big?' · <span class="plwarn">too many for one build, the last ones are skipped</span>':''}</span><button type="button" class="skall" data-xall="${all?'off':'on'}"><i class="bi bi-${all?'toggle-off':'toggle-on'}"></i>${all?'Turn all off':'Turn all on'}</button></div>`;
 const card=p=>{const on=PLG.includes(p.id),nd=(p.needs||[]).map(nm);return`<div class="skc${on?' on':''}"><button type="button" class="xi sk${on?' on':''}" data-xp="${escH(p.id)}" role="switch" aria-checked="${on}"><i class="skic bi bi-${escH(p.icon)}"></i><span><b>${escH(p.label)}</b><small>${escH(p.desc)}</small>${nd.length?`<span class="skm"><em>Also switches on: ${nd.map(escH).join(', ')}</em></span>`:''}</span>${p.custom?`<span class="xdel" role="button" aria-label="Remove plugin" data-xdel="${escH(p.id)}"><i class="bi bi-trash"></i></span>`:''}<em class="sw"></em></button></div>`};
 const gs=[...new Set([...PLGROUPS,...L.map(p=>p.g||'Added online')])];let body='';
 gs.forEach(g=>{const m=L.filter(p=>(p.g||'Added online')===g),sh=m.filter(p=>!q||(p.label+' '+p.desc+' '+g).toLowerCase().includes(q));if(!sh.length)return;const on=m.filter(p=>PLG.includes(p.id)).length,ag=on===m.length;
  body+=`<section class="skg"><div class="skgh"><h4>${escH(g)}</h4><span>${on}/${m.length} on</span><button type="button" data-xpg="${escH(g)}" data-v="${ag?'off':'on'}">${ag?'Turn off':'Turn on'}</button></div>${sh.map(card).join('')}</section>`});
 return bar+(body||'<p class="note">No installed plugin matches. Tap Online to search the web.</p>')}
function drawX(){const k=$('xdlg').dataset.k;$('xl').innerHTML=k==='plugins'?plugHtml():
  k==='skills'?skillsHtml():
  k==='ext'?EXTS.map(([c,l,i,d])=>`<button type="button" class="xi${c===cat?' on':''}" data-xe="${c}"><i class="bi bi-${i}"></i><span><b>${l}</b><small>${d}</small></span>${c===cat?'<i class="bi bi-check-lg ck"></i>':''}</button>`).join(''):
  tplHtml()}
/* Sent message: ONE card per upload, the same as in the composer. A zip is one ZIP card (its files are counted, not listed). */
function sentFiles(names){const files=(cur&&cur.files)||[],zips=new Map(),rows=[];
 for(const n of names){const m=/^(.+?\.zip)(?: \(file list\)|\/.+)$/i.exec(n);
  if(m){let z=zips.get(m[1]);if(!z){z={name:m[1],n:0};zips.set(m[1],z);rows.push({z})}if(!/ \(file list\)$/.test(n))z.n++}
  else rows.push({f:n})}
 return rows.map(r=>{if(r.z)return `<div class="fa"><span class="fc" role="button" tabindex="0" data-fpz="${esc(r.z.name)}" title="${esc(r.z.name)}: click to see the files" aria-label="${esc(r.z.name)}, show contents"><b class="fx">ZIP</b></span>${capHtml(r.z.name,r.z.n?r.z.n+' file'+(r.z.n===1?'':'s'):'file list')}</div>`;
  const f=files.find(x=>x.name===r.f),e=fext(r.f);
  return `<div class="fa"><span class="fc" role="button" tabindex="0" data-fp="${esc(r.f)}" title="${esc(r.f)}: click to preview" aria-label="${esc(r.f)}, preview"><b class="fx${e.length>4?' l':''}">${esc(e)}</b></span>${capHtml(r.f,f?fsz(byteLen(f.text))+' · '+lineCount(f.text)+' lines':'File')}</div>`}).join('')}
/* ---- attachment cards: a square tile plus its name and details underneath ---- */
var IMGMETA=new Map();   // data URL -> {name,size,w,h} of the original picture (kept while this page is open)
function fsz(b){return b<1024?b+' B':b<1048576?(b/1024).toFixed(b<10240?1:0)+' KB':(b/1048576).toFixed(1)+' MB'}
function imgName(u,i,saved){return (saved&&saved[i])||(IMGMETA.get(u)||{}).name||'Image '+(i+1)}
function nameHtml(n){const m=/^(.+?)(\.[a-z0-9]{1,8})$/i.exec(n);return m?`<span class="b">${esc(m[1])}</span><span class="e">${esc(m[2])}</span>`:`<span class="b">${esc(n)}</span>`}
function capHtml(n,meta){return `<span class="fcap"><b class="fnm" title="${esc(n)}">${nameHtml(n)}</b><small>${esc(meta)}</small></span>`}
function lineCount(t){return (t.match(/\n/g)||[]).length+1}
function byteLen(t){return new Blob([t]).size}
function IMGCHIPS(){return pimg.map((u,i)=>{const m=IMGMETA.get(u),n=imgName(u,i),meta=m&&m.w?m.w+'×'+m.h+' · '+fsz(m.size||Math.round(u.length*.75)):'Image · '+fsz(Math.round(u.length*.75));
 return `<div class="fa"><span class="ft"><img src="${u}" alt="${esc(n)}" data-name="${esc(n)}" data-zoom><button type="button" data-ri="${i}" aria-label="Remove ${esc(n)}"><i class="bi bi-x-lg"></i></button></span>${capHtml(n,meta)}</div>`}).join('')}
/* click a file tile to read what the AI will receive */
function previewFile(name,zip){const fs=(cur&&cur.files)||[];let body,meta,ext;
 if(zip){const mem=fs.filter(x=>x.name.startsWith(name+'/')),lst=fs.find(x=>x.name===name+' (file list)');
  body=mem.length?mem.map(x=>x.name.slice(name.length+1)+'   ('+kfmt(x.text.length)+' chars)').join('\n'):(lst?lst.text:'');meta=mem.length+' file'+(mem.length===1?'':'s')+' read from this zip';ext='ZIP'}
 else{const f=fs.find(x=>x.name===name);if(!f)return;const cut=f.text.length>8000;body=f.text.slice(0,8000)+(cut?'\n\n... '+kfmt(f.text.length-8000)+' more chars are sent but not shown here':'');
  meta=fsz(byteLen(f.text))+' · '+lineCount(f.text)+' lines · '+kfmt(f.text.length)+' chars';ext=fext(name)}
 const d=document.createElement('div');d.className='fpv';d.setAttribute('role','dialog');d.setAttribute('aria-modal','true');d.setAttribute('aria-label',name);
 d.innerHTML=`<div class="fpv-c"><div class="fpv-h"><span class="fx2">${esc(ext)}</span><div><b title="${esc(name)}">${esc(name)}</b><small>${esc(meta)}</small></div><button type="button" class="iconbtn" aria-label="Close"><i class="bi bi-x-lg"></i></button></div><pre></pre></div>`;
 d.querySelector('pre').textContent=body||'(empty)';const x=()=>{d.remove();removeEventListener('keydown',k)},k=e=>{if(e.key==='Escape')x()};
 d.onclick=e=>{if(e.target===d||e.target.closest('.iconbtn'))x()};addEventListener('keydown',k);document.body.appendChild(d);d.querySelector('.iconbtn').focus()}
addEventListener('keydown',e=>{if((e.key==='Enter'||e.key===' ')&&e.target.matches&&e.target.matches('.fc[data-fp],.fc[data-fpz]')){e.preventDefault();e.target.click()}});
function zoomImg(src,name){const d=document.createElement('div');d.className='lb';d.innerHTML='<img alt="Attached image, enlarged"><div class="lbc"></div>';d.firstChild.src=src;const m=IMGMETA.get(src);d.lastChild.textContent=(name||(m&&m.name)||'')+(m&&m.w?'  ·  '+m.w+'×'+m.h:'');const x=()=>{d.remove();removeEventListener('keydown',k)},k=e=>{if(e.key==='Escape')x()};d.onclick=x;addEventListener('keydown',k);document.body.appendChild(d)}
function shrink(f){return new Promise((ok,no)=>{const u=URL.createObjectURL(f),im=new Image();im.onload=()=>{URL.revokeObjectURL(u);const M=960,r=Math.min(1,M/Math.max(im.width,im.height)),w=Math.max(1,Math.round(im.width*r)),h=Math.max(1,Math.round(im.height*r)),c=document.createElement('canvas');c.width=w;c.height=h;const x=c.getContext('2d');let o='';
  if(/^image\/(png|webp|gif|svg)/.test(f.type)){x.drawImage(im,0,0,w,h);o=c.toDataURL('image/png');if(o.length>350000)o=''}
  if(!o){x.fillStyle='#fff';x.fillRect(0,0,w,h);x.drawImage(im,0,0,w,h);o=c.toDataURL('image/jpeg',.75)}IMGMETA.set(o,{name:f.name||'',size:f.size||0,w:im.width,h:im.height});ok(o)};im.onerror=()=>{URL.revokeObjectURL(u);no()};im.src=u})}
async function addImages(list){for(const f of list){if(pimg.length>=4){toast('Up to 4 images per message');break}
  if(f.size>12e6){toast((f.name||'Image')+' is over 12 MB');continue}
  try{pimg.push(await shrink(f))}catch(e){toast((f.name||'Image')+': could not read this image')}}drawFiles();syncBtn();$('prompt').focus()}
function kfmt(n){return n>999?(n/1000).toFixed(1)+'k':String(n)}
/* the extension shown in the middle of an attached file's square tile: SQL, TXT, JSON ... (FILE when there is none) */
function fext(n){const m=/\.([a-z0-9]{1,8})$/i.exec(String(n||'').replace(/ \(file list\)$/i,''));return m?m[1].toUpperCase():'FILE'}
function drawFiles(){const pending=cur&&cur.files?cur.files.filter(f=>pend.includes(f.name)):[],zips=new Map(),rows=[];
 for(const f of pending){const m=/^(.+?\.zip)(?: \(file list\)|\/.+)$/i.exec(f.name);
  if(m){let z=zips.get(m[1]);if(!z){z={name:m[1],n:0,len:0,b:0};zips.set(m[1],z);rows.push({z})}if(!/ \(file list\)$/.test(f.name))z.n++;z.len+=f.text.length;z.b+=byteLen(f.text)}
  else rows.push({f})}
 $('fchips').innerHTML=IMGCHIPS()+rows.map(r=>r.z
  ?`<div class="fa"><span class="fc" role="button" tabindex="0" data-fpz="${esc(r.z.name)}" title="${esc(r.z.name)}: click to see the files" aria-label="${esc(r.z.name)}, show contents"><b class="fx">ZIP</b><button type="button" data-rmz="${esc(r.z.name)}" aria-label="Remove ${esc(r.z.name)}"><i class="bi bi-x-lg"></i></button></span>${capHtml(r.z.name,r.z.n+' file'+(r.z.n===1?'':'s')+' · '+fsz(r.z.b))}</div>`
  :`<div class="fa"><span class="fc" role="button" tabindex="0" data-fp="${esc(r.f.name)}" title="${esc(r.f.name)}: click to preview" aria-label="${esc(r.f.name)}, preview"><b class="fx${fext(r.f.name).length>4?' l':''}">${esc(fext(r.f.name))}</b><button type="button" data-rm="${esc(r.f.name)}" aria-label="Remove ${esc(r.f.name)}"><i class="bi bi-x-lg"></i></button></span>${capHtml(r.f.name,fsz(byteLen(r.f.text))+' · '+lineCount(r.f.text)+' lines')}</div>`).join('');try{syncBtn()}catch(e){}}
/* files */
async function readZip(f){
  const buf=new Uint8Array(await f.arrayBuffer()),dv=new DataView(buf.buffer),dec=new TextDecoder('utf-8'),out=[],list=[];
  let e=-1;for(let i=buf.length-22;i>=Math.max(0,buf.length-65600);i--){if(dv.getUint32(i,true)===0x06054b50){e=i;break}}
  if(e<0)throw new Error('not a zip');
  let n=dv.getUint16(e+10,true),p=dv.getUint32(e+16,true);
  for(let k=0;k<n&&p+46<=buf.length&&dv.getUint32(p,true)===0x02014b50;k++){
    const fl=dv.getUint16(p+8,true),me=dv.getUint16(p+10,true),cs=dv.getUint32(p+20,true),us=dv.getUint32(p+24,true),nl=dv.getUint16(p+28,true),el=dv.getUint16(p+30,true),cl=dv.getUint16(p+32,true),lo=dv.getUint32(p+42,true);
    const nm=dec.decode(buf.subarray(p+46,p+46+nl));p+=46+nl+el+cl;
    if(nm.endsWith('/'))continue;
    list.push(nm+' ('+us+' bytes)');
    if(/(^|\/)(__MACOSX|\.git|node_modules)\//.test(nm)||(fl&1))continue;
    try{
      const ds=lo+30+dv.getUint16(lo+26,true)+dv.getUint16(lo+28,true);let data=buf.subarray(ds,ds+cs);
      if(me===8){const r=new Response(new Blob([data]).stream().pipeThrough(new DecompressionStream('deflate-raw')));data=new Uint8Array(await r.arrayBuffer())}
      else if(me!==0)continue;
      const t=dec.decode(data);if(/\u0000/.test(t.slice(0,3000)))continue;
      out.push({name:f.name+'/'+nm,text:t})}catch(x){}}
  out.unshift({name:f.name+' (file list)',text:list.join('\n')});return out}
