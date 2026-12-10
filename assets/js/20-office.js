/* Office: a live isometric 3D office with four areas (Design Studio, Web Dev Lab, Research & Analysis, Lounge).
   Every AI model has its own chair at its own desk and stays in it: it works from the chair and shows what it is doing right now.
   The status card appears at the desk of the AI that does the step, whichever stage it is. It reads the Pipeline panel (#pipe),
   so it needs no change to the run code. Stages come from config/pipeline.json (PIPE). Who sits where, and who walks over to
   whom when they must collaborate or fail over, lives in 21-office-life.js.
   No libraries, no emoji: SVG shapes only. */
(()=>{
const card=$('offcard');if(!card)return;
const sc=$('offsc'),lg=$('offlg'),hb=$('offst'),simBtn=$('offsim'),fsBtn=$('offfs'),otbBtn=document.querySelector('#otb [data-v="office"]');

/* ---------- projection ---------- */
const S=32,Z=34,W=22,D=17,H=3.8,OX=40+D*S,OY=150,VW=1330,VH=810;
const f1=n=>n.toFixed(1);
const P=(x,y,z=0)=>[OX+(x-y)*S,OY+(x+y)*S/2-z*Z];
const pt=(x,y,z=0)=>{const p=P(x,y,z);return f1(p[0])+','+f1(p[1])};
const hx=h=>[1,3,5].map(i=>parseInt(h.slice(i,i+2),16));
const sh=(h,f)=>'#'+hx(h).map(v=>Math.max(0,Math.min(255,Math.round(v*f))).toString(16).padStart(2,'0')).join('');
const pg=(a,f,x='')=>`<polygon points="${a.map(p=>pt(p[0],p[1],p[2])).join(' ')}" fill="${f}" ${x}/>`;
const bx=(x,y,z,w,d,h,c,x2='')=>pg([[x,y,z+h],[x+w,y,z+h],[x+w,y+d,z+h],[x,y+d,z+h]],sh(c,1.1),x2)
  +pg([[x,y+d,z],[x+w,y+d,z],[x+w,y+d,z+h],[x,y+d,z+h]],sh(c,.93),x2)
  +pg([[x+w,y,z],[x+w,y+d,z],[x+w,y+d,z+h],[x+w,y,z+h]],sh(c,.76),x2);
/* flat drawings: on a face that looks along +y (gY), on the left wall (gX), on a face that looks along +x (gXr), on the floor (gF) */
const gY=(y0,x0,z0,inner,x2='')=>`<g transform="matrix(${S} ${S/2} 0 ${Z} ${f1(OX+(x0-y0)*S)} ${f1(OY+(x0+y0)*S/2-z0*Z)})" ${x2}>${inner}</g>`;
const gX=(y1,z0,inner,x2='')=>`<g transform="matrix(${S} ${-S/2} 0 ${Z} ${f1(OX-y1*S)} ${f1(OY+y1*S/2-z0*Z)})" ${x2}>${inner}</g>`;
const gXr=(x0,y0,z0,inner,x2='')=>`<g transform="matrix(${-S} ${S/2} 0 ${Z} ${f1(OX+(x0-y0)*S)} ${f1(OY+(x0+y0)*S/2-z0*Z)})" ${x2}>${inner}</g>`;
const gF=(x0,y0,inner,x2='')=>`<g transform="matrix(${S} ${S/2} ${-S} ${S/2} ${f1(OX+(x0-y0)*S)} ${f1(OY+(x0+y0)*S/2-.012*Z)})" ${x2}>${inner}</g>`;
const rnd=(()=>{let s=11;return()=>(s=(s*16807)%2147483647)/2147483647})();

/* ---------- areas and desks ---------- */
const PX=(typeof PIPEX!=='undefined'&&PIPEX&&PIPEX.order&&PIPEX.stages)?PIPEX:{order:[],stages:{}};
const COL={ux:'#ff7aa8',frontend:'#4da3ff',backend:'#41d19b',security:'#ffb23e',qa:'#a98bff'},PAL=['#2ed0d8','#ff8a5c','#9bd34a','#ff7aa8','#4da3ff','#a98bff','#ffb23e','#41d19b'];
/* each area has three desk places; the third one is staggered so name tags never cover a neighbour */
const ZONES={
  design:{name:'DESIGN STUDIO',role:'Visual designer',slots:[[1.0,1.6],[3.9,1.6],[1.5,4.6]]},
  dev:{name:'WEB DEV LAB',role:'Web developer',slots:[[8.0,1.6],[10.9,1.6],[8.5,4.6]]},
  research:{name:'RESEARCH & ANALYSIS',role:'Researcher / analyzer',slots:[[8.0,7.0],[10.9,7.0],[8.5,9.9]]},
  ops:{name:'AI OPS FLOOR',role:'AI operator',slots:[[14.9,5.8],[18.5,5.8],[14.9,9.4],[18.5,9.4]]}};
const ZMAP={ux:'design',frontend:'dev',backend:'dev',security:'research',qa:'research'},ZCYC=['dev','design','research'];
const used={design:0,dev:0,research:0,ops:0};
const AG=[];PX.order.forEach((k,i)=>{
  const s=PX.stages[k]||{};let z=ZMAP[k]||ZCYC[i%3];
  if(used[z]>=3)z=Object.keys(used).find(q=>used[q]<3);if(!z)return;
  const sl=ZONES[z].slots[used[z]++];
  AG.push({i,id:k,label:s.label||k,tag:s.tag||'',zone:z,role:ZONES[z].role,c:COL[k]||PAL[i%PAL.length],x:sl[0],y:sl[1]})});
const en=id=>typeof pcOn==='function'?pcOn(id):((PX.stages[id]||{}).on!==false);

/* ---------- people (shared with the walking mates) ---------- */
const SKIN=['#f1c9a5','#d9a47a','#8d5a3b','#f6d8bd','#c68b5f','#e8b88f','#a8714a','#fbdcc4'],HAIR=['#2b1d16','#6b3f1f','#17171c','#b5762f','#4a2c2a','#d8b45a','#3a2a52','#7a3b22'],FEM=[1,0,0,1,0,1,0,1];
/* head in screen space: round head, hair, no face (like the reference drawings); back=true shows the back of the head */
function head(cx,cy,z,sk,hr,fem,st,back){
  const h=P(cx,cy,z),sd=sh(sk,.86);
  const longs=fem?`<rect x="-10.6" y="-6" width="5" height="21" rx="2.5" fill="${hr}"/><rect x="5.6" y="-6" width="5" height="21" rx="2.5" fill="${hr}"/><circle r="9.6" cy="-.6" fill="${hr}"/>`:'';
  const cap=fem?`<path d="M-9.2 -1 C-10 -13 10 -13 9.2 -1 C6 -7 -2 -8.6 -9.2 -1Z" fill="${hr}"/>`
    :st?`<path d="M-9 -1.5 C-10 -12.5 10 -12.5 9 -1.5 C6 -6.5 -6 -6.5 -9 -1.5Z" fill="${hr}"/><path d="M-4 -10.5 C0 -14 6 -12 7 -9 Z" fill="${hr}"/>`
    :`<path d="M-9 -1 C-9.6 -12 9.6 -12 9 -1 C6 -5.5 -6 -5.5 -9 -1Z" fill="${hr}"/>`;
  const top=back?`<circle r="9.5" cy="-.4" fill="${hr}"/>`+(fem?`<rect x="-9.6" y="-2" width="19.2" height="17" rx="6" fill="${hr}"/>`:''):cap;
  return `<g transform="translate(${f1(h[0])} ${f1(h[1])})"><g class="hd">${back?'':longs}<rect x="-2.8" y="5" width="5.6" height="7" fill="${sd}"/><circle r="8.6" fill="${sk}"/><circle cx="-8.4" cy="1.2" r="1.9" fill="${sd}"/><circle cx="8.4" cy="1.2" r="1.9" fill="${sd}"/>${top}</g></g>`}
/* front of the jacket: shirt, tie (men) or neckline (women); seen from +y (frontY) or from +x (frontX) */
const frontInner=(fem,sk,c)=>fem?`<path d="M.15 0 L.37 0 L.26 .16Z" fill="${sk}"/>`
  :`<path d="M.13 0 L.39 0 L.26 .34Z" fill="#fff"/><path d="M.235 .05 L.285 .05 L.3 .3 L.26 .42 L.22 .3Z" fill="${sh(c,.45)}"/><path d="M.13 0 L.22 .3 L.13 .36 M.39 0 L.3 .3 L.39 .36" stroke="${sh(c,.7)}" stroke-width=".025" fill="none"/>`;
const frontY=(cx,cy,z,fem,sk,c)=>gY(cy+.17,cx-.26,z,frontInner(fem,sk,c));
const frontX=(cx,cy,z,fem,sk,c)=>gXr(cx+.17,cy-.26,z,frontInner(fem,sk,c));
function seatedFor(L,cx,cy){
  const c=L.c,fem=!!L.fem,sk=L.sk,hr=L.hr,tr=L.tr||(fem?'#3a4580':'#2b3566'),sl=fem?sk:c;
  let legs='';[-.17,.17].forEach(d=>{legs+=bx(cx+d-.1,cy-.1,.58,.2,.62,.2,tr)+bx(cx+d-.1,cy+.44,.1,.2,.18,.5,tr)+bx(cx+d-.11,cy+.4,0,.22,.34,.1,'#242a52')});
  const up=bx(cx-.26,cy-.17,.6,.52,.34,.7,c)+frontY(cx,cy,1.3,fem,sk,c)
    +bx(cx-.38,cy-.08,.92,.12,.15,.38,c)+bx(cx+.26,cy-.08,.92,.12,.15,.38,c)+(fem?bx(cx-.38,cy-.08,.92,.12,.15,.18,sk)+bx(cx+.26,cy-.08,.92,.12,.15,.18,sk):'')
    +head(cx,cy,1.66,sk,hr,fem,!!L.st);
  /* each arm is its own group so the two hands can type one after the other */
  const faL=bx(cx-.25,cy+.04,.88,.11,.62,.1,sl)+bx(cx-.26,cy+.62,.87,.13,.14,.07,sk),faR=bx(cx+.14,cy+.04,.88,.11,.62,.1,sl)+bx(cx+.13,cy+.62,.87,.13,.14,.07,sk);
  const bp=P(cx,cy,2.62),tb=`<g class=\"tb\" transform=\"translate(${f1(bp[0]+15)} ${f1(bp[1]-16)})\"><rect x=\"-14\" y=\"-8\" width=\"28\" height=\"16\" rx=\"8\" fill=\"#fff\" stroke=\"${c}\" stroke-width=\"1.6\"/><circle class=\"td1\" cx=\"-7\" cy=\"0\" r=\"2.4\" fill=\"${c}\"/><circle class=\"td2\" cx=\"0\" cy=\"0\" r=\"2.4\" fill=\"${c}\"/><circle class=\"td3\" cx=\"7\" cy=\"0\" r=\"2.4\" fill=\"${c}\"/></g>`;
  return {legs,up:`<g class="hm">${up}${tb}</g>`,fa:`<g class="fa faL">${faL}</g><g class="fa faR">${faR}</g>`}}
/* high-back office chair with five-star base (like the reference) */
function chair(cx,cy){
  let b='';for(let k=0;k<5;k++){const a=k*1.2566+.3,ex=cx+.56*Math.cos(a),ey=cy+.56*Math.sin(a),p=P(cx,cy,.1),q=P(ex,ey,.05);b+=`<line x1="${f1(p[0])}" y1="${f1(p[1])}" x2="${f1(q[0])}" y2="${f1(q[1])}" stroke="#3b4260" stroke-width="3" stroke-linecap="round"/><circle cx="${f1(q[0])}" cy="${f1(q[1]+1.5)}" r="2.4" fill="#262c47"/>`}
  return b+bx(cx-.06,cy-.06,.08,.12,.12,.38,'#5a6285')+bx(cx-.4,cy-.38,.44,.8,.76,.14,'#8190cc')+bx(cx-.4,cy-.52,.58,.8,.16,.95,'#6f7fc0')+bx(cx-.3,cy-.4,.74,.6,.04,.35,'#8d9bd6')}

/* ---------- desk props for each area ---------- */
function props(a,x,y){
  const c=a.c;
  if(a.zone==='design')return bx(x+.18,y+.5,.85,.5,.34,.025,'#2d3550')+bx(x+.35,y+.62,.875,.26,.03,.02,c)
    +[['#ff7aa8',0],['#ffd36b',.13],['#4da3ff',.26],['#41d19b',.39]].map(q=>bx(x+1.62,y+.18+q[1],.85,.1,.1,.05,q[0])).join('');
  if(a.zone==='dev')return bx(x+1.5,y+.18,.85,.5,.06,.55,'#2b2f3a')+bx(x+1.7,y+.2,.85,.1,.1,.08,'#2b2f3a')+gY(y+.24,x+1.5,1.4,`<circle class="lgo" cx=".25" cy=".2" r=".05"/>`)
    +bx(x+1.62,y+.55,.85,.12,.12,.15,'#fff');
  const lamp=P(x+1.75,y+.3,1.32);
  return bx(x+.18,y+.5,.85,.42,.32,.04,'#fff')+bx(x+.22,y+.54,.89,.42,.32,.04,'#e6ebfa')+bx(x+.26,y+.58,.93,.36,.26,.03,'#fff')
    +bx(x+1.7,y+.24,.85,.14,.14,.4,'#4a4f5c')+`<ellipse cx="${f1(lamp[0])}" cy="${f1(lamp[1])}" rx="9" ry="5" fill="${c}"/>`
    +bx(x+1.45,y+.6,.85,.16,.16,.03,'#fff')}
function station(a){
  const x=a.x,y=a.y,cx=x+1.0,cy=y-.25,c=a.c,r=P(cx,cy,.58),b=P(x+1.1,y+.4,.9);a.cx=cx;a.cy=cy;
  const dc=P(cx,cy,.01);
  const disc=`<ellipse class="disc" cx="${f1(dc[0])}" cy="${f1(dc[1]+2)}" rx="44" ry="22"/>`;
  const desk=bx(x+.05,y+.06,0,.07,.88,.78,'#b9c2e8')+bx(x+1.88,y+.06,0,.07,.88,.78,'#b9c2e8')
    +bx(x,y,.78,2.0,1.0,.07,'#eef1fb')+bx(x,y+.96,.7,2.0,.04,.15,c)
    +bx(x+.25,y+.2,.85,.2,.2,.17,'#e7e9f3')+`<g transform="translate(${P(x+.35,y+.3,1.04).map(f1).join(' ')})"><ellipse cx="-3" cy="-6" rx="3" ry="7" transform="rotate(-25)" fill="#3b8a3e"/><ellipse cx="3" cy="-6" rx="3" ry="7" transform="rotate(25)" fill="#4f9a4a"/><ellipse cx="0" cy="-8" rx="3" ry="8" fill="#4f9a4a"/></g>`
    +props(a,x,y);
  const lap=bx(x+.72,y+.38,.85,.62,.4,.03,'#aab2cc');
  const lid=bx(x+.72,y+.78,.85,.62,.04,.42,'#8e98b8')+gY(y+.82,x+.72,1.25,`<ellipse class="lgo" cx=".31" cy=".2" rx=".07" ry=".05"/>`);
  const fx=[0,1,2].map(i=>`<rect class="fp" x="${f1(b[0]-12+i*10)}" y="${f1(b[1]-22)}" width="5" height="3" rx="1" fill="${c}" opacity="0"/>`).join('');
  const aura=pg([[x-.3,y-1.0,.012],[x+2.3,y-1.0,.012],[x+2.3,y+1.5,.012],[x-.3,y+1.5,.012]],c,'class="aura"');
  return {svg:`<g class="st" data-id="${a.id}" data-st="idle" tabindex="0" role="button" aria-label="${a.label}"><title>${a.label}</title>${aura}${disc}${chair(cx,cy)}<g class="o-legs"></g><g class="o-up"></g>${desk}${lap}<g class="o-fa"></g>${lid}${fx}</g>`,r}}

/* ---------- furniture and decoration ---------- */
function brickWall(){
  let s=pg([[0,0,0],[0,D,0],[0,D,H],[0,0,H]],'#6e3225'),rows=Math.ceil(H/.26);
  for(let c=0;c<rows;c++){const z=c*.26,off=(c%2)*.3;
    for(let y=-.6+off;y<D;y+=.6){const a=Math.max(0,y),b=Math.min(D,y+.6),t=Math.min(H,z+.26);if(b-a<.05)continue;
      s+=pg([[0,a,z],[0,b,z],[0,b,t],[0,a,t]],sh('#a44f38',.82+rnd()*.34),'stroke="#6e3225" stroke-width=".7"')}}
  return s}
function windowL(a,b){
  const z0=.95,z1=2.95,m=(a+b)/2,zm=(z0+z1)/2;
  return pg([[0,a-.1,.85],[0,b+.1,.85],[0,b+.1,z1+.1],[0,a-.1,z1+.1]],'#f6f0e4')
    +pg([[0,a,z0],[0,b,z0],[0,b,z1],[0,a,z1]],'url(#offSky)')
    +`<path d="M${pt(0,m,z0)} L${pt(0,m,z1)} M${pt(0,a,zm)} L${pt(0,b,zm)}" stroke="#f6f0e4" stroke-width="3" fill="none"/>`
    +bx(0,a-.12,.85,.28,b-a+.24,.07,'#efe7da')}
function lightOn(a,b){return pg([[0,a,.015],[0,b,.015],[3.1,b+2.3,.015],[3.1,a+2.3,.015]],'rgba(255,248,220,.14)')}
function plant(x,y,k=1,z=0){
  const c=P(x+.25*k,y+.25*k,z+.5*k);let g='';
  for(let i=0;i<9;i++){const a=-72+i*18,l=(24+rnd()*16)*k;g+=`<ellipse cx="0" cy="${f1(-l*.6)}" rx="${f1(5.2*k)}" ry="${f1(l*.6)}" transform="rotate(${a})" fill="${i%2?'#4f9a4a':'#3b8a3e'}"/>`}
  return bx(x,y,z,.5*k,.5*k,.5*k,'#f2efe9')+`<g transform="translate(${f1(c[0])} ${f1(c[1]-3*k)})">${g}</g>`}
function cooler(x,y){const c=P(x+.25,y+.25,1.2);return bx(x,y,0,.5,.5,.95,'#f4f6f8')+`<ellipse cx="${f1(c[0])}" cy="${f1(c[1]+2)}" rx="9" ry="5" fill="#4f9fe6"/><rect x="${f1(c[0]-9)}" y="${f1(c[1]-14)}" width="18" height="16" fill="#6bb4ee"/><ellipse cx="${f1(c[0])}" cy="${f1(c[1]-14)}" rx="9" ry="5" fill="#9ccdf4"/>`}
function lounge(){
  const o='#e8742c',cup=P(1.95,7.9,.38);
  return bx(.45,6.9,0,.9,2.2,.42,o)+bx(.45,6.9,.42,.28,2.2,.55,o)+bx(.45,6.9,.42,.9,.24,.24,sh(o,.92))+bx(.45,8.86,.42,.9,.24,.24,sh(o,.92))
   +bx(.76,7.18,.42,.58,.82,.12,'#f39a4f')+bx(.76,8.02,.42,.58,.8,.12,'#f39a4f')
   +bx(1.55,7.45,0,.8,.95,.34,'#f4efe6')+bx(1.7,7.7,.34,.3,.22,.03,'#c7ccd4')+bx(1.7,7.7,.37,.3,.03,.2,'#aeb4be')+bx(2.05,8.0,.34,.12,.12,.1,'#fff')
   +bx(.5,9.3,0,.8,.8,.38,o)+bx(.5,9.3,.38,.26,.8,.45,o)}
function whiteboard(x,y){
  const inner=`<rect width="2.2" height="1.45" fill="#fff" stroke="#c9d0ea" stroke-width=".04"/><circle cx=".5" cy=".55" r=".3" fill="#e8742c"/><path d="M.5 .55 L.5 .25 A.3 .3 0 0 1 .78 .66Z" fill="#2f6fd6"/><path d="M.5 .55 L.78 .66 A.3 .3 0 0 1 .3 .82Z" fill="#f2b134"/>`
   +[0,1,2,3,4].map(k=>`<rect x="${1.1+k*.19}" y="${(1.1-[.3,.5,.4,.7,.6][k]).toFixed(2)}" width=".12" height="${[.3,.5,.4,.7,.6][k]}" fill="${k%2?'#2f6fd6':'#3aa57a'}"/>`).join('')+`<path d="M1.05 .45 L1.4 .35 L1.75 .2 L2.05 .1" stroke="#d94f6a" stroke-width=".04" fill="none"/><path d="M.2 1.2 H2" stroke="#c9d0ea" stroke-width=".03"/>`;
  return bx(x+.1,y-.2,0,.06,.4,.5,'#b9c2e8')+bx(x+2.0,y-.2,0,.06,.4,.5,'#b9c2e8')+bx(x,y,.5,2.2,.07,1.45,'#dfe4f6')+gY(y+.07,x,1.95,inner)}
/* standing person for static decoration (the presenter) */
function presenter(x,y){
  const sk='#e8b88f',hr='#2b1d16',c='#4a63c9',tr='#2b3566';let s='';
  [-.12,.12].forEach(d=>{s+=bx(x+d-.09,y-.09,.1,.18,.18,.78,tr)+bx(x+d-.09,y-.09,0,.18,.3,.1,'#242a52')});
  s+=bx(x-.27,y-.17,.88,.54,.34,.7,c)+frontY(x,y,1.58,0,sk,c)+bx(x-.39,y-.08,.94,.12,.16,.64,c)
   +bx(x-.95,y-.06,1.36,.9,.11,.12,c)+bx(x-1.06,y-.06,1.35,.12,.12,.1,sk)+bx(x-1.18,y-.02,1.38,.14,.03,.03,'#d94f6a')
   +head(x,y,1.98,sk,hr,0,0);
  return `<g class="npc">${s}</g>`}
function easel(x,y){
  const art=`<rect width=".9" height="1.0" fill="#fff" stroke="#d9c9a8" stroke-width=".04"/><circle cx=".3" cy=".35" r=".2" fill="#ff7aa8"/><circle cx=".55" cy=".5" r=".22" fill="#4da3ff" opacity=".85"/><path d="M.1 .85 Q.3 .55 .5 .8 T.82 .72" stroke="#ffb23e" stroke-width=".07" fill="none"/><rect x=".62" y=".15" width=".18" height=".18" fill="#41d19b"/>`;
  return bx(x+.05,y-.1,0,.06,.06,.8,'#b98a52')+bx(x+.8,y-.1,0,.06,.06,.8,'#b98a52')+bx(x+.42,y+.12,0,.06,.06,.7,'#b98a52')+bx(x,y,.7,.9,.06,1.0,'#fff')+gY(y+.06,x,1.7,art)}
function racks(x,y){
  let s='';[0,.75].forEach((d,n)=>{
    let leds='';for(let r=0;r<9;r++){for(let q=0;q<4;q++)leds+=`<rect class="led l${(r+q+n)%3}" x="${(.06+q*.12).toFixed(2)}" y="${(.1+r*.2).toFixed(2)}" width=".06" height=".06" fill="${(r+q)%4===0?'#ff6b6b':'#5dffa8'}"/>`;leds+=`<rect x=".06" y="${(.2+r*.2).toFixed(2)}" width=".48" height=".03" fill="#1d2338"/>`}
    s+=bx(x+d,y,0,.6,.6,2.0,'#2b3350')+gY(y+.6,x+d,2.0,leds)});return s}
function glass(x,y0,y1){
  return pg([[x,y0,0],[x,y1,0],[x,y1,1.55],[x,y0,1.55]],'rgba(170,210,255,.2)','stroke="rgba(255,255,255,.65)" stroke-width="1"')
   +bx(x-.04,y0-.04,0,.08,.08,1.6,'#cfd8f3')+bx(x-.04,y1-.04,0,.08,.08,1.6,'#cfd8f3')+bx(x-.03,y0,1.55,.06,y1-y0,.05,'#e9efff')}
function researchBoard(x,y){
  let notes='';const cols=['#ffd36b','#ff9ec0','#8fd3ff','#b8f2c9','#ffd36b'];
  for(let i=0;i<9;i++)notes+=`<rect x="${(.25+(i%5)*.52+(i>4?.2:0)).toFixed(2)}" y="${(.2+Math.floor(i/5)*.5).toFixed(2)}" width=".34" height=".34" fill="${cols[i%5]}"/><rect x="${(.3+(i%5)*.52+(i>4?.2:0)).toFixed(2)}" y="${(.28+Math.floor(i/5)*.5).toFixed(2)}" width=".22" height=".03" fill="#9a8a5a"/>`;
  let bars='';[.35,.6,.45,.8,.55,.9,.65].forEach((h,k)=>{bars+=`<rect class="bar b${k%3}" x="${(2.95+k*.2).toFixed(2)}" y="${(1.55-h).toFixed(2)}" width=".13" height="${h}" fill="${k%2?'#2f6fd6':'#3aa57a'}"/>`});
  const inner=`<rect width="4.4" height="1.75" fill="#f4f1e8" stroke="#c9c2ac" stroke-width=".05"/>${notes}<path d="M.4 .35 L1.3 .9 L2.1 .4 L2.5 1.0" stroke="#d94f6a" stroke-width=".03" fill="none"/><rect x="2.85" y=".15" width="1.4" height="1.45" fill="#fff" stroke="#c9d0ea" stroke-width=".03"/>${bars}<path d="M2.9 .3 L3.4 .45 L3.9 .25 L4.2 .4" stroke="#e8742c" stroke-width=".035" fill="none"/>`;
  return bx(x+.1,y-.2,0,.06,.4,.35,'#b9c2e8')+bx(x+4.2,y-.2,0,.06,.4,.35,'#b9c2e8')+bx(x,y,.35,4.4,.07,1.75,'#e8e3d3')+gY(y+.07,x,2.1,inner)}

function floor(){
  let s=pg([[-.3,-.3,0],[W,-.3,0],[W,D,0],[-.3,D,0]],'#a96f42');
  s+=pg([[-.3,D,-.45],[W,D,-.45],[W,D,0],[-.3,D,0]],'#d9b7b7')+pg([[W,-.3,-.45],[W,D,-.45],[W,D,0],[W,-.3,0]],'#b99393');
  for(let y=0,j=0;y<D;y+=.75,j++)s+=pg([[0,y,0],[W,y,0],[W,Math.min(D,y+.75),0],[0,Math.min(D,y+.75),0]],j%2?'#c18852':'#b97f4b');
  let seam='';for(let y=.75;y<D;y+=.75)seam+=`M${pt(0,y)} L${pt(W,y)} `;
  for(let y=0,j=0;y<D;y+=.75,j++)for(let x=(j%3)*1.4+.7;x<W;x+=2.6)seam+=`M${pt(x,y)} L${pt(x,Math.min(D,y+.75))} `;
  s+=`<path d="${seam}" stroke="rgba(60,30,10,.22)" stroke-width=".8" fill="none"/>`;
  /* area carpets and names painted on the floor */
  let stripes='';['#ffb3c8','#ffe29a','#a9d4ff','#c9f0d6'].forEach((q,i)=>{stripes+=`<rect x="0" y="${i*1.2}" width="5.8" height="1.2" fill="${q}"/>`});
  s+=gF(.6,.5,`<g opacity=".72">${stripes}</g><rect width="5.8" height="4.8" fill="none" stroke="#fff" stroke-width=".07" opacity=".8"/>`);
  let grid='';for(let i=0;i<=9;i++)grid+=`<path d="M${(i*.64).toFixed(2)} 0 V4.8 M0 ${(i*.55).toFixed(2)} H5.8" stroke="#5f7fc8" stroke-width=".02" opacity=".55"/>`;
  s+=gF(7.6,.5,`<rect width="5.8" height="4.8" fill="#2c3753" opacity=".86"/>${grid}<rect width="5.8" height="4.8" fill="none" stroke="#7fa2ff" stroke-width=".06" opacity=".8"/>`);
  s+=gF(7.6,6.5,`<rect width="5.8" height="4.2" fill="#cfe1da" opacity=".9"/><path d="M.3 3.6 L1.5 2.6 L2.6 3.0 L3.8 1.6 L5.4 1.0" stroke="#6aa795" stroke-width=".06" fill="none" opacity=".7"/><rect width="5.8" height="4.2" fill="none" stroke="#fff" stroke-width=".07" opacity=".8"/>`);
  s+=pg([[.3,6.7,.012],[4.6,6.7,.012],[4.6,10.5,.012],[.3,10.5,.012]],'#f08a3c','opacity=".5"');
  /* server room: dark tiles with a grid */
  let sg='';for(let i=0;i<=15;i++)sg+=`<path d="M${(i*.5).toFixed(2)} 0 V3.4 M0 ${(i*.5).toFixed(2)} H7.6" stroke="#5f7fc8" stroke-width=".02" opacity=".45"/>`;
  s+=gF(14.2,.4,`<rect width="7.6" height="3.4" fill="#1f2a44" opacity=".92"/>${sg}<rect width="7.6" height="3.4" fill="none" stroke="#7fa2ff" stroke-width=".06" opacity=".8"/>`);
  /* AI ops floor */
  s+=gF(14.2,4.4,`<rect width="7.6" height="6.5" fill="#dfe6f7" opacity=".92"/><rect y="3.2" width="7.6" height=".06" fill="#fff" opacity=".7"/><rect width="7.6" height="6.5" fill="none" stroke="#fff" stroke-width=".07" opacity=".85"/>`);
  /* pantry: checker tiles */
  let ck='';for(let i=0;i<11;i++)for(let j=0;j<10;j++)if((i+j)%2===0)ck+=`<rect x="${i*.5}" y="${j*.5}" width=".5" height=".5" fill="#d9d2c3"/>`;
  s+=gF(.5,11.6,`<rect width="5.5" height="5" fill="#f4f1ea"/>${ck}<rect width="5.5" height="5" fill="none" stroke="#fff" stroke-width=".07" opacity=".85"/>`);
  /* meeting room */
  s+=gF(6.6,11.6,`<rect width="5.7" height="5" fill="#9fb2e6" opacity=".6"/><rect x=".5" y=".5" width="4.7" height="4" fill="none" stroke="#fff" stroke-width=".05" opacity=".7"/><rect width="5.7" height="5" fill="none" stroke="#fff" stroke-width=".07" opacity=".85"/>`);
  /* library: warm carpet with a rug */
  s+=gF(12.9,11.6,`<rect width="4.7" height="5" fill="#cdb9a0" opacity=".85"/><rect x=".9" y="2.2" width="2.9" height="2.2" rx=".2" fill="#a86b5a" opacity=".8"/><rect x="1.05" y="2.35" width="2.6" height="1.9" rx=".15" fill="none" stroke="#f3d9b8" stroke-width=".05"/><rect width="4.7" height="5" fill="none" stroke="#fff" stroke-width=".07" opacity=".85"/>`);
  /* restroom and reception: light tiles, ASAS rug at the door */
  s+=gF(18.2,11.5,`<rect width="3.8" height="5.1" fill="#e8eef5" opacity=".95"/><rect x=".5" y="2.0" width="2.8" height="1.2" rx=".15" fill="#2f6fd6" opacity=".7"/><text x="1.9" y="2.8" font-size=".5" font-weight="800" text-anchor="middle" fill="#fff">ASAS</text><rect width="3.8" height="5.1" fill="none" stroke="#fff" stroke-width=".07" opacity=".85"/>`);
  const lab=(x,y,t,c)=>gF(x,y,`<text class="flt" x="0" y=".42" font-size=".4" fill="${c}">${t}</text>`);
  return s}
function walls(){
  return brickWall()
   +pg([[0,0,0],[W,0,0],[W,0,H],[0,0,H]],'#ece7e2')
   +pg([[0,0,0],[W,0,0],[W,0,.16],[0,0,.16]],'#d6cec6')+pg([[0,0,0],[0,D,0],[0,D,.16],[0,0,.16]],'#7e3a2b')
   +pg([[-.3,-.3,H],[0,-.3,H],[0,D,H],[-.3,D,H]],'#ecc8c8')+pg([[-.3,-.3,H],[W,-.3,H],[W,0,H],[-.3,0,H]],'#f3d8d8')
   +pg([[-.3,D,0],[0,D,0],[0,D,H],[-.3,D,H]],'#c99d9d')+pg([[W,-.3,0],[W,0,0],[W,0,H],[W,-.3,H]],'#b98f8f')}
function tv(){
  const body=`<rect width="2.6" height="1.45" rx=".07" fill="#12141a"/><rect x=".07" y=".07" width="2.46" height="1.31" rx=".04" fill="#0e1a2c"/>`
   +`<text x=".17" y=".34" font-size=".21" font-weight="700" fill="#7fe3d2" class="otx">AI LAB / LIVE</text><circle class="tvdot" cx="2.33" cy=".27" r=".065" fill="#5dffa8"/>`
   +`<text id="offTvA" x=".17" y=".6" font-size=".14" fill="#ffd36b" class="otx">Standing by</text>`
   +`<text id="offTvB" x=".17" y=".86" font-size=".115" fill="#cfe3ff" class="otx"></text><text id="offTvC" x=".17" y="1.06" font-size=".115" fill="#cfe3ff" class="otx"></text><text id="offTvD" x=".17" y="1.26" font-size=".115" fill="#9fb4d6" class="otx"></text>`;
  return gX(6.4,3.0,body)}
function codeScreen(x0,w,id){
  let lines='';const cl=['#7fe3d2','#ffd36b','#ff9ec0','#8fb4ff','#b8f2c9'];
  for(let i=0;i<20;i++){const ind=(i%5)*.12,len=.35+((i*37)%9)/9*(w-.9);lines+=`<rect x="${(.18+ind).toFixed(2)}" y="${(.3+(i%10)*.11).toFixed(2)}" width="${Math.min(len,w-.5-ind).toFixed(2)}" height=".05" rx=".02" fill="${cl[(i*3)%5]}"/>`}
  const inner=`<defs><clipPath id="${id}"><rect x=".08" y=".22" width="${w-.16}" height=".84"/></clipPath></defs><rect width="${w}" height="1.15" rx=".06" fill="#12141a"/><rect x=".05" y=".05" width="${w-.1}" height="1.05" rx=".04" fill="#0d1526"/><circle cx=".15" cy=".14" r=".03" fill="#ff6b6b"/><circle cx=".25" cy=".14" r=".03" fill="#ffd36b"/><circle cx=".35" cy=".14" r=".03" fill="#5dffa8"/><g clip-path="url(#${id})"><g class="code">${lines}</g></g>`;
  return gY(0,x0,3.6,inner)}
function wallArt(){
  const clock=`<circle cx=".4" cy=".4" r=".4" fill="#fff" stroke="#e8742c" stroke-width=".07"/><line id="offHr" x1=".4" y1=".4" x2=".4" y2=".18" stroke="#222" stroke-width=".05" stroke-linecap="round"/><line id="offMn" x1=".4" y1=".4" x2=".4" y2=".1" stroke="#222" stroke-width=".035" stroke-linecap="round"/><circle cx=".4" cy=".4" r=".035" fill="#e8742c"/>`;
  const pal=['#ff7aa8','#ffb23e','#ffd36b','#41d19b','#4da3ff','#a98bff','#2ed0d8','#ff8a5c'];let sw='';
  pal.forEach((q,i)=>{sw+=`<rect x="${(.15+i*.56).toFixed(2)}" y=".15" width=".48" height=".48" fill="${q}"/><rect x="${(.15+i*.56).toFixed(2)}" y=".63" width=".48" height=".12" fill="#fff"/>`;sw+=`<rect x="${(.15+i*.56).toFixed(2)}" y=".85" width=".48" height=".48" fill="${sh(q,.78)}"/><rect x="${(.15+i*.56).toFixed(2)}" y="1.33" width=".48" height=".12" fill="#fff"/>`});
  const board=`<rect width="4.7" height="1.6" rx=".05" fill="#f7f3ea" stroke="#d9cfb8" stroke-width=".05"/>${sw}`;
  const plaque=(t,w)=>`<rect width="${w}" height=".5" rx=".08" fill="#1f2740"/><text x="${w/2}" y=".35" font-size=".26" font-weight="800" text-anchor="middle" fill="#7fe3d2">${t}</text>`;
  const post=`<rect width="1.5" height="1.9" fill="#fff" stroke="#d9cfb8" stroke-width=".05"/><rect x=".15" y=".15" width="1.2" height=".8" fill="#4da3ff"/><circle cx=".75" cy=".55" r=".25" fill="#ffd36b"/><rect x=".2" y="1.1" width="1.1" height=".08" fill="#9aa3b2"/><rect x=".2" y="1.3" width=".8" height=".08" fill="#9aa3b2"/>`;
  return gY(0,6.0,3.65,clock)+gY(0,.6,3.55,board)+codeScreen(7.9,2.4,'offCpA')+codeScreen(10.5,1.7,'offCpB')
   +codeScreen(14.6,2.6,'offCpC')+codeScreen(17.5,2.6,'offCpD')+gY(0,20.0,3.55,'<g>'+codeBlock()+'</g>')+gY(0,14.7,2.2,plaque('SERVER ROOM',2.3))+gY(0,20.1,2.2,plaque('ALL SYSTEMS OK',1.7))
   +gY(0,13.5,3.5,post)
   +gX(15.1,2.75,plaque('PANTRY',1.7))+gX(14.8,2.2,`<rect width="2.0" height=".9" rx=".05" fill="#f3efe6" stroke="#d9cfb8" stroke-width=".04"/><path d="M1 0 V.9" stroke="#d9cfb8" stroke-width=".04"/><circle cx=".9" cy=".45" r=".04" fill="#9aa3b2"/><circle cx="1.1" cy=".45" r=".04" fill="#9aa3b2"/>`)}
function codeBlock(){return '<rect width="1.3" height=".9" rx=".05" fill="#12141a"/><rect x=".1" y=".15" width=".8" height=".05" fill="#7fe3d2"/><rect x=".1" y=".3" width=".6" height=".05" fill="#ffd36b"/><rect x=".1" y=".45" width=".9" height=".05" fill="#ff9ec0"/><rect x=".1" y=".6" width=".5" height=".05" fill="#8fb4ff"/>'}


/* ---------- the rest of the building: server room, ops floor, meeting room, pantry, library, reception, restroom, print corner ---------- */
const BOOKC=['#d94f6a','#2f6fd6','#f2b134','#3aa57a','#8b5cf6','#e8742c','#2ed0d8','#c0642a'];
function glassY(y,x0,x1){
  return pg([[x0,y,0],[x1,y,0],[x1,y,1.55],[x0,y,1.55]],'rgba(170,210,255,.2)','stroke="rgba(255,255,255,.65)" stroke-width="1"')
   +bx(x0-.04,y-.04,0,.08,.08,1.6,'#cfd8f3')+bx(x1-.04,y-.04,0,.08,.08,1.6,'#cfd8f3')+bx(x0,y-.03,1.55,x1-x0,.06,.05,'#e9efff')}
/* a plain chair that faces +y, -y, +x or -x (the back is on the other side) */
function chairF(cx,cy,face,c='#6f7fc0'){
  const seat=bx(cx-.34,cy-.34,.38,.68,.68,.1,sh(c,1.1))+bx(cx-.05,cy-.05,0,.1,.1,.38,'#3b4260');
  const back=face==='+y'?bx(cx-.34,cy-.44,.48,.68,.1,.62,c):face==='-y'?bx(cx-.34,cy+.34,.48,.68,.1,.62,c):face==='+x'?bx(cx-.44,cy-.34,.48,.1,.68,.62,c):bx(cx+.34,cy-.34,.48,.1,.68,.62,c);
  return seat+back}
function stool(x,y,c='#e8742c'){return bx(x-.05,y-.05,0,.1,.1,.4,'#3b4260')+bx(x-.22,y-.22,.4,.44,.44,.09,c)}
function armchair(x,y,c){return bx(x,y,0,.9,.8,.4,c)+bx(x,y-.12,.4,.9,.2,.6,sh(c,.9))+bx(x-.13,y-.12,.4,.14,.92,.28,sh(c,.82))+bx(x+.89,y-.12,.4,.14,.92,.28,sh(c,.82))}
function bookcase(x,y,w){
  let in_='<rect width="'+w+'" height="2" fill="#5a3a22"/>';
  for(let r=0;r<4;r++){let bx0=.08;const yy=.08+r*.48;
    while(bx0<w-.2){const bw=.07+rnd()*.1,bh=.3+rnd()*.1;in_+=`<rect x="${bx0.toFixed(2)}" y="${(yy+.4-bh).toFixed(2)}" width="${bw.toFixed(2)}" height="${bh.toFixed(2)}" fill="${BOOKC[Math.floor(rnd()*BOOKC.length)]}"/>`;bx0+=bw+.015}
    in_+=`<rect x="0" y="${(yy+.4).toFixed(2)}" width="${w}" height=".06" fill="#8a5a36"/>`}
  return bx(x,y,0,w,.5,2.0,'#8a5a36')+gY(y+.5,x,2.0,in_)}
function vending(x,y){
  const f='<rect width=".9" height="1.75" fill="#d94f4f"/><rect x=".08" y=".1" width=".55" height="1.1" fill="#12202f"/>'+[0,1,2].map(r=>[0,1,2].map(c=>`<rect x="${(.12+c*.17).toFixed(2)}" y="${(.16+r*.34).toFixed(2)}" width=".12" height=".24" fill="${BOOKC[(r*3+c)%8]}"/>`).join('')).join('')+'<rect x=".7" y=".2" width=".12" height=".5" fill="#9aa3b2"/><rect x=".1" y="1.35" width=".7" height=".28" fill="#12202f"/>';
  return bx(x,y,0,.9,.8,1.75,'#d94f4f')+gY(y+.8,x,1.75,f)}
function kitchenCounter(){
  return bx(.25,12.8,0,.8,2.0,.9,'#e8e4dc')+bx(.2,12.75,.9,.9,2.1,.06,'#b9bcc4')
   +bx(.35,13.0,.96,.4,.4,.45,'#2b2f3a')+bx(.35,13.05,1.2,.3,.3,.04,'#e8742c')   /* coffee machine */
   +bx(.35,13.75,.96,.5,.7,.03,'#9fb4c8')+bx(.3,14.0,.99,.12,.2,.28,'#c7ccd4')   /* sink and tap */
   +bx(.35,14.35,.96,.5,.38,.3,'#c7ccd4')}   /* microwave */
function fridge(){return bx(.25,11.9,0,.8,.8,2.05,'#dfe6ee')+bx(.95,11.95,1.1,.1,.06,.5,'#9aa3b2')}
function pantryTable(){return bx(2.35,13.55,.72,1.5,1.5,.08,'#f2efe9')+bx(3.0,14.2,0,.2,.2,.72,'#9aa3b2')}
function longTable(x,y,w,d){
  return bx(x+.1,y+.1,0,.14,.14,.72,'#9aa3b2')+bx(x+w-.24,y+.1,0,.14,.14,.72,'#9aa3b2')+bx(x+.1,y+d-.24,0,.14,.14,.72,'#9aa3b2')+bx(x+w-.24,y+d-.24,0,.14,.14,.72,'#9aa3b2')
   +bx(x,y,.72,w,d,.1,'#e9edf8')+bx(x+w/2-.3,y+d/2-.2,.82,.6,.4,.03,'#2b3350')}
function receptionDesk(x,y){
  const logo='<rect width="2.4" height="1" fill="#2f6fd6"/><text x="1.2" y=".62" font-size=".42" font-weight="800" text-anchor="middle" fill="#fff">ASAS</text>';
  return bx(x,y,0,2.4,.9,1.0,'#f4f6fb')+gY(y+.9,x,1.0,logo)+bx(x-.1,y-.1,1.0,2.6,1.1,.08,'#d8dff3')+bx(x+.5,y+.25,1.08,.5,.06,.4,'#2b2f3a')+bx(x+1.6,y+.3,1.08,.3,.2,.04,'#fff')}
function restroom(x,y){
  const d=(c,sym)=>`<rect width="1.1" height="1.1" rx=".05" fill="${c}"/>${sym}`;
  const man='<circle cx=".55" cy=".3" r=".11" fill="#fff"/><rect x=".45" y=".45" width=".2" height=".4" rx=".05" fill="#fff"/>',
        wom='<circle cx=".55" cy=".3" r=".11" fill="#fff"/><path d="M.55 .45 L.38 .9 H.72Z" fill="#fff"/>';
  const front=`<rect width="2.8" height="1.6" fill="#f2f4f8"/><g transform="translate(.15 .3)">${d('#6aa8e8',man)}</g><g transform="translate(1.55 .3)">${d('#f08ab0',wom)}</g><rect x="0" y="0" width="2.8" height=".28" fill="#cfd8f3"/><text x="1.4" y=".21" font-size=".2" font-weight="800" text-anchor="middle" fill="#5a6285">RESTROOM</text>`;
  return bx(x,y,0,2.8,1.8,1.6,'#f2f4f8')+gY(y+1.8,x,1.6,front)}
function printer(x,y){return bx(x,y,0,.8,.7,.85,'#d4d9e4')+bx(x+.05,y+.05,.85,.7,.6,.08,'#fff')+bx(x+.1,y+.1,.93,.5,.4,.04,'#e8eef9')+gY(y+.7,x,.8,'<rect x=".08" y=".08" width=".3" height=".12" fill="#2f9e5f"/>')}
function rackUnit(x,y){return bx(x,y,0,.9,.7,1.2,'#39415c')+gY(y+.7,x,1.2,'<rect x=".08" y=".1" width=".74" height=".1" fill="#5dffa8"/><rect x=".08" y=".3" width=".74" height=".1" fill="#4da3ff"/><rect x=".08" y=".5" width=".74" height=".1" fill="#ffd36b"/>')}
function coffeeTable(x,y){return bx(x,y,.3,1.0,.6,.06,'#c7a67a')+bx(x+.1,y+.1,0,.08,.08,.3,'#8a5a36')+bx(x+.82,y+.42,0,.08,.08,.3,'#8a5a36')+bx(x+.35,y+.2,.36,.18,.18,.1,'#fff')}
function floorLamp(x,y){const t=P(x,y,1.75);return bx(x-.06,y-.06,0,.12,.12,1.6,'#4a4f5c')+`<ellipse cx="${f1(t[0])}" cy="${f1(t[1])}" rx="11" ry="6" fill="#ffd36b"/>`}

/* ---------- depth ordering of the static pieces ---------- */
const ITEMS=[],OBS=[];
const item=(box,svg,obs=true)=>{ITEMS.push({box,k:box[2]+box[3],svg});if(obs)OBS.push(box)};
const behind=(a,b)=>a[2]<=b[0]||a[3]<=b[1];
function order(list){
  const n=list.length,out=[],ind=list.map(()=>0),adj=list.map(()=>[]);
  for(let i=0;i<n;i++)for(let j=i+1;j<n;j++){const ij=behind(list[i].box,list[j].box),ji=behind(list[j].box,list[i].box);
    if(ij&&!ji){adj[i].push(j);ind[j]++}else if(ji&&!ij){adj[j].push(i);ind[i]++}}
  const done=new Set();
  while(out.length<n){let best=-1;for(let i=0;i<n;i++)if(!done.has(i)&&ind[i]===0&&(best<0||list[i].k<list[best].k))best=i;
    if(best<0){for(let i=0;i<n;i++)if(!done.has(i)&&(best<0||list[i].k<list[best].k))best=i}
    done.add(best);out.push(list[best]);adj[best].forEach(j=>ind[j]--)}
  return out}

/* ---------- pop-up card (shown only while the AI at the desk is working) ---------- */
function tag(a,r){
  const w=160,h=54,tx=r[0]-w/2,ty=r[1]-58-h;
  return `<g class="tgp" transform="translate(${f1(tx)} ${f1(ty)})"><g class="tg" data-id="${a.id}" data-st="idle">`
   +`<rect class="tgb" width="${w}" height="${h}" rx="12" fill="rgba(255,255,255,.97)" stroke="${a.c}" stroke-width="2"/><path d="M${w/2-7} ${h} l7 8 l7 -8z" fill="rgba(255,255,255,.97)"/>`
   +`<circle class="tdot" cx="15" cy="15" r="5.2"/><text class="tn" x="27" y="19"></text>`
   +`<text class="tl" x="12" y="33" fill="${sh(a.c,.6)}"></text><text class="ta" x="12" y="46"></text>`
   +`<g class="ic ic-ok" transform="translate(${w-17} 17)"><circle r="8" fill="#2f9e5f"/><path d="M-3.8 .2 L-1.1 3 L4 -3" stroke="#fff" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round"/></g>`
   +`<g class="ic ic-err" transform="translate(${w-17} 17)"><circle r="8" fill="#e5484d"/><path d="M-3.3 -3.3 L3.3 3.3 M3.3 -3.3 L-3.3 3.3" stroke="#fff" stroke-width="2" stroke-linecap="round"/></g>`
   +`<g class="ic ic-fo" transform="translate(${w-17} 17)"><circle r="8" fill="#f08c1f"/><path d="M-3.8 0 H3.2 M.7 -3.3 L3.8 0 L.7 3.3" stroke="#fff" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round"/></g>`
   +`<g class="ic ic-run" transform="translate(${w-36} 17)"><circle class="d1" cx="0" cy="0" r="2.3"/><circle class="d2" cx="7" cy="0" r="2.3"/><circle class="d3" cx="14" cy="0" r="2.3"/></g></g></g>`}

/* ---------- area names ---------- */
function zonePills(){
  const zp=(x,y,t,c)=>{const p=P(x,y,0),w=t.length*6.3+18;return `<g class="zp" transform="translate(${f1(p[0])} ${f1(p[1])})"><rect x="${f1(-w/2)}" y="-9" width="${f1(w)}" height="17" rx="8.5" fill="${c}"/><text y="3.4" text-anchor="middle">${t}</text></g>`};
  return zp(4.7,3.1,'DESIGN STUDIO','#b5557a')+zp(11.0,3.35,'WEB DEV LAB','#3d56a8')+zp(12.1,9.5,'RESEARCH &amp; ANALYSIS','#3f7d6a')+zp(2.9,10.4,'LOUNGE','#c0642a')
   +zp(18.2,3.15,'SERVER ROOM','#3d56a8')+zp(17.7,10.95,'AI OPS FLOOR','#5a6fae')+zp(3.2,16.4,'PANTRY','#a07a3c')+zp(9.4,16.5,'MEETING ROOM','#3d56a8')+zp(15.2,16.5,'LIBRARY','#8a5a36')+zp(20.4,16.8,'RESTROOM','#5a6285')+zp(19.9,13.5,'RECEPTION','#2f6fd6')}

/* ---------- build ---------- */
const SPOTS=[];   /* places where office mates stop to talk: {g:group,x,y,face} */
function build(){
  ITEMS.length=0;OBS.length=0;
  AG.forEach(a=>{const s=station(a);a.r=s.r;item([a.x-.1,a.y-.85,a.x+2.1,a.y+1.1],s.svg)});
  item([.3,3.0,.9,3.6],plant(.3,3.0,1.1));
  item([4.9,3.5,5.9,4.2],easel(5.0,3.6));
  item([.3,5.65,.8,6.15],cooler(.3,5.65));
  item([.4,6.8,2.5,10.2],lounge(),false);OBS.push([.4,6.85,1.4,9.15],[1.5,7.4,2.4,8.4],[.45,9.25,1.35,10.15]);
  item([3.4,6.9,5.6,7.3],whiteboard(3.4,6.9));
  item([5.95,6.7,6.55,7.2],presenter(6.25,6.95));
  item([3.1,10.0,3.6,10.5],plant(3.1,10.0,1.0));
  item([12.4,.1,13.55,.7],racks(12.4,.1));
  item([13.0,4.7,13.5,5.2],plant(13.0,4.7,1.0));
  item([8.0,5.95,12.4,6.05],researchBoard(8.0,5.95));
  item([6.95,.4,7.05,4.0],glass(7.0,.4,4.0));
  /* server room */
  [15.0,17.0,19.2].forEach(x=>item([x,.2,x+1.35,.8],racks(x,.2)));
  item([14.3,2.7,15.2,3.4],rackUnit(14.3,2.7));item([20.6,2.7,21.5,3.4],rackUnit(20.6,2.7));
  item([14.15,3.75,17.6,3.85],glassY(3.8,14.2,17.6));item([18.8,3.75,21.85,3.85],glassY(3.8,18.8,21.8));
  /* AI ops floor: printer and plants (the four desks are made from ZONES.ops) */
  item([20.9,9.7,21.7,10.4],printer(20.9,9.7));item([21.0,5.0,21.5,5.5],plant(21.0,5.0,1.0));item([14.3,10.2,14.8,10.7],plant(14.3,10.2,1.0));
  /* pantry */
  item([.2,11.9,1.05,12.7],fridge());item([.2,12.75,1.1,14.85],kitchenCounter());
  item([2.35,13.55,3.85,15.05],pantryTable());
  [[2.0,14.3],[4.2,14.3],[3.1,13.1],[3.1,15.5]].forEach((q,i)=>item([q[0]-.22,q[1]-.22,q[0]+.22,q[1]+.22],stool(q[0],q[1],['#e8742c','#2f6fd6','#3aa57a','#d94f6a'][i])));
  item([4.6,11.8,5.5,12.6],vending(4.6,11.8));item([4.9,15.7,5.4,16.2],plant(4.9,15.7,1.0));
  /* meeting room */
  item([6.35,11.5,6.45,13.2],glass(6.4,11.5,13.2));item([6.35,14.6,6.45,16.5],glass(6.4,14.6,16.5));
  item([7.7,13.2,11.3,14.8],longTable(7.7,13.2,3.6,1.6));
  [8.4,9.5,10.6].forEach(x=>{item([x-.4,12.1,x+.4,12.9],chairF(x,12.6,'+y'));item([x-.4,15.1,x+.4,15.9],chairF(x,15.4,'-y'))});
  item([6.7,13.6,7.5,14.4],chairF(7.2,14.0,'+x'));item([11.5,13.6,12.3,14.4],chairF(11.9,14.0,'-x'));
  item([9.0,11.6,11.2,11.9],whiteboard(9.0,11.75));
  item([12.0,11.8,12.5,12.3],plant(12.0,11.8,1.0));item([12.0,16.0,12.5,16.5],plant(12.0,16.0,1.0));
  /* library */
  [13.1,14.8,16.5].forEach(x=>item([x,11.8,x+1.5,12.3],bookcase(x,11.8,1.5)));
  item([13.3,14.4,14.2,15.2],armchair(13.3,14.4,'#3aa57a'));item([16.0,14.4,16.9,15.2],armchair(16.0,14.4,'#d94f6a'));
  item([14.6,14.7,15.6,15.3],coffeeTable(14.6,14.7));item([13.0,15.9,13.4,16.3],floorLamp(13.2,16.1));
  /* restroom and reception */
  item([19.0,14.8,21.8,16.6],restroom(19.0,14.8));
  item([18.6,12.1,21.2,13.1],receptionDesk(18.6,12.2));
  item([18.2,15.2,18.7,15.7],plant(18.2,15.2,1.0));item([21.3,11.8,21.8,12.3],plant(21.3,11.8,1.0));
  const ord=order(ITEMS);
  sc.innerHTML=`<svg class="off-svg" viewBox="0 0 ${VW} ${VH}" preserveAspectRatio="xMidYMid meet" role="group" aria-label="3D office with a server room, AI ops floor, meeting room, pantry, library, reception and four work areas: each AI model sits at its own desk and walks over to a colleague only to collaborate or fail over">`
   +`<defs><linearGradient id="offSky" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#8fd0ff"/><stop offset="1" stop-color="#e6f6ff"/></linearGradient></defs>`
   +floor()+walls()+windowL(.9,2.7)+windowL(7.4,9.2)+windowL(15.0,16.4)+lightOn(.9,2.7)+lightOn(7.4,9.2)+lightOn(15.0,16.4)+wallArt()+tv()
   +`<g id="offDepth">${ord.map(o=>o.svg).join('')}</g><g id="offTags">${AG.map(a=>tag(a,a.r)).join('')}</g><g id="offZones">${zonePills()}</g><g id="offTop"></g></svg>`;
  const layer=$('offDepth');
  ord.forEach((o,i)=>{layer.children[i]._box=o.box});
  AG.forEach(a=>{const g=sc.querySelector(`.st[data-id="${a.id}"]`),t=sc.querySelector(`.tg[data-id="${a.id}"]`);
    a.g=g;a.t=t;g.style.setProperty('--d',(-((a.i+2)*1.73%7)).toFixed(2)+'s');a.tn=t.querySelector('.tn');a.tl=t.querySelector('.tl');a.ta=t.querySelector('.ta');a.ti=g.querySelector('title');a.occ=null;a.okAt=0;
    const o=g.querySelector('.o-legs'),u=g.querySelector('.o-up'),f=g.querySelector('.o-fa');
    a.setOcc=w=>{if(!w){o.innerHTML=u.innerHTML=f.innerHTML='';a.occ=null;return}const L=seatedFor(w.look,a.cx,a.cy);o.innerHTML=L.legs;u.innerHTML=L.up;f.innerHTML=L.fa;a.occ=w;a.occAt=Date.now()};
    a.raw='idle';a.sv=null;a.state='idle';a.owner=null;
    /* two places beside the chair where a visiting colleague stands (they face the person sitting there) */
    a.visit={x:a.x-.45,y:a.y-.15,face:'+x'};a.visit2={x:a.x-.45,y:a.y+.6,face:'+x'}});
  /* where colleagues stop to talk */
  const sp=(g,x,y,face)=>SPOTS.push({g,x,y,face,who:null});
  SPOTS.length=0;
  sp('lounge',2.0,6.9,'+y');sp('lounge',2.0,9.0,'-y');sp('lounge',3.1,7.9,'-x');
  sp('meet',4.0,8.6,'-y');sp('meet',5.0,8.6,'-y');
  sp('cool',1.4,5.9,'-x');
  sp('easel',4.3,3.9,'+x');sp('easel',5.4,4.8,'-y');
  sp('rack',13.35,1.3,'-y');sp('pantry',1.8,13.4,'-x');sp('pantry',3.4,12.4,'+y');sp('library',15.4,13.6,'+y');sp('reception',20.4,13.9,'+y');sp('meetrm',9.5,14.0,'+y');
  sp('board',9.0,5.5,'+y');sp('board',11.0,5.5,'+y');
  window.OFC={top:()=>$('offTop'),S,Z,W,D,OX,OY,P,bx,pg,sh,f1,head,frontY,frontX,seatedFor,AG,OBS,SPOTS,layer,card,sc,SKIN,HAIR,hooks:[],
    on(fn){this.hooks.push(fn)},emit(e){this.hooks.forEach(f=>f(e))}}}

/* ---------- state: what every AI model is doing, read from the Pipeline panel ---------- */
const ST={idle:'Idle',wait:'Waiting',run:'Busy',ok:'Done',err:'Error',fo:'Failover',off:'Off duty'};
const NM=typeof NAMES!=='undefined'?NAMES:{};
const NKEYS=Object.keys(NM).sort((p,q)=>NM[q].length-NM[p].length);
const keyOf=t=>{t=(t||'').trim();return NKEYS.find(k=>t.startsWith(NM[k]))||''};
const nameOf=k=>NM[k]||k||'AI';
const short=n=>String(n).replace(/ \(local\)/,'');
let SIM=null,simT=[],prevS=[],prevSt={},LOG=[],STEPS=[],HIST=false;   /* HIST: what the Pipeline panel shows is an old run (opened chat, reload), not something happening now */
/* one entry per (stage, AI) pair, in the order the pipeline runs them */
function readSteps(){
  const els=[...$('pipe').querySelectorAll('.step')];if(!els.length)return null;
  return els.map((el,i)=>{
    const ag=(el.className.match(/\ba-([\w-]+)/)||[])[1]||'',b=el.querySelector('.badge'),bc=b?b.className:'',sm=el.querySelector('small'),tx=sm?sm.textContent.replace(/\s+/g,' ').trim():'';
    const req=keyOf(tx);let used=req,st,model='';
    if(el.classList.contains('run'))st='run';else if(/\berr\b/.test(bc))st='err';
    else if(/\bfo\b/.test(bc)){st='fo';used=keyOf((b.textContent||'').replace(/^\s*Failover\s*/,''))||req}
    else if(/\bok\b/.test(bc))st='ok';else st='wait';
    const sg=tx.split(' · ');if(st!=='fo'&&sg[1]&&!/\d+ ms$/.test(sg[1])&&!/action/.test(sg[1]))model=sg[1];
    const ms=(tx.match(/(\d+) ms/)||[])[1];
    return{i,agent:ag,req,used,st,ms:ms?+ms:0,model}})}
/* one entry per pipeline STAGE (used for the counts, the TV and the log) */
function stationInfo(steps){
  const out={};
  PX.order.forEach(k=>{
    const ss=(steps||[]).filter(s=>s.agent===k);if(!ss.length){out[k]=null;return}
    const run=ss.find(s=>s.st==='run'),err=ss.find(s=>s.st==='err'),wait=ss.find(s=>s.st==='wait'),done=[...ss].reverse().find(s=>s.st==='ok'||s.st==='fo');
    out[k]={agg:run?'run':err?'err':wait?'wait':ss.some(s=>s.st==='fo')?'fo':'ok',cur:run||err||(wait&&!done?wait:done)||wait||ss[ss.length-1]}});
  return out}
/* one entry per DESK: what the AI sitting there is doing. The AI that does a step works from its own chair, whatever the stage is.
   A step that was handed to another AI (failover) shows at the desk of the AI that finished it. */
const seatOfKey=k=>{const f=window.OFC&&window.OFC.seatOf;return k&&f?f(k):null};
function seatInfo(steps){
  const out={};
  (steps||[]).forEach(s=>{
    if(!s||s.st==='wait')return;
    const seat=seatOfKey(s.st==='fo'?s.used:s.req)||AG.find(a=>a.id===s.agent);if(!seat)return;
    const o=out[seat.id];
    if(!o||(o.cur.st!=='run'&&(s.st==='run'||s.i>=o.cur.i)))out[seat.id]={agg:s.st,cur:s}});
  return out}
/* log rows: an icon for the kind of event, and every AI name in its own colour */
const LIC={run:'bi-play-circle-fill',ok:'bi-check-circle-fill',fo:'bi-arrow-left-right',err:'bi-exclamation-triangle-fill',chat:'bi-chat-dots-fill',info:'bi-dot'};
const escH=t=>String(t).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
function hl(msg){
  const names=Object.keys(NM).map(k=>[short(NM[k]),k]).sort((a,b)=>b[0].length-a[0].length);
  let h=escH(msg);
  names.forEach(([n,k])=>{const c=window.OFC&&OFC.brandOf?OFC.brandOf(k):'';h=h.replace(new RegExp('\\b'+n.replace(/[.*+?^${}()|[\]\\]/g,'\\$&')+'\\b','g'),m=>`<b class="ln" style="color:${c||'inherit'}">${m}</b>`)});
  return h}
const fmt=ms=>ms>=1000?(ms/1000).toFixed(1)+' s':ms+' ms';
const clip=(s,n)=>s.length>n?s.slice(0,n-1)+'…':s;
const hhmm=()=>new Date().toLocaleTimeString([],{hour:'2-digit',minute:'2-digit',second:'2-digit'});
function say(t,k,demo){LOG.unshift({t:hhmm(),m:(demo?'Demo: ':'')+t,k:k||'info',demo:!!demo});LOG.length=Math.min(LOG.length,30)}

/* pop-up above a desk: only while the AI sitting there is working (or has just finished, failed or asked for help) */
const stageOf=a=>{const s=a.sv&&a.sv.cur;return s&&PX.stages[s.agent]||{}};
const stageLabel=a=>stageOf(a).label||'';
function popup(a){
  const oc=a.occ,inf=a.sv,s=inf&&inf.cur,st=s?s.st:'idle',age=Date.now()-Math.max(a.okAt||0,a.occAt||0);
  const on=!!oc&&!!s&&(st==='run'||st==='err'||((st==='ok'||st==='fo')&&age<4200));
  const show=on||(!!oc&&!!a.peek);
  a.t.classList.toggle('show',show);
  if(!show)return;
  const stv=on?st:'idle';a.t.dataset.st=stv;
  const sg=stageOf(a);
  a.tn.textContent=short(oc.name);a.tdot=a.tdot||a.t.querySelector('.tdot');a.tdot.style.fill=oc.look.c;
  a.tl.textContent=sg.label||'Idle';
  const doing=sg.doing||sg.tag||'';
  a.ta.textContent=st==='run'&&on?clip(doing,27):st==='ok'&&on?'Done'+(s.ms?' in '+fmt(s.ms):''):st==='fo'&&on?clip(short(nameOf(s.req))+' asked '+short(nameOf(s.used))+' for help',27):st==='err'&&on?'Hit an error':oc.unset?'Not set, idle':clip(a.role,27)}
/* the look of a desk: finished, failed and helped states calm down after a few seconds, the AI just keeps sitting there */
function paint(a){
  const st=a.state||'idle',calm=(st==='ok'||st==='fo'||st==='err')&&Date.now()-Math.max(a.okAt||0,a.occAt||0)>(st==='err'?7000:5200),v=calm?'idle':st,oc=a.occ;
  if(a.g.dataset.st!==v)a.g.dataset.st=v;
  const t=oc?oc.name+' - '+(ST[v]||v):'Empty desk';
  if(a.ti.textContent!==t){a.ti.textContent=t;a.g.setAttribute('aria-label',t)}
  popup(a)}
setInterval(()=>AG.forEach(a=>{if(a.g)paint(a)}),700);

function render(){
  if(SIM&&(readSteps()||[]).some(s=>s.st==='run')){simStop();return}   /* a real run started: it replaces the demo */
  const steps=SIM||readSteps();STEPS=steps||[];
  /* a finished run that appears all at once (a chat was opened, the page was reloaded) is history, not a live event */
  const live=STEPS.some(s=>s.st==='run'),moved=STEPS.filter((s,i)=>!prevS[i]||prevS[i].st!==s.st).length,
    burst=!SIM&&!live&&moved>1&&STEPS.every(s=>s.st!=='wait');
  if(burst)HIST=true;else if(HIST&&(live||moved))HIST=false;
  const old=HIST&&!live,info=stationInfo(old?[]:steps),seats=seatInfo(old?[]:steps),cur={};
  PX.order.forEach(k=>{cur[k]=!en(k)?'off':info[k]?info[k].agg:'idle'});
  if(!burst&&!old)STEPS.forEach((s,i)=>{const p=prevS[i];if(p&&p.st===s.st)return;const a=PX.stages[s.agent];if(!a||(!p&&s.st==='wait'))return;
    const who=short(nameOf(s.st==='fo'?s.used:s.req)),req=short(nameOf(s.req)),lb=a.label||s.agent;
    if(s.st==='run')say(who+' started '+lb+(a.tag?': '+a.tag:''),'run',!!SIM);
    else if(s.st==='ok')say(who+' finished '+lb+(s.ms?' in '+fmt(s.ms):''),'ok',!!SIM);
    else if(s.st==='fo')say(req+' needed help, '+who+' took over '+lb,'fo',!!SIM);
    else if(s.st==='err')say(req+' hit an error on '+lb,'err',!!SIM)});
  prevS=STEPS.map(s=>({...s}));
  AG.forEach(a=>{const i=seats[a.id],st=i?i.agg:'idle';
    if(st!==a.raw){if(st==='ok'||st==='fo'||st==='err')a.okAt=Date.now();a.raw=st}
    a.sv=i||null;a.state=st;paint(a)});
  const v=Object.values(cur),n=k=>v.filter(x=>x===k).length,run=n('run'),wait=n('wait'),ok=n('ok')+n('fo'),err=n('err');
  const msg=run?run+' working':err?err+' error'+(err>1?'s':''):wait?wait+' waiting':ok?'Run complete':'Standing by';
  hb.textContent=(SIM?'Demo · ':'')+msg;hb.className='badge'+(run?' ok':err?' err':'');
  if(otbBtn)otbBtn.classList.toggle('live',run>0);
  const tvA=$('offTvA');if(tvA){tvA.textContent=(run?run+' working':'')+(run&&ok?'  ':'')+(ok?ok+' done':'')||'Standing by';if(err)tvA.textContent+='  '+err+' error';
    ['offTvB','offTvC','offTvD'].forEach((id,i)=>{const e=$(id);if(e)e.textContent=LOG[i]?clip(LOG[i].t.slice(0,5)+' '+LOG[i].m,36):''})}
  lg.innerHTML='<div class="lh">Log Trail</div>'+(LOG.slice(0,5).map((l,i)=>`<div class="lr k-${l.k||'info'}${i?'':' new'}" style="--o:${[1,.9,.78,.66,.55][i]}"><i class="bi ${LIC[l.k]||LIC.info}" aria-hidden="true"></i><span class="lm">${hl(l.m)}</span><time>${l.t}</time></div>`).join('')||'<div class="none">No AI responses yet. Send a message or run a build and the log appears here.</div>');
  window.OFC.emit({steps:STEPS})}

/* ---------- demo run: shows hand-offs, a second AI improving a draft, and a failover, without calling any AI ---------- */
const SIMDUR=7600;
function simStop(){const was=!!SIM;simT.forEach(clearTimeout);simT=[];SIM=null;simBtn.innerHTML='<i class="bi bi-play-fill"></i> Simulate';simBtn.setAttribute('aria-pressed','false');
  if(was){   /* drop the demo's log lines and do not report the real, older run as if it had just happened */
    LOG=LOG.filter(l=>!l.demo);const s=readSteps()||[],now=s.some(x=>x.st==='run');HIST=!now;prevS=now?[]:s.map(x=>({...x}));window.OFC.emit({reset:true})}
  render()}
function simStart(){
  simStop();const ids=new Set(AG.filter(a=>en(a.id)).map(a=>a.id));
  const plan=[['ux','gemini'],['frontend','openai'],['frontend','gemini'],['backend','ollama','claude'],['security','claude'],['qa','groq']].filter(p=>ids.has(p[0]));
  if(!plan.length)return;
  const steps=plan.map((p,i)=>({i,agent:p[0],req:p[1],used:p[2]||p[1],fo:!!p[2],st:'wait',ms:0,model:''}));
  SIM=steps;simBtn.innerHTML='<i class="bi bi-stop-fill"></i> Stop';simBtn.setAttribute('aria-pressed','true');
  let t=300;
  steps.forEach((s,i)=>{simT.push(setTimeout(()=>{s.st='run';render()},t));t+=SIMDUR;
    simT.push(setTimeout(()=>{s.st=s.fo?'fo':'ok';s.ms=1800+i*430;render()},t))});
  simT.push(setTimeout(simStop,t+16000));render()}
simBtn.addEventListener('click',()=>SIM?simStop():simStart());
/* a chat was opened or a new chat started (called from openConv): forget the old log, do not replay the old run, everybody sits at the desk */
function reset(){
  if(SIM)simStop();
  HIST=true;LOG.length=0;STEPS=readSteps()||[];prevS=STEPS.map(s=>({...s}));
  AG.forEach(a=>{a.okAt=0;a.raw='idle';a.sv=null;a.state='idle'});
  window.OFC.emit({reset:true});render()}
if(fsBtn)fsBtn.addEventListener('click',()=>{if(document.fullscreenElement)document.exitFullscreen();else if(card.requestFullscreen)card.requestFullscreen()});

/* ---------- interaction ---------- */
function pick(id){
  const a=AG.find(x=>x.id===id),sid=a&&a.sv&&a.sv.cur&&a.sv.cur.agent,esc=window.CSS&&CSS.escape?CSS.escape:(x=>x);
  const b=sid&&$('pipe').querySelector('.step.a-'+esc(sid));
  if(!b){toast(a&&a.occ?short(a.occ.name)+' is at the desk. Run the pipeline to see its work':'Run the pipeline to see what each AI does');return}
  b.click();const i=document.querySelector('#otb [data-v="insp"]');if(i&&!i.classList.contains('on'))i.click()}
sc.addEventListener('click',e=>{const g=e.target.closest('.st,.tg');if(g)pick(g.dataset.id)});
sc.addEventListener('keydown',e=>{if((e.key==='Enter'||e.key===' ')&&e.target.classList&&e.target.classList.contains('st')){e.preventDefault();pick(e.target.dataset.id)}});
const peek=(e,on)=>{const g=e.target.closest&&e.target.closest('.st,.tg');if(!g)return;const a=AG.find(x=>x.id===g.dataset.id);if(a){a.peek=on;popup(a)}};
sc.addEventListener('mouseover',e=>peek(e,true));sc.addEventListener('mouseout',e=>peek(e,false));
sc.addEventListener('focusin',e=>peek(e,true));sc.addEventListener('focusout',e=>peek(e,false));

/* ---------- live updates ---------- */
let raf=0;const later=()=>{if(raf)return;raf=requestAnimationFrame(()=>{raf=0;render()})};
new MutationObserver(later).observe($('pipe'),{childList:true,subtree:true,attributes:true,characterData:true});
document.addEventListener('change',later,true);document.addEventListener('click',e=>{if(e.target.closest('#otb,#dlg,[data-go]'))setTimeout(later,60)},true);
setInterval(()=>{const h=$('offHr'),m=$('offMn');if(!h||!m||!card.getClientRects().length)return;const d=new Date();
  m.setAttribute('transform','rotate('+(d.getMinutes()*6+d.getSeconds()*.1)+' .4 .4)');h.setAttribute('transform','rotate('+((d.getHours()%12)*30+d.getMinutes()*.5)+' .4 .4)')},1000);

/* ---------- one chair for every AI model ---------- */
/* the AI models of this office: the ones picked in Settings, plus the usual ones (at most eight) */
function rosterKeys(){
  const set=[],add=k=>{if(k&&NM[k]&&!set.includes(k))set.push(k)};
  if(typeof RSEL!=='undefined')Object.values(RSEL).forEach(id=>{const el=document.getElementById(id);if(el)String(el.value||'').split(/[,+|\s]+/).forEach(add)});
  ['openai','gemini','claude','grok','codex','groq','github','openrouter','cerebras','mistral','ollama'].forEach(add);Object.keys(NM).forEach(add);return set.slice(0,12)}
/* pipeline stages already own a desk each; add open desks so that every AI model has a chair of its own (and two to spare) */
(function openDesks(){
  const cap=q=>(q==='dev'?2:q==='ops'?4:3)-used[q];   /* the third Web Dev Lab place is half hidden behind the research board, so it is not used for open desks */
  const free=Object.keys(used).reduce((n,z)=>n+Math.max(0,cap(z)),0),need=Math.min(free,Math.max(0,rosterKeys().length+1-AG.length));
  for(let n=0;n<need;n++){
    const z=Object.keys(used).map(q=>[q,cap(q)]).sort((p,q)=>q[1]-p[1])[0];if(!z||z[1]<=0)break;
    const sl=ZONES[z[0]].slots[used[z[0]]++];
    AG.push({i:-1,id:'seat'+(n+1),label:'Desk',tag:'',zone:z[0],role:ZONES[z[0]].role,c:PAL[AG.length%PAL.length],x:sl[0],y:sl[1],spare:true})}})();

build();
/* ---------- zoom and pan: the building is large, so you can zoom into any room ---------- */
(function zoomPan(){
  const svg=sc.querySelector('svg');if(!svg)return;
  let k=1,cx=VW/2,cy=VH/2,moved=0,drag=null;
  const view=()=>{const w=VW/k,h=VH/k;cx=Math.max(w/2,Math.min(VW-w/2,cx));cy=Math.max(h/2,Math.min(VH-h/2,cy));svg.setAttribute('viewBox',f1(cx-w/2)+' '+f1(cy-h/2)+' '+f1(w)+' '+f1(h))};
  const unit=()=>{const r=svg.getBoundingClientRect(),w=VW/k,h=VH/k;return Math.min(r.width/w,r.height/h)||1};   /* pixels per drawing unit */
  const zoom=(f,px,py)=>{   /* zoom around a point (screen px) so that point stays where it is */
    const r=svg.getBoundingClientRect(),u=unit(),w=VW/k,h=VH/k;
    const ax=px==null?cx:cx+(px-(r.left+r.width/2))/u,ay=py==null?cy:cy+(py-(r.top+r.height/2))/u;
    const nk=Math.max(1,Math.min(4,k*f));if(nk===k)return;
    cx=ax-(ax-cx)*(k/nk);cy=ay-(ay-cy)*(k/nk);k=nk;view()};
  const box=document.createElement('div');box.className='offzoom';
  [['+','Zoom in',()=>zoom(1.35)],['\u2212','Zoom out',()=>zoom(1/1.35)],['\u27f2','Show the whole office',()=>{k=1;cx=VW/2;cy=VH/2;view()}]].forEach(([t,l,fn])=>{
    const b=document.createElement('button');b.type='button';b.textContent=t;b.title=l;b.setAttribute('aria-label',l);b.addEventListener('click',e=>{e.stopPropagation();fn()});box.appendChild(b)});
  sc.appendChild(box);
  sc.addEventListener('wheel',e=>{if(!(e.ctrlKey||document.fullscreenElement))return;e.preventDefault();zoom(e.deltaY<0?1.15:1/1.15,e.clientX,e.clientY)},{passive:false});
  sc.addEventListener('dblclick',e=>{if(e.target.closest('.st,.tg,.offzoom'))return;if(k>1){k=1;cx=VW/2;cy=VH/2;view()}else zoom(2,e.clientX,e.clientY)});
  sc.addEventListener('pointerdown',e=>{if(e.target.closest('.offzoom')||e.button>0)return;drag={x:e.clientX,y:e.clientY,cx,cy};moved=0});
  window.addEventListener('pointermove',e=>{if(!drag)return;const dx=e.clientX-drag.x,dy=e.clientY-drag.y;moved=Math.max(moved,Math.abs(dx)+Math.abs(dy));
    if(moved>5&&k>1){sc.classList.add('drag');const u=unit();cx=drag.cx-dx/u;cy=drag.cy-dy/u;view()}});
  const end=()=>{drag=null;sc.classList.remove('drag')};
  window.addEventListener('pointerup',end);window.addEventListener('pointercancel',end);
  sc.addEventListener('click',e=>{if(moved>5){e.stopPropagation();e.preventDefault();moved=0}},true);   /* a drag is not a click on a desk */
  view();
})();
Object.assign(window.OFC,{say,fmt,getSteps:()=>STEPS,info:stationInfo,popup,nameOf,short,keyOf,refresh:render,names:NM,rosterKeys,stageLabel,seatInfo,seatOf:null,reset,isHist:()=>HIST});
render();
})();
