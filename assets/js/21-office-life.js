/* Office life: every AI model (Gemini, Groq, Claude, ChatGPT, Ollama, ...) is a person with a chair of its own, and it stays in that chair.
   It works from there (whatever stage it is given), answers your chat from there, and shows idle when it has nothing to do.
   It only gets up and walks when two AI models really have to work together:
     - failover: the AI that could not do the job says so, the AI that takes over walks to its desk, then carries the work back to its own chair;
     - a second AI improving a first draft: the first AI carries the draft over to it;
     - an error: the nearest free AI walks over to look.
   When the talk is over, everybody walks back and sits down. It reads the steps that 20-office.js takes from the Pipeline panel. */
(()=>{
const O=window.OFC;if(!O)return;
const {S,Z,W,D,OX,OY,bx,head,frontY,frontX,AG,OBS,SPOTS,layer,card,nameOf,short}=O;
const SPEED=1.35,G=.25,NX=Math.ceil(W/G),NY=Math.ceil(D/G),NS=NX*NY;
const f1=n=>n.toFixed(1),rand=(a,b)=>a+Math.random()*(b-a);
const behind=(a,b)=>a[2]<=b[0]||a[3]<=b[1];
const esc=t=>String(t).replace(/&/g,'&amp;').replace(/</g,'&lt;');

/* ---------- walkable floor and path finding (straight lines preferred, so people walk along the aisles) ---------- */
const blocked=new Uint8Array(NS);
const cell=(x,y)=>[Math.max(0,Math.min(NX-1,Math.floor(x/G))),Math.max(0,Math.min(NY-1,Math.floor(y/G)))];
const snap=(x,y)=>{const[i,j]=cell(x,y);return[(i+.5)*G,(j+.5)*G]};
const isFree=(x,y)=>{const[i,j]=cell(x,y);return !blocked[j*NX+i]};
(function grid(){const m=.35,inf=.2;
  for(let j=0;j<NY;j++)for(let i=0;i<NX;i++){const x=(i+.5)*G,y=(j+.5)*G;if(x<m||y<m||x>W-m||y>D-m)blocked[j*NX+i]=1}
  OBS.forEach(b=>{for(let j=0;j<NY;j++)for(let i=0;i<NX;i++){const x=(i+.5)*G,y=(j+.5)*G;if(x>b[0]-inf&&x<b[2]+inf&&y>b[1]-inf&&y<b[3]+inf)blocked[j*NX+i]=1}})})();
function path(sx,sy,tx,ty){
  const[si,sj]=cell(sx,sy),[ti,tj]=cell(tx,ty),T=tj*NX+ti,dist=new Float32Array(NS*4).fill(1e9),prev=new Int32Array(NS*4).fill(-1),heap=[];
  const push=(c,s)=>{heap.push([c,s]);let k=heap.length-1;while(k>0){const p=(k-1)>>1;if(heap[p][0]<=heap[k][0])break;[heap[p],heap[k]]=[heap[k],heap[p]];k=p}};
  const pop=()=>{const top=heap[0],last=heap.pop();if(heap.length){heap[0]=last;let k=0;for(;;){const l=2*k+1,r=l+1;let m=k;if(l<heap.length&&heap[l][0]<heap[m][0])m=l;if(r<heap.length&&heap[r][0]<heap[m][0])m=r;if(m===k)break;[heap[m],heap[k]]=[heap[k],heap[m]];k=m}}return top};
  const s0=sj*NX+si;for(let d=0;d<4;d++){dist[s0*4+d]=0;push(0,s0*4+d)}
  const DX=[1,-1,0,0],DY=[0,0,1,-1];let end=-1;
  while(heap.length){const[c,s]=pop();if(c>dist[s])continue;const cl=s>>2,d=s&3;if(cl===T){end=s;break}
    const ci=cl%NX,cj=(cl/NX)|0;
    for(let nd=0;nd<4;nd++){const ni=ci+DX[nd],nj=cj+DY[nd];if(ni<0||nj<0||ni>=NX||nj>=NY)continue;const nc=nj*NX+ni;if(blocked[nc]&&nc!==T)continue;
      const cost=c+1+(nd!==d?3:0),ns=nc*4+nd;if(cost<dist[ns]){dist[ns]=cost;prev[ns]=s;push(cost,ns)}}}
  if(end<0)return null;
  const cells=[];for(let s=end;s>=0;s=prev[s])cells.push(s>>2);cells.reverse();
  const pts=cells.map(c=>[((c%NX)+.5)*G,(((c/NX)|0)+.5)*G]),out=[pts[0]];
  for(let i=1;i<pts.length-1;i++){const a=pts[i-1],b=pts[i],c=pts[i+1];if((b[0]-a[0])*(c[1]-b[1])-(b[1]-a[1])*(c[0]-b[0])!==0)out.push(b)}
  if(pts.length>1)out.push(pts[pts.length-1]);return out}

/* ---------- a person who can walk: built from blocks, one drawing for each direction they can face ---------- */
function figure(o,dir){
  const fx=dir[1]==='x',neg=dir[0]==='-',sk=o.sk,hr=o.hr,c=o.c,tr=o.tr||'#2b3566',fem=!!o.fem,so=neg?-.12:0;
  const leg=(d,cl)=>{const lx=fx?-.09:d-.09,ly=fx?d-.09:-.09;
    return `<g class="${cl}">${bx(lx,ly,.1,.18,.18,.78,tr)}${bx(fx?lx+so:lx,fx?ly:ly+so,0,fx?.3:.18,fx?.18:.3,.1,'#242a52')}</g>`};
  const tw=fx?.34:.54,td=fx?.54:.34;
  const arm=(d,cl)=>`<g class="${cl}">${fx?bx(-.08,d-.06,.94,.16,.12,.64,c)+bx(-.08,d-.07,.88,.16,.14,.08,sk):bx(d-.06,-.08,.94,.12,.16,.64,c)+bx(d-.07,-.08,.88,.14,.16,.08,sk)}</g>`;
  const pap=`<g class="pap">${fx?bx(neg?-.3:.2,-.2,1.05,.05,.4,.32,'#fff')+bx(neg?-.31:.25,-.14,1.1,.01,.28,.04,'#8fa0d6'):bx(-.2,neg?-.3:.2,1.05,.4,.05,.32,'#fff')+bx(-.14,neg?-.31:.25,1.1,.28,.01,.04,'#8fa0d6')}</g>`;
  return leg(-.12,'lgA')+leg(.12,'lgB')
   +(o.skirt?bx(-(fx?.19:.27),-(fx?.27:.19),.62,fx?.38:.54,fx?.54:.38,.3,tr):'')
   +(neg?pap:'')+bx(-tw/2,-td/2,.88,tw,td,.7,c)
   +(neg?'':fx?frontX(0,0,1.58,fem,sk,c):frontY(0,0,1.58,fem,sk,c))
   +arm(-.39,'arA')+arm(.39,'arB')+(neg?'':pap)
   +head(0,0,1.98,sk,hr,fem,!!o.st,neg)}
const bubble=name=>{const w=Math.max(40,name.length*6.3+18);
  return `<g class="bub" transform="translate(${OX} ${OY-94})"><rect x="-16" y="-19" width="32" height="21" rx="9" fill="#fff" stroke="#c3cbe6"/><path d="M-4 2 L0 8 L4 2Z" fill="#fff"/>`
 +`<g class="ib ib-chat"><circle class="bd1" cx="-7" cy="-8.5" r="2.4" fill="#5b6bd6"/><circle class="bd2" cx="0" cy="-8.5" r="2.4" fill="#5b6bd6"/><circle class="bd3" cx="7" cy="-8.5" r="2.4" fill="#5b6bd6"/></g>`
 +`<g class="ib ib-doc"><rect x="-6" y="-16" width="12" height="15" rx="1.5" fill="#eef1fb" stroke="#8fa0d6"/><path d="M-3.5 -12 H3.5 M-3.5 -8.5 H3.5 M-3.5 -5 H1" stroke="#8fa0d6" stroke-width="1.3"/></g>`
 +`<g class="ib ib-check"><circle cx="0" cy="-8.5" r="7" fill="#2f9e5f"/><path d="M-3.4 -8.3 L-1 -5.7 L3.6 -11" stroke="#fff" stroke-width="1.8" fill="none" stroke-linecap="round" stroke-linejoin="round"/></g>`
 +`<g class="ib ib-alert"><circle cx="0" cy="-8.5" r="7" fill="#e5484d"/><path d="M0 -12.5 V-8" stroke="#fff" stroke-width="2" stroke-linecap="round"/><circle cx="0" cy="-5" r="1.2" fill="#fff"/></g></g>`
 +`<g class="sbub" transform="translate(${OX} ${OY-92})"><rect class="sbr" x="-42" y="-40" width="84" height="32" rx="10" fill="#fff" stroke="#c3cbe6"/><path d="M-5 -8 L0 -1 L5 -8Z" fill="#fff"/><text class="sbn" y="-27" text-anchor="middle"></text><text class="sbt" y="-15" text-anchor="middle"></text></g>`
 +`<g class="bn" transform="translate(${OX} ${OY-120})"><rect x="${f1(-w/2)}" y="-9" width="${f1(w)}" height="17" rx="8.5"/><text y="3.4" text-anchor="middle">${esc(name)}</text></g>`};

/* ---------- who each AI model looks like ---------- */
const BR={openai:'#10a37f',gemini:'#4285f4',claude:'#d97757',grok:'#4b5563',groq:'#f55036',ollama:'#7c8799',mistral:'#fa7a2a',cerebras:'#8b5cf6',openrouter:'#6366f1',github:'#3b4252',codex:'#0ea5a4'};
const LOOKS=[{sk:'#f1c9a5',hr:'#2b1d16'},{sk:'#d9a47a',hr:'#6b3f1f',fem:1,skirt:1},{sk:'#8d5a3b',hr:'#17171c',st:1},{sk:'#f6d8bd',hr:'#b5762f',fem:1},{sk:'#c68b5f',hr:'#4a2c2a'},{sk:'#e8b88f',hr:'#7a3b22',fem:1,skirt:1},{sk:'#a8714a',hr:'#17171c'},{sk:'#fbdcc4',hr:'#3a2a52',fem:1}];
const ORDER=['openai','gemini','claude','grok','codex','groq','github','openrouter','cerebras','mistral','ollama'];
O.brandOf=k=>BR[k]||'';
const INIT={openai:'GPT',gemini:'Gem',claude:'Cl',grok:'Gk',groq:'Gq',ollama:'Ol',mistral:'Mi',cerebras:'Ce',openrouter:'OR',github:'GH',codex:'Cx'};   /* short, different code for each AI on its chip */
const lookOf=key=>{const i=Math.max(0,ORDER.indexOf(key)),b=LOOKS[i%LOOKS.length];return Object.assign({c:BR[key]||'#5b6bd6',tr:b.fem?'#3a4580':'#2b3566'},b)};
const live=a=>a.g&&a.g.dataset.st!=='off';
/* an AI model that is not set (switched off in Settings, or has no key) is still in the office, sitting idle at its desk */
const isSet=k=>{try{return !!(aiOn(k)&&ready(k))}catch(e){return true}};

/* ---------- places to wait ---------- */
/* only for an AI model that has no chair (more AI models than desks): it waits in the lounge */
const HOMES=[[2.9,9.0],[4.4,9.8],[5.7,8.7],[2.0,10.1],[3.7,10.3],[5.9,9.9],[6.3,8.2],[2.7,6.3],[3.2,12.6],[1.8,15.0],[9.6,16.1],[15.4,13.3],[20.4,13.2]].map(p=>snap(p[0],p[1])).filter(p=>isFree(p[0],p[1]));
const workers={};
const pickHome=()=>{const used=new Set(Object.values(workers).filter(w=>!w.at).map(w=>w.x+','+w.y)),f=HOMES.filter(h=>!used.has(h[0]+','+h[1]));const l=f.length?f:HOMES;return l[Math.floor(Math.random()*l.length)]||[3,9]};
/* the two spots next to a desk where a visiting colleague stands: always on a free floor cell */
function nearFree(x,y){const s=snap(x,y);if(isFree(s[0],s[1]))return s;
  for(let r=1;r<=8;r++)for(let dx=-r;dx<=r;dx++)for(let dy=-r;dy<=r;dy++){if(Math.max(Math.abs(dx),Math.abs(dy))!==r)continue;const px=s[0]+dx*G,py=s[1]+dy*G;if(isFree(px,py))return snap(px,py)}
  return s}
AG.forEach(a=>{['visit','visit2'].forEach(k=>{const p=nearFree(a[k].x,a[k].y);a[k].x=p[0];a[k].y=p[1]})});

/* ---------- workers (one per AI model) ---------- */
const NSVG='http://www.w3.org/2000/svg';let T=0;
const dirOf=(dx,dy)=>Math.abs(dx)>Math.abs(dy)?(dx>0?'+x':'-x'):(dy>0?'+y':'-y');
const SYNC=()=>({n:0,need:2});

class Worker{
  constructor(key){
    this.key=key;this.name=nameOf(key);this.look=lookOf(key);this.at=null;this.home=null;this.job=false;this.q=[];this.cur=null;this.chatting=false;
    this.idle=rand(1,3);this.ph=rand(0,2);this.dir='+y';this.cmdT=0;this.stale=0;this.behind=null;
    const p=pickHome();this.x=p[0];this.y=p[1];
    const el=document.createElementNS(NSVG,'g');el.setAttribute('class','wk pop');
    el.innerHTML='<title></title><g class="wb">'+['+y','-y','+x','-x'].map(d=>`<g class="v" data-d="${d}" display="none">${figure(this.look,d)}</g>`).join('')+'</g>';
    const ov=document.createElementNS(NSVG,'g');ov.setAttribute('class','wk');ov.innerHTML=bubble(short(this.name));O.top().appendChild(ov);this.ov=ov;
    this.el=el;this.tt=el.querySelector('title');this.sbr=ov.querySelector('.sbr');this.sbn=ov.querySelector('.sbn');this.sbt=ov.querySelector('.sbt');this.vs=[...el.querySelectorAll('.v')];layer.appendChild(el);
    this.setDir('+y');this.draw();this.place();this.label()}
  busy(){return !!this.cur||this.q.length>0}
  label(){this.tt.textContent=this.name+(this.unset?' (not set)':'')+(this.at?(this.job||this.cur?' - at the desk, talking with a colleague':' - at the desk'):this.job?' - collaborating':this.chatting?' - chatting':' - waiting in the lounge')}
  bset(v){if(v){this.el.setAttribute('data-b',v);this.ov.setAttribute('data-b',v)}else{this.el.removeAttribute('data-b');this.ov.removeAttribute('data-b')}}
  speech(text){   /* up to 3 lines of about 34 letters; the bubble grows upward */
    const lines=[''];String(text).split(/\s+/).forEach(w=>{const i=lines.length-1,t=(lines[i]+' '+w).trim();if(t.length<=34||!lines[i])lines[i]=t;else lines.push(w)});
    const cut=lines.length>3;lines.length=Math.min(lines.length,3);if(cut)lines[2]=lines[2].slice(0,31)+'...';
    for(let i=0;i<lines.length;i++)if(lines[i].length>36)lines[i]=lines[i].slice(0,33)+'...';
    const x=(lines.length-1)*12;
    this.sbr.setAttribute('y',-38-x);this.sbr.setAttribute('height',30+x);
    this.sbn.textContent=short(this.name);this.sbn.setAttribute('fill',this.look.c);this.sbn.setAttribute('y',-27-x);this.sbt.setAttribute('y',-15-x);
    this.sbt.textContent='';lines.forEach((l,i)=>{const t=document.createElementNS(NSVG,'tspan');t.setAttribute('x',0);if(i)t.setAttribute('dy',12);t.textContent=l;this.sbt.appendChild(t)});
    /* fit the box to the real text width (estimate when the Office is not on screen) */
    const len=(el,s)=>(el.getComputedTextLength&&el.getComputedTextLength())||s.length*4.8;
    const w=Math.max(len(this.sbn,this.sbn.textContent),...[...this.sbt.children].map(t=>len(t,t.textContent)))+18;
    this.sbr.setAttribute('x',f1(-w/2));this.sbr.setAttribute('width',f1(w))}
  setDir(d){if(d===this.dir&&this.vs.some(v=>v.getAttribute('display')==='inline'))return;this.dir=d;this.vs.forEach(v=>v.setAttribute('display',v.dataset.d===d?'inline':'none'))}
  walk(on){this.el.classList.toggle('walk',on)}
  carry(on){this.el.classList.toggle('carry',on)}
  hideBody(on){this.el.setAttribute('display',on?'none':'inline')}
  /* the walking figure sits on the floor; a person at a desk is drawn by the desk, only the speech bubbles follow the chair */
  draw(){
    const s=!!this.at,px=s?this.at.cx:this.x,py=s?this.at.cy:this.y,sx=f1((px-py)*S),sy=(px+py)*S/2;
    const t=`translate(${sx} ${f1(sy)})`;if(!s&&t!==this._t){this.el.setAttribute('transform',t);this._t=t}
    const lift=s?(this.at.t&&this.at.t.classList.contains('show')?-40:24):0,t2=`translate(${sx} ${f1(sy+lift)})`;
    if(t2!==this._t2){this.ov.setAttribute('transform',t2);this._t2=t2}}
  place(){
    if(this.at)return;
    const wb=[this.x-.22,this.y-.22,this.x+.22,this.y+.22];this.el._box=wb;
    if(this.behind){if(this.el.nextSibling!==this.behind)layer.insertBefore(this.el,this.behind);return}
    let ref=null;for(const n of layer.children){if(n===this.el||!n._box)continue;if(behind(wb,n._box)){ref=n;break}}
    if(this.el.nextSibling!==ref)layer.insertBefore(this.el,ref)}
  push(...a){this.q.push(...a);return this}
  expand(cmds){this.cur=null;this.q.unshift(...cmds)}
  calm(){if(this.at)this.at.g.classList.remove('busy')}
  clear(){
    if(this.cur){if(this.cur.agent)this.chat(this.cur.agent,-1);if(this.cur.t==='sync')this.cur.s.need=1}
    this.calm();this.cur=null;this.q=[];this.behind=null;this.chatting=false;this.walk(false);this.el.classList.remove('talk');this.bset();this.label()}
  chat(a,d){a._chat=Math.max(0,(a._chat||0)+d);a.g.dataset.chat=a._chat?'1':'0'}
  /* sit down at once (start of the page, or the office was hidden for a while) */
  seatNow(a){
    if(a.occ&&a.occ!==this){const o=a.occ;o.at=null;o.hideBody(false);o.x=a.visit.x;o.y=a.visit.y}
    this.at=a;a.occ=this;a.setOcc(this);this.x=a.cx;this.y=a.cy;this.behind=null;this.walk(false);this.hideBody(true);this.label();this.draw();O.popup(a)}
  /* where the next order leads: to a chair, or into the aisle for a stand-in-the-lounge AI */
  init(c){
    const t=c.t;
    if(t==='go'){const p=path(this.x,this.y,c.x,c.y);if(!p||p.length<2){this.x=c.x;this.y=c.y;this.fin();return}this.path=p;this.pi=1;this.walk(true)}
    else if(t==='face'){this.setDir(c.face);this.fin()}
    else if(t==='wait'){this.setDir(c.face||this.dir);this.tm=c.s;this.bk=c.b||'chat';if(c.agent)this.chat(c.agent,1);this.walk(false);
      const mate=Object.values(workers).find(m=>m!==this&&m.cur&&m.cur.t==='wait'&&m.cur.agent&&m.cur.agent===c.agent);if(mate)this.ph=mate.ph+1}
    else if(t==='say'){this.setDir(c.face||this.dir);this.tm=c.s;this.bset('say');this.speech(c.text);this.el.classList.add('talk');if(c.agent)this.chat(c.agent,1);this.walk(false)}
    else if(t==='typing'){this.tm=c.s;if(this.at)this.at.g.classList.add('busy')}
    else if(t==='sync'){c.s.n++;this.tm=14;this.walk(false)}
    else if(t==='carry'){this.carry(c.on);this.fin()}
    else if(t==='do'){c.fn.call(this);this.fin()}
    /* orders that turn into smaller orders when they start, so they always use the real situation at that moment */
    else if(t==='home'){
      const a=this.home;
      if(!a){const h=pickHome();this.expand([{t:'stand'},{t:'go',x:h[0],y:h[1]}])}
      else if(this.at===a)this.expand([]);
      else this.expand([{t:'stand'},{t:'go',x:a.visit.x,y:a.visit.y},{t:'sit',st:a}])}
    else if(t==='visit'){const a=c.st,sp=a[c.spot||'visit'];this.expand([{t:'stand'},{t:'go',x:sp.x,y:sp.y},{t:'face',face:sp.face}])}
    else if(t==='sit'){const a=c.st;this.behind=a.g;this.sl={x:a.cx,y:a.cy};this.sw=7;this.setDir('+x');this.walk(true)}
    else if(t==='stand'){const a=c.st||this.at;
      if(!a||this.at!==a){this.fin();return}
      this.calm();a.setOcc(null);this.at=null;this.x=a.cx;this.y=a.cy;this.hideBody(false);this.behind=a.g;this.setDir('-x');this.sl={x:a.visit.x,y:a.visit.y};this.walk(true);O.popup(a);this.label()}
    else this.fin()}
  fin(){
    const c=this.cur;this.cur=null;this.walk(false);this.el.classList.remove('talk');this.bset();
    if(c&&c.agent)this.chat(c.agent,-1);
    if(c&&c.t==='typing')this.calm();
    if(c&&(c.t==='stand'||c.t==='sit'))this.behind=null;
    this.label()}
  evict(a){const o=a.occ;if(!o)return;o.at=null;a.setOcc(null);o.hideBody(false);o.x=a.visit.x;o.y=a.visit.y;o.behind=null;o.walk(false);o.draw();o.place();o.label()}
  step(dt){
    const c=this.cur,t=c.t;
    if(t==='go'){
      let rem=(this.job?SPEED*1.7:SPEED)*dt;
      while(rem>0&&this.pi<this.path.length){const tx=this.path[this.pi][0],ty=this.path[this.pi][1],dx=tx-this.x,dy=ty-this.y,d=Math.hypot(dx,dy);
        if(d<1e-4){this.pi++;continue}this.setDir(dirOf(dx,dy));
        if(d<=rem){this.x=tx;this.y=ty;rem-=d;this.pi++}else{this.x+=dx/d*rem;this.y+=dy/d*rem;rem=0}}
      if(this.pi>=this.path.length)this.fin()}
    else if(t==='wait'){
      this.tm-=dt;const on=this.bk!=='none'&&(((T*.8+this.ph)%2)<1.3||this.bk!=='chat');
      if(on)this.bset(this.bk);else this.bset();
      if(this.tm<=0)this.fin()}
    else if(t==='say'||t==='typing'){this.tm-=dt;if(this.tm<=0)this.fin()}
    else if(t==='sync'){this.tm-=dt;if(c.s.n>=c.s.need||this.tm<=0)this.fin()}
    else if(t==='sit'||t==='stand'){
      if(t==='sit'){const a=c.st;if(a.occ&&a.occ!==this){this.walk(false);this.sw-=dt;if(this.sw>0)return;this.evict(a);this.walk(true)}}   /* the chair is taken: wait a moment, then it is mine */
      const dx=this.sl.x-this.x,dy=this.sl.y-this.y,d=Math.hypot(dx,dy),rem=1.1*dt;
      if(d<=rem){this.x=this.sl.x;this.y=this.sl.y;if(t==='sit')this.seatNow(c.st);this.fin()}
      else{this.x+=dx/d*rem;this.y+=dy/d*rem;this.setDir(dirOf(dx,dy))}}}
  /* nothing to do: go back to my own chair (or wander in the lounge when there is no chair for me) */
  settle(){
    claim(this);
    if(this.home){if(this.at!==this.home)this.push({t:'home'});return}
    if(Object.keys(workers).length>12){retire(this);return}   /* more AI models than desks after a burst of events: the extra one leaves */
    if(this.at)this.push({t:'stand'});
    const h=pickHome();this.push({t:'go',x:h[0],y:h[1]},{t:'wait',s:rand(2,4),face:['+y','-y','+x','-x'][Math.floor(Math.random()*4)],b:'none'})}
  update(dt){
    if(!this.cur&&this.q.length){this.cur=this.q.shift();this.cmdT=0;this.init(this.cur)}
    if(this.cur){this.cmdT+=dt;this.stale=0;if(this.cmdT>45)this.fin();else this.step(dt)}
    else if(!this.q.length){
      if(this.job){this.stale+=dt;if(this.stale>3){this.job=false;this.stale=0;this.label()}}   /* nothing is queued any more, so the "busy" flag is stale */
      else if(!this.chatting){this.idle-=dt;if(this.idle<=0){this.idle=rand(1,2);this.settle()}}}
    else this.stale=0;
    this.draw();if(!this.at)this.place();
    const ac=this.job&&!this.at;this.el.classList.toggle('act',ac);this.ov.classList.toggle('act',ac)}
}

/* ---------- chairs: every AI model owns one ---------- */
const NM_has=k=>!!O.names[k];
const rosterKeys=()=>O.rosterKeys();
const STG=(typeof PIPEX!=='undefined'&&PIPEX&&PIPEX.stages)?PIPEX.stages:{};
/* the AI that you picked in Settings for the stage this desk was made for: it gets this desk first */
function stageAI(a){
  const sg=STG[a.id];if(!sg||typeof RSEL==='undefined')return '';
  const el=document.getElementById(RSEL[sg.role]);if(!el)return '';
  let v=String(el.value||'');if(v==='both'&&typeof capable==='function')v=(capable(sg.role)||[])[0]||'';
  return NM_has(v)?v:''}
function claim(w,a){
  if(!w.home){a=a||pickSeat(w);if(!a)return}
  if(!a)return;
  if(w.home&&w.home!==a&&w.home.owner===w)w.home.owner=null;w.home=a;a.owner=w}
function pickSeat(w){
  const free=AG.filter(a=>!a.owner);
  return free.find(a=>!a.spare&&stageAI(a)===w.key)||free.find(a=>a.spare)||free.find(a=>!stageAI(a)||!workers[stageAI(a)])||free[0]||null}
function assignHomes(){
  const ws=Object.values(workers);
  ws.forEach(w=>{if(w.home)return;const a=AG.find(q=>!q.spare&&!q.owner&&stageAI(q)===w.key);if(a)claim(w,a)});
  ws.forEach(w=>{if(!w.home)claim(w)});
  ws.forEach(w=>{if(w.home&&!w.at)w.seatNow(w.home)})}
function worker(key,defer){
  if(!key)return null;if(workers[key])return workers[key];
  const keys=Object.keys(workers);
  if(keys.length>=12){const ev=keys.map(k=>workers[k]).find(w=>!w.busy()&&!w.job);
    if(ev){if(ev.at){ev.calm();ev.at.setOcc(null);ev.at=null}if(ev.home&&ev.home.owner===ev)ev.home.owner=null;ev.el.remove();ev.ov.remove();delete workers[ev.key]}}
  const w=new Worker(key);workers[key]=w;
  if(!defer){claim(w);if(w.home)w.seatNow(w.home)}
  return w}
/* 20-office.js asks where an AI model sits, so the status card appears at the desk of whoever does the step */
function retire(w){w.calm();if(w.at){w.at.setOcc(null);w.at=null}if(w.home&&w.home.owner===w)w.home.owner=null;w.el.remove();w.ov.remove();delete workers[w.key]}
O.seatOf=key=>{const w=worker(key);return w?(w.at||w.home):null};
const seatOfW=w=>w&&(w.at||w.home);

/* ---------- choreography: when two AI models must work together ---------- */
const pickOne=l=>l[Math.floor(Math.random()*l.length)];
/* failover: R could not do the job and says so. U walks over, takes the work and carries it back to its own chair.
   `after` are extra orders for U once it sits down again (for example, to announce the answer) */
function failoverScene(R,U,L,after){
  const a=seatOfW(R);if(!a||!U||U===R)return false;
  const sy=SYNC();
  R.job=true;R.push({t:'sync',s:sy},{t:'say',s:2.6,text:L.r,face:'+y'},{t:'wait',s:2.8,face:'+y',b:'none'},{t:'do',fn(){this.job=false}});
  U.clear();U.job=true;
  U.push({t:'visit',st:a,spot:'visit'},{t:'sync',s:sy},{t:'wait',s:2.6,face:a.visit.face,b:'none'},{t:'say',s:2.8,face:a.visit.face,text:L.u},{t:'carry',on:true},{t:'home'},{t:'carry',on:false});
  (after||[]).forEach(c=>U.push(c));U.push({t:'do',fn(){this.job=false}});
  return true}
/* a second AI improves the first one's draft: the first AI carries it over to the other desk */
function improveScene(G,Rv){
  const a=seatOfW(Rv);if(!a||!G||G===Rv)return false;
  const sy=SYNC();
  G.clear();G.job=true;
  G.push({t:'carry',on:true},{t:'visit',st:a,spot:'visit2'},{t:'sync',s:sy},{t:'say',s:2.5,face:a.visit2.face,text:pickOne([`Over to you, ${short(Rv.name)}`,'Here is my draft, please improve it','Draft is ready for you'])},{t:'wait',s:2.6,face:a.visit2.face,b:'none'},{t:'carry',on:false},{t:'home'},{t:'do',fn(){this.job=false}});
  Rv.job=true;Rv.push({t:'sync',s:sy},{t:'wait',s:2.5,b:'none'},{t:'say',s:2.6,text:pickOne([`Thanks ${short(G.name)}, on it`,'Got it, I will improve it','I will take it from here'])},{t:'do',fn(){this.job=false}});
  return true}
/* error: the nearest AI that has nothing to do hurries over to look */
function helpErr(R){
  const a=seatOfW(R);if(!a)return;
  const c=Object.values(workers).filter(w=>w!==R&&w.at&&!w.job&&!w.busy()&&!w.chatting).sort((p,q)=>Math.hypot(p.at.cx-a.cx,p.at.cy-a.cy)-Math.hypot(q.at.cx-a.cx,q.at.cy-a.cy))[0];
  if(!c)return;
  c.clear();c.job=true;
  c.push({t:'visit',st:a,spot:'visit2'},{t:'say',s:3.2,face:a.visit2.face,text:'Something went wrong, let me look'},{t:'wait',s:1.8,face:a.visit2.face,b:'alert'},{t:'home'},{t:'do',fn(){this.job=false}})}
function startStep(s,i,steps){
  const R=worker(s.req);if(!R)return;
  /* the same stage was already done by another AI: this AI improves that draft */
  const p=steps.slice(0,i).reverse().find(q=>q.agent===s.agent);
  if(p&&(p.st==='ok'||p.st==='fo')){const G=worker(p.st==='fo'?p.used:p.req);if(G&&G!==R)improveScene(G,R)}}
function finishStep(s){
  if(s.st==='ok'){const R=workers[s.req];if(R&&R.at&&!R.job&&!R.busy())R.push({t:'wait',s:1.8,b:'check'})}
  else if(s.st==='fo'){
    const R=worker(s.req),U=worker(s.used);
    failoverScene(R,U,{r:'I cannot do this, help?',u:R?`Sure ${short(R.name)}, I will finish it`:'I will take it'})}
  else if(s.st==='err'){const R=worker(s.req);if(R)helpErr(R)}}
function resetAll(){Object.values(workers).forEach(w=>{if(w.at===w.home&&!w.busy())return;w.clear();w.job=false;w.push({t:'home'})})}

let prev=[];
function handle(steps){
  if(steps.some(q=>q.st==='run')&&!O.isHist())release();
  if(O.isHist()){prev=steps.map(s=>({...s}));return}   /* an old run is only shown, not acted out */
  const fresh=steps.length&&steps.every(s=>s.st==='wait')&&prev.some(s=>s.st!=='wait');
  /* a finished run that was only opened (history, reload) is not acted out */
  const snap=steps.length&&!steps.some(s=>s.st==='run'||s.st==='wait')&&steps.length!==prev.length;
  if(fresh||(!steps.length&&prev.length))resetAll();
  if(!snap)steps.forEach((s,i)=>{const p=prev[i],ps=p&&!fresh?p.st:'none';if(ps===s.st)return;
    if(s.st==='run')startStep(s,i,steps);
    else if(s.st==='ok'||s.st==='fo'||s.st==='err'){if(ps==='none'||ps==='wait')startStep(s,i,steps);finishStep(s)}});
  prev=steps.map(s=>({...s}))}
O.on(e=>{if(e.reset)onReset();else if(e.steps)handle(e.steps)});

/* ---------- your chat ---------- */
/* A chat reply is shown in the Office (pop-up at the desk of the AI that answered, typing and speech bubble, Log Trail line),
   but nobody walks for it: the AI answers from its own chair, and when another AI was unavailable it is only noted in the log.
   Walking (failover scenes, visits) is kept for development and building: website builds and refines. */
let unseen=null;
function chatReply(e){
  const U=worker(e.used);if(!U||U.job||U.busy()||!U.at)return;
  let R=null;
  if(e.fo&&e.req&&e.req!==e.used){R=worker(e.req);if(!R||R.job||R.busy()||!R.at)R=null}
  const said=String(e.text||'').replace(/```[\s\S]*?(```|$)/g,' (code) ').replace(/[*_#`>]+/g,'').replace(/\s+/g,' ').trim();
  unseen=card.getClientRects().length?null:{e:{...e,again:true},at:Date.now()};   /* Office not on screen: show it when you open it */
  const done=[{t:'typing',s:1.6},{t:'say',s:Math.min(10,3+said.length/20),text:said||`Replied in ${O.fmt(e.ms)}`},{t:'wait',s:1.6,b:'check'}];
  if(!e.again){if(e.fo)O.say(`${short(nameOf(e.req))} was unavailable, ${short(nameOf(e.used))} answered your chat in ${O.fmt(e.ms)}`,'fo');else O.say(`${short(nameOf(e.used))} answered your chat in ${O.fmt(e.ms)}`,'chat')}
  O.refresh();
  {U.chatting=true;done.forEach(c=>U.push(c));U.push({t:'do',fn(){this.chatting=false;this.label()}})}}
/* Follows every message you send: pop-up over the AI's desk, a small on-page pop-up and a desktop notification, then the same for the reply.
   It reads the saved reply itself (not the screen text), so a short answer is never missed. */
const BY=/(?:^|\u2192 )([^\u2192\u00b7]+?) \u00b7 (\d+) ms/,FO=/^(.+?) unavailable \u2192 /;
let pending=null;
function release(){if(pending){pending.clear();pending=null}}
function desktop(title,body){try{
  if(!('Notification' in window))return;
  const show=()=>new Notification(title,{body:String(body||'').slice(0,120),icon:'assets/img/asas-icon.png'});
  if(Notification.permission==='granted')show();
  else if(Notification.permission==='default'){const r=Notification.requestPermission();if(r&&r.then)r.then(p=>{if(p==='granted')show()}).catch(()=>{})}
}catch(e){}}
function chatSend(key){
  release();const U=key&&worker(key);if(!U||U.job||!U.at)return;
  U.clear();U.chatting=true;U.label();pending=U;
  U.push({t:'say',s:40,text:'Got your message...'},{t:'do',fn(){this.chatting=false;this.label()}})}
if(typeof window.handle==='function'){const h0=window.handle;window.handle=async function(text){
  const conv=cur,n=conv.msgs.length;let key='';try{key=chatAI(opts())||''}catch(e){}
  const to=key?short(nameOf(key)):'AI Lab';
  toast('Message sent to '+to);desktop('Message sent to '+to,text);chatSend(key);
  try{return await h0.apply(this,arguments)}
  finally{
    release();const m=conv.msgs[conv.msgs.length-1];
    if(conv.msgs.length>n&&m&&m.r==='a'){
      const by=String((m.an&&m.an.by)||''),r=m.k==='text'&&BY.exec(by),used=r?O.keyOf(r[1]):'';
      if(used){const f=FO.exec(by),req=f?O.keyOf(f[1]):'';chatReply({req,used,ms:+r[2],fo:!!f,text:m.t});desktop(short(nameOf(used))+' replied',m.t)}
      else desktop(m.k==='run'?'Your build is finished':'AI Lab finished your request',m.k==='text'?m.t:text)}}}}
function onReset(){
  release();prev=O.getSteps().map(s=>({...s}));resync()}
O.chatReply=chatReply;

/* mark the desks of AI models that are not set */
function markUnset(){
  Object.values(workers).forEach(w=>{const u=!isSet(w.key),a=w.home||w.at;
    if(w.unset!==u){w.unset=u;w.label()}
    if(a&&a.g)a.g.classList.toggle('unset',u)})}
setInterval(markUnset,800);

/* ---------- roster strip under the scene ---------- */
const rs=document.getElementById('offrs');let rsKey='';
function roster(){
  if(!rs)return;
  const ws=Object.values(workers).sort((p,q)=>ORDER.indexOf(p.key)-ORDER.indexOf(q.key));
  const html=ws.map(w=>{const a=w.at,away=w.job&&!a,sv=a&&a.sv&&a.sv.cur,wk=a&&sv&&sv.st==='run'&&a.g.dataset.st==='run',
      stt=wk?'busy: '+O.stageLabel(a).replace(/ Agent$/,''):w.job||w.chatting?'busy':w.unset?'not set, idle':'idle',
      cl=(a?(a.g.dataset.st&&a.g.dataset.st!=='idle'&&a.g.dataset.st!=='wait'?a.g.dataset.st:'rest'):away?'move':'rest')+(w.unset&&!w.job?' unset':'');
    return `<span class="rc ${cl}" title="${esc(w.name)}: ${esc(stt)}"><span class="av" style="background:${w.look.c}">${esc(INIT[w.key]||short(w.name).slice(0,2))}</span><span class="tx"><b>${esc(short(w.name))}</b><em>${esc(stt)}</em></span></span>`}).join('');
  if(html!==rsKey){rsKey=html;rs.innerHTML=html}}
setInterval(roster,450);

/* ---------- start ---------- */
rosterKeys().forEach(k=>worker(k,true));
assignHomes();
Object.values(workers).forEach(w=>w.el.classList.remove('pop'));
(function boot(){prev=O.getSteps().map(s=>({...s}))})();
markUnset();O.refresh();roster();

/* when the office was hidden for a while, the orders pile up: everybody simply sits down at the own chair instead of replaying them */
function resync(){
  const ws=Object.values(workers);
  ws.forEach(w=>{w.clear();w.job=false;w.carry(false);if(w.at){w.at.setOcc(null);w.at=null}});
  ws.forEach(w=>{if(w.home)w.seatNow(w.home);else{const h=pickHome();w.x=h[0];w.y=h[1];w.hideBody(false);w.setDir('+y');w.place()}});
  AG.forEach(a=>{a.g.classList.remove('busy');a._chat=0;a.g.dataset.chat='0'})}
let last=0,hiddenAt=0;
function tick(ts){
  requestAnimationFrame(tick);
  if(document.hidden||!card.getClientRects().length){if(!hiddenAt)hiddenAt=Date.now();last=0;return}
  if(hiddenAt&&Date.now()-hiddenAt>2500){resync();if(unseen&&Date.now()-unseen.at<120000)chatReply(unseen.e);unseen=null}
  hiddenAt=0;
  const dt=last?Math.min(.1,(ts-last)/1000):0;last=ts;T+=dt;
  Object.values(workers).forEach(w=>{try{w.update(dt)}catch(err){console.error('office worker',w.key,err);try{w.clear();w.job=false}catch(e2){}}})}
requestAnimationFrame(tick);
O.workers=workers;O.resync=resync;
})();
