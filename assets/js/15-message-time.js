/* Click a message to show its date and time below it (like Messenger); click again to hide it. Nothing is shown by default.
   Clicks on buttons, links, images, code, the steps log or while selecting text are ignored so those keep working. */
document.addEventListener('click',e=>{
 const m=e.target.closest&&e.target.closest('#msgs .m');if(!m||!m._ts)return;
 if(e.target.closest('a,button,input,textarea,select,summary,details,img,video,audio,iframe,svg,pre,code,.bar,.ed,.st,[data-zoom]'))return;
 const sel=window.getSelection&&window.getSelection();if(sel&&String(sel).trim())return;
 const old=m.querySelector('.mts');
 if(old){const row=old.parentElement;if(row.classList.contains('mrow')){const b=row.querySelector('.ed');if(b)m.insertBefore(b,row);row.remove()}else old.remove();return}
 const t=fmtStamp(m._ts);if(!t)return;
 const d=document.createElement('div');d.className='mts';d.textContent=t;
 /* your own message: the time sits on the same line, right beside Edit */
 const ed=m.querySelector(':scope>.ed');
 if(ed){const row=document.createElement('div');row.className='mrow';m.insertBefore(row,ed);row.append(d,ed)}else{const ab=m.querySelector(':scope>.ab');   /* AI reply: the time goes in the toolbar row, right after the last icon */
  if(ab)ab.appendChild(d);else m.appendChild(d)}});
