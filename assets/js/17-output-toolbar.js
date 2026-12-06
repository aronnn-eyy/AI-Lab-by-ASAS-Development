/* Output toolbar: Preview / Pipeline / Package / Inspector share one panel. Pressing the active tool again goes back to the preview. */
(()=>{
const out=document.querySelector('.out'),bar=$('otb'),btns=[...bar.querySelectorAll('[data-v]')],pk=$('pkgcard'),pb=bar.querySelector('[data-v="pkg"]'),pl=bar.querySelector('[data-v="pipe"]');
let v='preview';
function show(n){
  if(n===v&&n!=='preview')n='preview';
  if(n!=='preview'&&typeof pvFs==='function'&&pvFs())pvFull(false);
  v=n;out.dataset.v=n;btns.forEach(b=>b.classList.toggle('on',b.dataset.v===n));
  if(n==='preview'&&typeof pvLayout==='function'){pvLayout();setTimeout(pvLayout,60)}}
bar.addEventListener('click',e=>{const b=e.target.closest('[data-v]');if(b&&!b.disabled)show(b.dataset.v)});
/* Package is only available after a build finished */
const sync=()=>{pb.disabled=pk.hidden;if(pk.hidden&&v==='pkg')show('preview')};
new MutationObserver(sync).observe(pk,{attributes:true,attributeFilter:['hidden']});sync();
/* the Pipeline button pulses while steps are being written, so you can see the build is still working */
let t;new MutationObserver(()=>{pl.classList.add('live');clearTimeout(t);t=setTimeout(()=>pl.classList.remove('live'),2500)}).observe($('pipe'),{childList:true,subtree:true,attributes:true,characterData:true});
})();
