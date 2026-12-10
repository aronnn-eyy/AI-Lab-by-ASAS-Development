/* Office life: colleagues who walk between the areas (they go around desks and walls), stop to talk in pairs, visit the agents
   at their desks, and carry the work from one agent to the next when the pipeline moves on. Needs 20-office.js. */
(()=>{
const O=window.OFC;if(!O)return;
const {S,Z,W,D,OX,OY,bx,head,frontY,frontX,AG,OBS,SPOTS,layer,card}=O;
const SPEED=1.35,G=.25,NX=Math.ceil(W/G),NY=Math.ceil(D/G),NS=NX*NY;
const f1=n=>n.toFixed(1),rand=(a,b)=>a+Math.random()*(b-a);
const behind=(a,b)=>a[2]<=b[0]||a[3]<=b[1];

/* ---------- walkable floor and path finding (prefers straight lines, so people walk along the aisles) ---------- */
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

/* ---------- people who can walk: built from blocks, one drawing for each way they can face ---------- */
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
const BUB=`<g class="bub" transform="translate(${OX} ${OY-94})"><rect x="-16" y="-19" width="32" height="21" rx="9" fill="#fff" stroke="#c3cbe6"/><path d="M-4 2 L0 8 L4 2Z" fill="#fff"/>`
 +`<g class="ib ib-chat"><circle class="bd1" cx="-7" cy="-8.5" r="2.4" fill="#5b6bd6"/><circle class="bd2" cx="0" cy="-8.5" r="2.4" fill="#5b6bd6"/><circle class="bd3" cx="7" cy="-8.5" r="2.4" fill="#5b6bd6"/></g>`
 +`<g class="ib ib-doc"><rect x="-6" y="-16" width="12" height="15" rx="1.5" fill="#eef1fb" stroke="#8fa0d6"/><path d="M-3.5 -12 H3.5 M-3.5 -8.5 H3.5 M-3.5 -5 H1" stroke="#8fa0d6" stroke-width="1.3"/></g>`
 +`<g class="ib ib-check"><circle cx="0" cy="-8.5" r="7" fill="#2f9e5f"/><path d="M-3.4 -8.3 L-1 -5.7 L3.6 -11" stroke="#fff" stroke-width="1.8" fill="none" stroke-linecap="round" stroke-linejoin="round"/></g>`
 +`<g class="ib ib-alert"><circle cx="0" cy="-8.5" r="7" fill="#e5484d"/><path d="M0 -12.5 V-8" stroke="#fff" stroke-width="2" stroke-linecap="round"/><circle cx="0" cy="-5" r="1.2" fill="#fff"/></g></g>`;

/* ---------- the colleagues ---------- */
const CAST=[
  {c:'#ff9ec0',sk:'#f6d8bd',hr:'#7a3b22',fem:1,skirt:1,tr:'#3a4580',home:[6.9,5.9]},
  {c:'#5f7ff0',sk:'#8d5a3b',hr:'#17171c',home:[3.0,6.0]},
  {c:'#46c28f',sk:'#e8b88f',hr:'#2b1d16',fem:1,tr:'#2f3b6b',home:[12.2,3.6]},
  {c:'#2f3b6b',sk:'#f1c9a5',hr:'#b5762f',tr:'#1f2748',home:[6.9,9.6]},
  {c:'#f0a23c',sk:'#c68b5f',hr:'#4a2c2a',st:1,home:[3.6,9.4]}];
const NSVG='http://www.w3.org/2000/svg',MATES=[],QUEUE=[];let T=0;
const dirOf=(dx,dy)=>Math.abs(dx)>Math.abs(dy)?(dx>0?'+x':'-x'):(dy>0?'+y':'-y');
const live=a=>a.g&&a.g.dataset.st!=='off';
const visitOk=a=>live(a)&&isFree(a.visit.x,a.visit.y);

class Mate{
  constructor(o){
    this.o=o;this.dir='+y';this.st='idle';this.t=rand(.5,3);this.ph=rand(0,2);this.job=null;this.cur=null;this.path=[];this.pi=0;this.spot=null;
    const h=snap(o.home[0],o.home[1]);this.x=h[0];this.y=h[1];this.home=h;
    const el=document.createElementNS(NSVG,'g');el.setAttribute('class','wk');
    el.innerHTML='<g class="wb">'+['+y','-y','+x','-x'].map(d=>`<g class="v" data-d="${d}" display="none">${figure(o,d)}</g>`).join('')+'</g>'+BUB;
    this.el=el;this.vs=[...el.querySelectorAll('.v')];layer.appendChild(el);this.setDir('+y');this.draw();this.place()}
  setDir(d){if(d===this.dir&&this.vs.some(v=>v.getAttribute('display')==='inline'))return;this.dir=d;this.vs.forEach(v=>v.setAttribute('display',v.dataset.d===d?'inline':'none'))}
  setSt(s){this.st=s;this.el.classList.toggle('walk',s==='walk');if(s!=='talk')this.el.removeAttribute('data-b')}
  setCarry(on){this.el.classList.toggle('carry',on)}
  draw(){this.el.setAttribute('transform',`translate(${f1((this.x-this.y)*S)} ${f1((this.x+this.y)*S/2)})`)}
  place(){
    const wb=[this.x-.22,this.y-.22,this.x+.22,this.y+.22];this.el._box=wb;let ref=null;
    for(const n of layer.children){if(n===this.el||!n._box)continue;if(behind(wb,n._box)){ref=n;break}}
    if(this.el.nextSibling!==ref)layer.insertBefore(this.el,ref)}
  go(x,y,then){
    const p=path(this.x,this.y,x,y);
    if(!p){this.job=null;this.setSt('idle');this.t=rand(.5,1.5);return false}
    this.path=p;this.pi=1;this.then=then;this.setSt('walk');return true}
  talkAt(face,o){
    this.setDir(face);this.setSt('talk');this.t=o.dur;this.cur=o;this.bk=o.b||'chat';
    if(o.agent){o.agent._chat=(o.agent._chat||0)+1;o.agent.g.dataset.chat='1'}
    const mate=o.spot&&MATES.find(m=>m!==this&&m.cur&&m.cur.spot&&m.cur.spot.g===o.spot.g&&m.st==='talk');
    if(mate)this.ph=mate.ph+1}
  endTalk(){
    const o=this.cur;this.cur=null;
    if(o&&o.agent){o.agent._chat=Math.max(0,(o.agent._chat||1)-1);if(!o.agent._chat)o.agent.g.dataset.chat='0'}
    if(o&&o.spot){o.spot.who=null}
    this.setSt('idle');this.t=rand(.4,2);
    if(o&&o.after)o.after.call(this)}
  abort(){if(this.cur){const a=this.cur.after;this.cur.after=null;this.endTalk();this.cur=null}if(this.spot){this.spot.who=null}this.setCarry(false)}
  think(){
    if(QUEUE.length)return this.work(QUEUE.shift());
    const r=Math.random(),ags=AG.filter(visitOk);
    if(r<.38&&ags.length){
      const run=ags.filter(a=>a.g.dataset.st==='run'),a=(run.length&&Math.random()<.6?run:ags)[Math.floor(Math.random()*(run.length&&Math.random()<.6?run.length:ags.length))]||ags[0];
      this.go(a.visit.x,a.visit.y,()=>this.talkAt(a.visit.face,{agent:a,dur:rand(3.5,6.5),b:'chat'}))}
    else if(r<.9){
      const ok=SPOTS.filter(s=>s.ok&&!s.who);if(!ok.length){this.t=rand(1,2);return}
      const w=ok.map(s=>(SPOTS.some(q=>q!==s&&q.g===s.g&&q.who)?3:1)*Math.random()),s=ok[w.indexOf(Math.max(...w))];
      s.who=this;this.spot=s;
      this.go(s.x,s.y,()=>this.talkAt(s.face,{spot:s,dur:rand(4,8),b:'chat'}))}
    else{const h=MATES[Math.floor(Math.random()*MATES.length)].home;this.go(h[0],h[1],()=>{this.t=rand(.5,2)})}}
  work(j){
    this.job=j;
    if(j.help){const a=j.help;if(!visitOk(a)){this.job=null;return}
      return void this.go(a.visit.x,a.visit.y,()=>this.talkAt(a.visit.face,{agent:a,dur:3.2,b:'alert',after:()=>{this.job=null}}))}
    const{from,to}=j;
    this.go(from.visit.x,from.visit.y,()=>this.talkAt(from.visit.face,{agent:from,dur:1.1,b:'doc',after:()=>{
      this.setCarry(true);
      this.go(to.visit.x,to.visit.y,()=>this.talkAt(to.visit.face,{agent:to,dur:1.6,b:'check',after:()=>{this.setCarry(false);this.job=null}}))}}))}
  update(dt){
    if(this.st==='walk'){
      let rem=(this.job?SPEED*1.9:SPEED)*dt;
      while(rem>0&&this.pi<this.path.length){
        const tx=this.path[this.pi][0],ty=this.path[this.pi][1],dx=tx-this.x,dy=ty-this.y,d=Math.hypot(dx,dy);
        if(d<1e-4){this.pi++;continue}
        this.setDir(dirOf(dx,dy));
        if(d<=rem){this.x=tx;this.y=ty;rem-=d;this.pi++}else{this.x+=dx/d*rem;this.y+=dy/d*rem;rem=0}}
      if(this.pi>=this.path.length){const f=this.then;this.then=null;this.setSt('idle');this.t=0;if(f)f.call(this);else this.t=rand(.4,1.5)}}
    else if(this.st==='talk'){
      this.t-=dt;
      const on=((T*.8+this.ph)%2)<1.25||this.bk!=='chat';
      if(on)this.el.setAttribute('data-b',this.bk);else this.el.removeAttribute('data-b');
      if(this.t<=0)this.endTalk()}
    else{this.t-=dt;if(this.t<=0&&!this.job)this.think()}
    this.draw();this.place()}
}

/* ---------- start ---------- */
SPOTS.forEach(s=>{const p=snap(s.x,s.y);s.x=p[0];s.y=p[1];s.ok=isFree(s.x,s.y)});
AG.forEach(a=>{const p=snap(a.visit.x,a.visit.y);a.visit.x=p[0];a.visit.y=p[1]});
CAST.forEach(o=>MATES.push(new Mate(o)));
O.mates=MATES;

function dispatch(job){
  const pt=job.help?job.help.visit:job.from.visit;
  const cand=MATES.filter(m=>!m.job).sort((a,b)=>Math.hypot(a.x-pt.x,a.y-pt.y)-Math.hypot(b.x-pt.x,b.y-pt.y));
  if(!cand.length){QUEUE.push(job);return}
  const m=cand[0];m.abort();m.setSt('idle');m.work(job)}
/* when the pipeline moves on, a colleague carries the work from the agent that finished to the agent that starts */
O.on(e=>{
  const a=AG.find(q=>q.id===e.agent);if(!a)return;
  if(e.to==='run'){
    let prev=null;for(let i=AG.indexOf(a)-1;i>=0;i--){const s=AG[i].g.dataset.st;if(s==='ok'||s==='fo'){prev=AG[i];break}}
    if(prev&&visitOk(prev)&&visitOk(a))dispatch({from:prev,to:a})}
  else if(e.to==='err'&&visitOk(a))dispatch({help:a})});

let last=0;
function tick(ts){
  requestAnimationFrame(tick);
  if(document.hidden||!card.getClientRects().length){last=0;return}
  const dt=last?Math.min(.1,(ts-last)/1000):0;last=ts;T+=dt;
  MATES.forEach(m=>m.update(dt))}
requestAnimationFrame(tick);
})();
