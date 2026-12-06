/* ---- Build target options for EVERY category (not only websites) ----
   Website / Auto keep Run on, Language, Stack, Server and Styling. Image, Logo, Banner, Video, Chat and Other get their own options here.
   Field kinds: a list of [value,label] = dropdown; 'text:hint' = free text; 'color' = text + color picker; 'eng:id' = mirrors a model dropdown
   from Settings (imgp, vdp, lgo) so you can switch the engine here. Choices are saved in this browser (tri_copts) and added to the prompt
   of every request in that category. "auto" / empty means: let the AI decide. */
const AVOID='text:For example: no text, no watermark, no people';
const COUNT=[['auto','1 image'],['2','2 variations'],['3','3 variations'],['4','4 variations']];
const COPT={
 image:[['aspect','Aspect ratio',[['auto','Auto (AI decides)'],['1:1','Square 1:1'],['16:9','Wide 16:9'],['9:16','Tall 9:16'],['4:3','Landscape 4:3'],['3:4','Portrait 3:4'],['3:2','Photo 3:2'],['2:3','Poster 2:3'],['21:9','Ultra wide 21:9']]],
  ['style','Style',[['auto','Auto'],['photorealistic photo','Photo'],['digital illustration','Illustration'],['3D render','3D render'],['anime / manga','Anime'],['flat vector art','Flat vector'],['watercolor painting','Watercolor'],['pencil sketch','Sketch']]],
  ['mood','Mood',[['auto','Auto'],['bright and cheerful','Bright'],['dark and dramatic','Dark'],['warm and cozy','Warm'],['calm and minimal','Calm'],['bold and energetic','Bold']]],
  ['light','Lighting',[['auto','Auto'],['soft natural light','Natural'],['studio lighting','Studio'],['golden hour','Golden hour'],['neon night lights','Neon'],['moody low-key lighting','Low-key']]],
  ['count','Variations',COUNT],
  ['imgp','Image model','eng:imgp'],
  ['avoid','Avoid',AVOID]],
 logo:[['brand','Brand name','text:Text to show in the logo'],
  ['tagline','Tagline','text:Optional smaller line under the name'],
  ['style','Style',[['auto','Auto'],['minimal','Minimal'],['modern','Modern'],['playful','Playful'],['elegant and luxury','Luxury'],['vintage / retro','Vintage'],['geometric','Geometric'],['hand-drawn','Hand-drawn']]],
  ['type','Logo type',[['auto','Auto'],['icon only (symbol)','Icon only'],['wordmark (text only)','Wordmark'],['icon with wordmark','Icon + wordmark']]],
  ['colors','Main color','color'],
  ['bg','Background',[['auto','Auto'],['plain white','White'],['dark','Dark'],['brand color','Brand color']]],
  ['count','Variations',COUNT],
  ['lgo','Output','eng:lgo'],
  ['imgp','Image model','eng:imgp'],
  ['avoid','Avoid',AVOID]],
 banner:[['headline','Headline','text:Main text on the banner'],
  ['sub','Subtext or button','text:For example: 50% off this week, Shop now'],
  ['aspect','Size',[['auto','Auto (AI decides)'],['21:9','Web hero 21:9'],['16:9','Social / YouTube 16:9'],['1:1','Square post 1:1'],['9:16','Story 9:16'],['2:3','Poster 2:3'],['3:2','Print 3:2']]],
  ['style','Style',[['auto','Auto'],['bold and eye-catching','Bold'],['clean and minimal','Minimal'],['corporate and professional','Corporate'],['playful and colorful','Playful'],['elegant','Elegant']]],
  ['pos','Text position',[['auto','Auto'],['left','Left'],['center','Center'],['right','Right']]],
  ['colors','Main color','color'],
  ['count','Variations',COUNT],
  ['lgo','Output','eng:lgo'],
  ['imgp','Image model','eng:imgp'],
  ['avoid','Avoid',AVOID]],
 video:[['aspect','Orientation',[['auto','Auto (16:9)'],['16:9','Landscape 16:9'],['9:16','Vertical 9:16']]],
  ['style','Style',[['auto','Auto'],['cinematic','Cinematic'],['animated','Animated'],['product showcase','Product showcase'],['documentary','Documentary'],['time-lapse','Time-lapse']]],
  ['mood','Mood',[['auto','Auto'],['upbeat','Upbeat'],['calm','Calm'],['dramatic','Dramatic'],['mysterious','Mysterious']]],
  ['cam','Camera motion',[['auto','Auto'],['static locked-off shot','Static'],['slow pan','Slow pan'],['slow zoom in','Zoom in'],['tracking shot following the subject','Tracking'],['aerial drone shot','Drone']]],
  ['vdp','Video mode','eng:vdp'],
  ['avoid','Avoid',AVOID]],
 chat:[['tone','Tone',[['auto','Auto'],['friendly','Friendly'],['professional','Professional'],['casual','Casual'],['direct and concise','Direct']]],
  ['length','Reply length',[['auto','Auto (short)'],['short, a few sentences','Short'],['medium, a few paragraphs','Medium'],['detailed and thorough','Detailed']]]],
 other:[['format','Format',[['auto','Auto'],['email','Email'],['social media caption','Social caption'],['script','Script'],['plan or outline','Plan / outline'],['document','Document'],['list of ideas or names','Ideas list']]],
  ['tone','Tone',[['auto','Auto'],['friendly','Friendly'],['professional','Professional'],['persuasive','Persuasive'],['casual','Casual'],['formal','Formal']]],
  ['length','Length',[['auto','Auto'],['short','Short'],['medium','Medium'],['long and detailed','Long']]]]
};
let COV={};try{COV=JSON.parse(localStorage.getItem('tri_copts')||'{}')||{}}catch(e){COV={}}
const coKind=o=>Array.isArray(o)?'sel':String(o).split(':')[0];
const coField=(c,k)=>(COPT[c]||[]).find(x=>x[0]===k);
/* the saved value of one option; "auto" when nothing is chosen. Dropdown values must still exist in the list. */
function coVal(c,k){const f=coField(c,k);if(!f)return'auto';const t=coKind(f[2]);if(t==='eng')return'auto';const v=(COV[c]||{})[k];
 if(t==='sel')return v&&f[2].some(x=>x[0]===v)?v:'auto';
 const s=String(v||'').replace(/[\r\n]+/g,' ').trim().slice(0,120);return s||'auto'}
/* the chosen options as plain words for the AI, for example "Aspect ratio: 16:9; Style: 3D render" */
function coText(c){return (COPT[c]||[]).map(([k,l])=>{const v=coVal(c,k);return v==='auto'?'':(k==='avoid'?'Avoid: ':k==='pos'?'Text position: ':l+': ')+v}).filter(Boolean).join('; ')}
function withOpts(c,t){const o=coText(c);return o?t+'\n\n(User build options for this '+c+', follow them: '+o+'.)':t}
function coAspect(c){const v=coVal(c,'aspect');return v!=='auto'&&c!=='logo'&&(typeof ASP==='undefined'||ASP.includes(v))?v:''}
const coCount=c=>Math.min(4,Math.max(1,parseInt(coVal(c,'count'),10)||1));
/* brand name / headline and the smaller line are placed exactly as typed (the AI only writes the picture around them) */
function coApply(c,d){const main=coVal(c,c==='logo'?'brand':'headline'),sm=coVal(c,c==='logo'?'tagline':'sub');
 if(c!=='logo'&&c!=='banner')return;
 if(main!=='auto')d.text=main.slice(0,160);
 if(sm!=='auto')d.notes=((d.notes?d.notes+' ':'')+'Also show this smaller line of text exactly: "'+sm+'".').slice(0,420)}
const coLabel=c=>(typeof CATS!=='undefined'&&(CATS.find(x=>x[0]===c)||[])[1])||c;
function catSummary(){const L=COPT[cat];if(!L)return;
 const ch=(i,t)=>`<span class="badge"><i class="bi bi-${i}"></i>${esc(t)}</span>`,
  sel=L.map(([k,l,o])=>{const t=coKind(o),v=coVal(cat,k);if(t==='eng'||v==='auto')return'';return t==='sel'?(o.find(x=>x[0]===v)||[v,v])[1]:(v.length>22?v.slice(0,21)+'…':v)}).filter(Boolean);
 $('tchips').innerHTML=sel.length?sel.map(t=>ch('check2',t)).join(''):ch('stars','Defaults: AI decides');
 const lab=sel.length?sel.slice(0,3).join(' · ')+(sel.length>3?' +'+(sel.length-3):''):'Defaults';$('tlab').textContent=lab;$('tbtn').title=$('tbtn').ariaLabel='Build target: '+coLabel(cat)+' · '+lab}
const coHex=v=>/^#[0-9a-f]{6}$/i.test(v);
function coField_html(c,[k,l,o]){const t=coKind(o),id='co_'+k;
 if(t==='sel')return`<div class="tg"><label for="${id}">${esc(l)}</label><select id="${id}" class="form-select" data-k="${k}">${o.map(([v,x])=>`<option value="${esc(v)}"${v===coVal(c,k)?' selected':''}>${esc(x)}</option>`).join('')}</select></div>`;
 if(t==='eng'){const el=$(o.split(':')[1]);if(!el)return'';return`<div class="tg"><label for="${id}">${esc(l)}</label><select id="${id}" class="form-select" data-eng="${o.split(':')[1]}">${[...el.options].map(x=>`<option value="${esc(x.value)}"${x.value===el.value?' selected':''}>${esc(x.textContent)}</option>`).join('')}</select></div>`}
 const cur=coVal(c,k),val=cur==='auto'?'':cur;
 if(t==='color')return`<div class="tg"><label for="${id}">${esc(l)}</label><div class="coc"><input type="text" id="${id}" class="form-control" data-k="${k}" maxlength="40" placeholder="#0b5fff or a color name" value="${esc(val)}"><input type="color" id="cp_${k}" data-cp="${k}" aria-label="Pick ${esc(l)}" value="${coHex(val)?val:'#0b5fff'}"></div></div>`;
 return`<div class="tg full"><label for="${id}">${esc(l)}</label><input type="text" id="${id}" class="form-control" data-k="${k}" maxlength="120" placeholder="${esc(String(o).slice(5))}" value="${esc(val)}"></div>`}
function drawCatOpts(){const box=$('tcat'),site=$('target');if(!box||!site)return;
 const L=COPT[cat],web=!L,name=coLabel(cat);
 site.hidden=!web;$('tinfo').hidden=!web;if($('advwrap'))$('advwrap').hidden=!web;box.hidden=web;$('tcatl').textContent=cat==='auto'?'':'· '+name;
 if(web)return;
 box.innerHTML=L.map(f=>coField_html(cat,f)).join('')+'<div class="tg full cofoot"><p class="note tdesc">These apply to everything you make in the '+esc(name)+' category. Leave a field empty or on Auto to let the AI decide.</p><button type="button" class="mini" id="corst"><i class="bi bi-arrow-counterclockwise"></i> Reset to defaults</button></div>';
 catSummary()}
function coSave(){try{localStorage.setItem('tri_copts',JSON.stringify(COV))}catch(x){}}
(function(){const box=$('tcat');if(!box)return;
 const set=(k,v)=>{(COV[cat]=COV[cat]||{})[k]=v;coSave();catSummary()};
 box.addEventListener('change',e=>{const s=e.target;
  if(s.dataset&&s.dataset.eng){const el=$(s.dataset.eng);if(el){el.value=s.value;el.dispatchEvent(new Event('change',{bubbles:true}))}return}
  if(s.matches&&s.matches('select[data-k]'))set(s.dataset.k,s.value)});
 box.addEventListener('input',e=>{const s=e.target;
  if(s.matches&&s.matches('input[type=text][data-k]')){set(s.dataset.k,s.value);const p=$('cp_'+s.dataset.k);if(p&&coHex(s.value.trim()))p.value=s.value.trim()}
  else if(s.dataset&&s.dataset.cp){const t=$('co_'+s.dataset.cp);t.value=s.value;set(s.dataset.cp,s.value)}});
 box.addEventListener('click',e=>{if(e.target.closest('#corst')){delete COV[cat];coSave();drawCatOpts()}});
 $('tbtn').addEventListener('click',()=>drawCatOpts());
 drawTarget()})();
