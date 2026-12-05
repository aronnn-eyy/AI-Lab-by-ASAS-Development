/* ---- Usage chart (line chart with range, legend toggles and a touch/hover tooltip) ---- */
const PCOL={groq:'#f97316',github:'#a371f7',openrouter:'#22d3ee',cerebras:'#f43f5e',mistral:'#eab308',ollama:'#84cc16',gemini:'#4f8cff',grok:'#94a3b8',claude:'#e08a5b',openai:'#10b981',codex:'#14b8a6'};
let CH={range:'7d',hide:[]};try{Object.assign(CH,JSON.parse(localStorage.getItem('tri_chart')||'{}'))}catch(e){}
if(!['24h','7d','30d'].includes(CH.range))CH.range='7d';if(!Array.isArray(CH.hide))CH.hide=[];
let chSig='',chHover=false;
const saveCH=()=>{try{localStorage.setItem('tri_chart',JSON.stringify(CH))}catch(e){}};
function niceCeil(v){if(v<=0)return 1;const e=Math.pow(10,Math.floor(Math.log10(v))),m=v/e;return ([1,1.2,1.5,2,2.5,3,4,5,6,8,10].find(q=>m<=q+1e-9)||10)*e}
function chLabel(pt,full){const R=CH.range;if(R==='24h'){const d=new Date(pt*1000);return full?d.toLocaleString([],{weekday:'short',hour:'numeric'}):d.toLocaleTimeString([],{hour:'numeric'})}
  const [y,m,dd]=String(pt).split('-').map(Number),d=new Date(y,m-1,dd);return d.toLocaleDateString([],full?{weekday:'short',month:'short',day:'numeric'}:R==='7d'?{weekday:'short'}:{month:'short',day:'numeric'})}
function chData(){const R=CH.range,ids=Object.keys(US.p),sl=a=>R==='24h'?a.h24:R==='7d'?a.d30.slice(-7):a.d30,base=sl(US.p[ids[0]]),pts=base.map(x=>x[0]);
  const series=ids.map(p=>{const a=sl(US.p[p]),vals=a.map(x=>x[1]+x[2]);return {id:p,name:NAMES[p],color:PCOL[p]||'#8b949e',vals,sum:vals.reduce((t,v)=>t+v,0),inn:a.reduce((t,x)=>t+x[1],0),out:a.reduce((t,x)=>t+x[2],0)}}).filter(x=>x.sum>0).sort((a,b)=>b.sum-a.sum);
  const total=pts.map((_,i)=>series.reduce((t,x)=>t+x.vals[i],0));return {pts,series,total}}
function drawChart(force){if(!US||!$('ucplot'))return;const box=$('ucplot'),W=box.clientWidth;if(!W)return;
  const d=chData(),sig=[CH.range,W,CH.hide.join(),JSON.stringify(d.series.map(x=>x.vals)),JSON.stringify(BUD)].join('|');
  if(!force&&(sig===chSig||chHover))return;const animate=force||!chSig||chSig.split('|')[0]!==CH.range;chSig=sig;
  const R=CH.range,n=d.pts.length,vis=d.series.filter(x=>!CH.hide.includes(x.id)),showTot=!CH.hide.includes('_total'),sumAll=d.total.reduce((a,b)=>a+b,0);
  /* summary numbers */
  const mx=Math.max(...d.total),pk=d.total.indexOf(mx),per=R==='24h'?'hour':'day',top=d.series[0],inAll=d.series.reduce((a,x)=>a+x.inn,0),outAll=d.series.reduce((a,x)=>a+x.out,0);
  const st=(a,b,c)=>`<div class="ucs"><small>${a}</small><b>${b}</b><span>${c}</span></div>`;
  $('ucstats').innerHTML=st('Total',fmtN(sumAll),'in '+fmtN(inAll)+' · out '+fmtN(outAll))+st('Peak '+per,fmtN(mx),mx>0?chLabel(d.pts[pk],true):'no usage')+st('Average / '+per,fmtN(sumAll/n),'over '+n+' '+per+'s')+st('Top provider',top?top.name:'none',top?Math.round(top.sum/sumAll*100)+'% of tokens':'no usage');
  $('ucleg').innerHTML=(d.series.length?`<button type="button" class="ulg${showTot?'':' off'}" data-id="_total" style="--c:var(--ink)" aria-pressed="${showTot}"><i></i>Total</button>`:'')+d.series.map(x=>`<button type="button" class="ulg${CH.hide.includes(x.id)?' off':''}" data-id="${x.id}" style="--c:${x.color}" aria-pressed="${!CH.hide.includes(x.id)}"><i></i>${esc(x.name)} <small>${fmtN(x.sum)}</small></button>`).join('');
  if(!d.series.length){box.innerHTML='<div class="ucc-empty">No usage in this range yet.<br>Send a message and the lines will appear.</div>';$('ucnote').textContent='';return}
  /* geometry */
  const H=210,L=40,Rr=10,T=10,B=24,iw=W-L-Rr,ih=H-T-B,X=i=>L+iw*(n===1?.5:i/(n-1));
  const buds=R==='24h'?[]:vis.filter(x=>+BUD[x.id]>0).map(x=>({c:x.color,v:+BUD[x.id]}));
  let dm=Math.max(1,...vis.flatMap(x=>x.vals),showTot?mx:0);const bshow=buds.filter(b=>b.v<=dm*1.6);dm=Math.max(dm,...bshow.map(b=>b.v));
  const yM=niceCeil(dm*1.04),Y=v=>T+ih-ih*(v/yM);
  const P=v=>{const p=v.map((q,i)=>[X(i),Y(q)]),k=p.length,f=a=>a.map(z=>z.toFixed(1)).join(',');if(k<2)return 'M'+f(p[0]);
    const dx=[],m=[],t=[];for(let i=0;i<k-1;i++){dx[i]=p[i+1][0]-p[i][0];m[i]=(p[i+1][1]-p[i][1])/dx[i]}
    t[0]=m[0];for(let i=1;i<k-1;i++)t[i]=m[i-1]*m[i]<=0?0:(m[i-1]+m[i])/2;t[k-1]=m[k-2];
    for(let i=0;i<k-1;i++){if(m[i]===0){t[i]=0;t[i+1]=0}else{const a=t[i]/m[i],b=t[i+1]/m[i],q=a*a+b*b;if(q>9){const r=3/Math.sqrt(q);t[i]=r*a*m[i];t[i+1]=r*b*m[i]}}}
    let o='M'+f(p[0]);for(let i=0;i<k-1;i++)o+=' C'+f([p[i][0]+dx[i]/3,p[i][1]+t[i]*dx[i]/3])+' '+f([p[i+1][0]-dx[i]/3,p[i+1][1]-t[i+1]*dx[i]/3])+' '+f(p[i+1]);return o};
  let g='';for(let k=0;k<=4;k++){const v=yM*k/4,y=Y(v);g+=`<line class="gl" x1="${L}" x2="${W-Rr}" y1="${y}" y2="${y}"/><text class="ax" x="${L-6}" y="${y+3.5}" text-anchor="end">${fmtN(v)}</text>`}
  const every=R==='24h'?4:R==='7d'?1:6;for(let i=0;i<n;i++)if((n-1-i)%every===0)g+=`<text class="ax" x="${X(i)}" y="${H-6}" text-anchor="${i===0?'start':i===n-1?'end':'middle'}">${chLabel(d.pts[i])}</text>`;
  bshow.forEach(b=>{g+=`<line class="bud" x1="${L}" x2="${W-Rr}" y1="${Y(b.v)}" y2="${Y(b.v)}" stroke="${b.c}"/>`});
  let lines='';if(showTot){lines+=`<path class="ar" d="${P(d.total)} L${X(n-1)},${T+ih} L${X(0)},${T+ih} Z" fill="url(#cgr)" stroke="none"/><path class="ln tot" pathLength="1" d="${P(d.total)}"/>`}
  vis.forEach(x=>{lines+=`<path class="ln" pathLength="1" d="${P(x.vals)}" stroke="${x.color}"/>`;if(n<=8)x.vals.forEach((v,i)=>{lines+=`<circle cx="${X(i)}" cy="${Y(v)}" r="2.6" fill="${x.color}"/>`})});
  const dots=vis.map(x=>`<circle class="cd" data-s="${x.id}" r="4" fill="${x.color}" style="display:none"/>`).join('')+(showTot?'<circle class="cd" data-s="_total" r="4" fill="var(--ink)" style="display:none"/>':'');
  box.innerHTML=`<svg viewBox="0 0 ${W} ${H}" class="${animate?'draw':''}" role="img" aria-label="Token usage over time"><defs><linearGradient id="cgr" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="var(--blue)" stop-opacity=".28"/><stop offset="1" stop-color="var(--blue)" stop-opacity="0"/></linearGradient></defs>${g}${lines}<line class="cx" id="chx" y1="${T}" y2="${T+ih}" style="display:none"/>${dots}<rect id="chhit" x="${L}" y="${T}" width="${iw}" height="${ih}" fill="transparent"/></svg><div class="ustip" id="ustip"></div>`;
  $('ucnote').textContent=bshow.length?'Dashed lines are your daily budgets.':(buds.length?'A daily budget is above the top of the chart, so it is not drawn.':'');
  /* tooltip */
  const tip=$('ustip'),cx=$('chx'),svg=box.querySelector('svg'),hit=$('chhit');
  const show=(ev)=>{const r=svg.getBoundingClientRect(),px=(ev.clientX-r.left)*(W/r.width);let i=n===1?0:Math.round((px-L)/iw*(n-1));i=Math.max(0,Math.min(n-1,i));const x=X(i);
    cx.setAttribute('x1',x);cx.setAttribute('x2',x);cx.style.display='';
    box.querySelectorAll('.cd').forEach(c=>{const id=c.dataset.s,v=id==='_total'?d.total[i]:vis.find(q=>q.id===id).vals[i];c.setAttribute('cx',x);c.setAttribute('cy',Y(v));c.style.display=''});
    const rows=vis.map(q=>({q,v:q.vals[i]})).sort((a,b)=>b.v-a.v).filter(z=>z.v>0);
    tip.innerHTML='<b>'+chLabel(d.pts[i],true)+'</b>'+(rows.length?rows.map(z=>`<div><i style="background:${z.q.color}"></i>${esc(z.q.name)}<em>${z.v.toLocaleString()}</em></div>`).join(''):'<div>No usage</div>')+(showTot?`<div class="t"><i style="background:var(--ink)"></i>Total<em>${d.total[i].toLocaleString()}</em></div>`:'');
    const px2=x*(r.width/W),tw=tip.offsetWidth;tip.style.left=Math.max(2,Math.min(r.width-tw-2,px2>r.width/2?px2-tw-12:px2+12))+'px';tip.classList.add('on')};
  const hide=()=>{chHover=false;cx.style.display='none';box.querySelectorAll('.cd').forEach(c=>c.style.display='none');tip.classList.remove('on');drawChart(false)};
  hit.addEventListener('pointerenter',()=>{chHover=true});hit.addEventListener('pointermove',e=>{chHover=true;show(e)});hit.addEventListener('pointerdown',e=>{chHover=true;show(e)});hit.addEventListener('pointerleave',hide);hit.addEventListener('pointercancel',hide)}
$('ucleg').addEventListener('click',e=>{const b=e.target.closest('.ulg');if(!b)return;const id=b.dataset.id,i=CH.hide.indexOf(id);if(i>=0)CH.hide.splice(i,1);else CH.hide.push(id);saveCH();drawChart(true)});
$('usrng').addEventListener('click',e=>{const b=e.target.closest('[data-r]');if(!b||b.dataset.r===CH.range)return;CH.range=b.dataset.r;saveCH();document.querySelectorAll('#usrng button').forEach(x=>x.classList.toggle('on',x===b));moveThumb($('usrng'),b,false);chHover=false;drawChart(true)});
document.querySelectorAll('#usrng button').forEach(x=>x.classList.toggle('on',x.dataset.r===CH.range));
window.addEventListener('resize',()=>drawChart(true));
