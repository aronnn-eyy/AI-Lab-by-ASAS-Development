/* ---- Pipeline studio ----
   1. Settings > Pipeline: switch stages on or off, pick the AI for each, choose the security checklist.
   2. The Pipeline panel: the stage flow (click a stage to switch it), presets, and the Implementation overview
      (UI/UX spec, backend files / endpoints / tables, the security checklist with score and code scan, QA plan).
   The stage list and the checklist come from config/pipeline.json and config/security-checklist.json (sent as PIPE). */

const PZ_SEL = {ux: 'uxp', frontend: 'fe', backend: 'bp', security: 'sp', qa: 'qap'};
const pzSec = () => PIPEX.sec || {items: [], cats: {}, presets: {}};
let pzTab = 'ux', pzSF = null;

/* ---- what is switched on ---- */
function pzIds() {   // checklist ids that are on (nothing saved yet = the recommended set: everything except "low")
  const all = pzSec().items.map(i => i.id);
  if (Array.isArray(PC.checks)) return PC.checks.filter(x => all.includes(x));
  return pzSec().items.filter(i => i.sev !== 'low').map(i => i.id);
}
const pzScan = () => PC.scan !== false;
function pzSetIds(ids) { PC.checks = [...new Set(ids)]; pcSave(); }
const pzOnList = () => PCA.filter(x => pcOn(x[0])).map(x => x[0]);

/* ---- presets and the stage flow ---- */
function pzPresetHtml() {
  const on = pzOnList().sort().join();
  return Object.entries(PIPEX.presets || {}).map(([k, p]) =>
    `<button type="button" data-pp="${esc(k)}" class="${[...p.stages].sort().join() === on ? 'on' : ''}"><i class="bi bi-${esc(p.icon || 'layers')}"></i> ${esc(p.label)}</button>`).join('');
}
function pzApplyPreset(k) {
  const p = (PIPEX.presets || {})[k]; if (!p) return;
  PC.agents = {}; PCA.forEach(([a]) => { PC.agents[a] = p.stages.includes(a); });
  pcSave(); pzAll(); toast(p.label + ' pipeline');
}
function pzAI(k) {
  const el = $(PZ_SEL[k]); if (!el) return '';
  const v = el.value;
  if (k === 'frontend' && v === 'both') return capable('fe').slice(0, 2).map(p => NAMES[p]).join(' + ') || 'no AI';
  return NAMES[v] || v || 'no AI';
}
function pzFlowHtml() {
  const nodes = PCA.map(([k, l]) => {
    const on = pcOn(k);
    return `<div class="n a-${esc(k)}${on ? '' : ' off'}" data-st="${esc(k)}" role="button" tabindex="0" title="${on ? 'On' : 'Off'}: press to turn it ${on ? 'off' : 'on'}"><b><span class="num">${esc(IC[k] || '')}</span> ${esc(l.replace(/ Agent$/, ''))}</b><small>${on ? esc(pzAI(k)) : 'off'}</small></div>`;
  });
  return `<div class="flow">${nodes.join('<span><i class="bi bi-arrow-right"></i></span>')}</div><p class="fo"><b>failover</b>${PC.failover ? 'the backup model stands by for every step.' : 'is off: a failed step stops with an error.'} Send a message in the chat to start. ${pzOnList().length} of ${PCA.length} stages on.</p>`;
}
function pzFlow() {
  if (last && last.steps && last.steps.length) return;   // a run is showing: leave it
  const el = $('pipe'); if (el) el.innerHTML = pzFlowHtml();
}

/* ---- Settings > Pipeline ---- */
function pzHints() {
  const on = pcOn, w = [];
  if (on('security') && !on('frontend') && !on('backend')) w.push('Security has no code to review while Frontend and Backend are both off.');
  if (on('qa') && !on('frontend') && !on('backend')) w.push('QA has no code to test while Frontend and Backend are both off.');
  if (on('ux') && !on('frontend') && !on('backend')) w.push('The UI/UX spec is not used while Frontend and Backend are both off.');
  return '<p class="note">Order: ' + PCA.map(x => pcOn(x[0]) ? '<b>' + esc(IC[x[0]]) + '</b>' : '<s>' + esc(IC[x[0]]) + '</s>').join(' → ') + '. UI/UX is skipped when you ask to change a page that already exists.</p>'
    + w.map(x => '<p class="note warn">' + esc(x) + '</p>').join('');
}
function pzSevCls(s) { return String(s || '').replace(/[^a-z]/g, ''); }
function pzCheckPresets(on) {
  const S = pzSec();
  return Object.entries(S.presets || {}).map(([k, p]) => {
    const ids = S.items.filter(i => p.sev.includes(i.sev)).map(i => i.id);
    const same = ids.length === on.size && ids.every(x => on.has(x));
    return `<button type="button" data-sp="${esc(k)}" class="${same ? 'on' : ''}">${esc(p.label)}</button>`;
  }).join('') + `<button type="button" data-sp="none" class="${on.size ? '' : 'on'}">None</button>`;
}
function pzCounts() {
  const S = pzSec(), on = new Set(pzIds());
  $('scn').textContent = on.size + ' of ' + S.items.length + ' checks on';
  $('scp').innerHTML = pzCheckPresets(on);
  document.querySelectorAll('#sclist .scg').forEach(g => { const it = [...g.querySelectorAll('[data-ck]')]; g.querySelector('.scgh small').textContent = it.filter(x => x.checked).length + ' of ' + it.length; });
}
function pzDrawChecks() {
  const S = pzSec(), on = new Set(pzIds());
  $('scanon').checked = pzScan();
  $('sclist').innerHTML = Object.keys(S.cats || {}).map(c => {
    const it = S.items.filter(i => i.cat === c); if (!it.length) return '';
    return `<div class="scg"><div class="scgh"><b>${esc(S.cats[c])}</b><small></small><span><button type="button" class="mini" data-cat="${esc(c)}" data-act="all">All</button><button type="button" class="mini" data-cat="${esc(c)}" data-act="none">None</button></span></div>`
      + it.map(i => `<label class="sci"><input type="checkbox" data-ck="${esc(i.id)}" ${on.has(i.id) ? 'checked' : ''}><span class="sev sev-${pzSevCls(i.sev)}">${esc(i.sev)}</span><span class="sct"><b>${esc(i.title)}</b><small>${esc(i.check)}</small></span>${i.online ? '<i class="onl" title="Matters for sites that run online">online</i>' : ''}</label>`).join('') + '</div>';
  }).join('');
  pzCounts();
}
function pzDrawSettings() {
  if (!$('stgs')) return;
  document.querySelectorAll('#stgs .stg').forEach(r => {
    const k = r.dataset.st, on = pcOn(k), cb = r.querySelector('input[data-st]'), sel = r.querySelector('select');
    if (cb) cb.checked = on; r.classList.toggle('off', !on); if (sel) sel.disabled = !on;
  });
  $('pps').innerHTML = pzPresetHtml(); $('stgx').innerHTML = pzHints();
  pzDrawChecks();
}
function pzAll() {
  drawPC(); pzFlow();
  const pp = $('pipepre'); if (pp) pp.innerHTML = pzPresetHtml();
  pzDrawSettings();
}

/* ---- small markdown renderer for the agents' notes (escapes everything first) ---- */
function pzMd(t) {
  const inl = s => esc(s).replace(/\*\*(.+?)\*\*/g, '<b>$1</b>').replace(/`([^`]+)`/g, '<code>$1</code>')
    .replace(/#([0-9a-fA-F]{6})\b/g, (m, x) => '<i class="pzsw" style="background:#' + x + '"></i><code>#' + x + '</code>');
  const L = String(t || '').replace(/```[\s\S]*?```/g, '').split('\n');
  let h = '', list = null, tbl = [];
  const flush = () => { if (list) { h += '</' + list + '>'; list = null; } };
  const flushT = () => {
    if (!tbl.length) return;
    const rows = tbl.filter(r => !/^\s*\|?\s*:?-{2,}/.test(r)).map(r => r.trim().replace(/^\||\|$/g, '').split('|').map(c => c.trim()));
    h += '<div class="pzscroll"><table class="pzt">' + rows.map((r, i) => '<tr>' + r.map(c => '<' + (i ? 'td' : 'th') + '>' + inl(c) + '</' + (i ? 'td' : 'th') + '>').join('') + '</tr>').join('') + '</table></div>';
    tbl = [];
  };
  for (const raw of L) {
    const l = raw.replace(/\s+$/, ''); let m;
    if (/^\s*\|/.test(l)) { flush(); tbl.push(l); continue; }
    flushT();
    if (!l.trim()) { flush(); continue; }
    if ((m = l.match(/^#{1,6}\s+(.*)/))) { flush(); h += '<h5>' + inl(m[1]) + '</h5>'; continue; }
    if ((m = l.match(/^\s*[-*\u2022]\s+(.*)/))) { if (list !== 'ul') { flush(); h += '<ul>'; list = 'ul'; } h += '<li>' + inl(m[1]) + '</li>'; continue; }
    if ((m = l.match(/^\s*\d+[.)]\s+(.*)/))) { if (list !== 'ol') { flush(); h += '<ol>'; list = 'ol'; } h += '<li>' + inl(m[1]) + '</li>'; continue; }
    flush(); h += '<p>' + inl(l) + '</p>';
  }
  flush(); flushT(); return h;
}
function pzSections(t) {
  const parts = String(t || '').replace(/```[\s\S]*?```/g, '').split(/^##\s+/m);
  const pre = parts.shift().trim();
  let h = pre ? '<div class="pzmd">' + pzMd(pre) + '</div>' : '';
  parts.forEach((p, i) => {
    const nl = p.indexOf('\n'), title = (nl < 0 ? p : p.slice(0, nl)).trim(), body = nl < 0 ? '' : p.slice(nl + 1);
    h += `<details class="pzsec"${i < 2 ? ' open' : ''}><summary>${esc(title)}</summary><div class="pzmd">${pzMd(body)}</div></details>`;
  });
  return h || '<div class="pzmd">' + pzMd(t) + '</div>';
}

/* ---- Implementation overview: UI/UX ---- */
function pzAudit(h) {
  const c = re => (h.match(re) || []).length;
  const imgs = c(/<img\b/gi), noAlt = c(/<img\b(?![^>]*\balt\s*=)[^>]*>/gi);
  const fields = c(/<(?:input|select|textarea)\b(?![^>]*type\s*=\s*["']?(?:hidden|submit|button)\b)/gi), labels = c(/<label\b/gi) + c(/\baria-label(?:ledby)?\s*=/gi);
  const h1 = c(/<h1\b/gi), inl = c(/\son[a-z]+\s*=/gi), mq = c(/@media/gi);
  return [
    ['Viewport meta tag', /<meta[^>]+name=["']viewport/i.test(h), 'needed for phones'],
    ['Page language set', /<html[^>]+\blang\s*=/i.test(h), 'screen readers pick the voice from it'],
    ['One main heading (h1)', h1 === 1, h1 + ' found'],
    ['Images have alt text', noAlt === 0, imgs ? (imgs - noAlt) + ' of ' + imgs : 'no images'],
    ['Form fields have labels', !fields || labels >= fields, fields ? labels + ' labels for ' + fields + ' fields' : 'no fields'],
    ['Responsive rules', mq > 0, mq + ' @media rule' + (mq === 1 ? '' : 's')],
    ['Visible focus styles', /:focus/i.test(h), ''],
    ['Respects reduced motion', !/animation|transition/i.test(h) || /prefers-reduced-motion/i.test(h), ''],
    ['No inline event handlers', inl === 0, inl + ' found'],
    ['Light and dark colours', /prefers-color-scheme/i.test(h), 'optional']
  ];
}
function pzAuditHtml(rows) {
  return '<div class="pzaud">' + rows.map(([l, ok, d]) => `<div class="${ok ? 'ok' : 'no'}"><i class="bi bi-${ok ? 'check-circle-fill' : 'exclamation-circle'}"></i><span>${esc(l)}${d ? '<small>' + esc(d) + '</small>' : ''}</span></div>`).join('') + '</div>';
}
function pzUxView(S) {
  const ux = S.filter(s => s.agent === 'ux').slice(-1)[0], fe = [...S].reverse().find(s => s.agent === 'frontend' && (s.html || s.output));
  let h = '';
  if (ux && ux.output) {
    const cols = [...new Set((ux.output.match(/#[0-9a-fA-F]{6}\b/g) || []).map(x => x.toLowerCase()))].slice(0, 14);
    if (cols.length) h += '<div class="pzblk"><h4>Palette</h4><div class="pzchips">' + cols.map(c => `<span class="pzchip"><i style="background:${c}"></i>${c}</span>`).join('') + '</div></div>';
    h += '<div class="pzblk"><h4>Design spec</h4>' + pzSections(ux.output) + '</div>';
  } else h += '<p class="note">The UI/UX stage did not run for this build. Turn it on in Settings &gt; Pipeline (or pick the Full preset) to get a design spec before any code is written.</p>';
  const html = fe && (fe.html || exH(fe.output));
  if (html) h += '<div class="pzblk"><h4>Frontend quick check</h4>' + pzAuditHtml(pzAudit(html)) + '</div>';
  return h;
}

/* ---- Implementation overview: backend ---- */
function pzBackend(out) {
  out = String(out || '');
  const B = blocks(out), files = [], seen = new Set();
  B.forEach(b => {
    if (b.l === 'sql') return;
    const nm = (b.c.match(/^\s*(?:<\?php\s*)?(?:\/\/|#|\/\*|<!--)\s*file:\s*([\w.\/-]+)/m) || [])[1];
    if (nm && !seen.has(nm)) { seen.add(nm); files.push({p: nm, kb: b.c.length / 1024}); }
  });
  const sql = B.filter(b => b.l === 'sql').map(b => b.c).join('\n') || (out.match(/CREATE TABLE[\s\S]*?\);/gi) || []).join('\n');
  const tables = [...new Set([...sql.matchAll(/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?[`"]?(\w+)[`"]?/gi)].map(m => m[1]))];
  const ep = new Map(), add = (m, p) => ep.set(m.toUpperCase() + ' ' + p, {m: m.toUpperCase(), p});
  for (const m of out.matchAll(/\b(GET|POST|PUT|PATCH|DELETE)\s+(\/[\w\-\/{}:.?=&]*)/g)) add(m[1], m[2]);
  for (const m of out.matchAll(/Route::(get|post|put|patch|delete)\(\s*['"]([^'"]+)/gi)) add(m[1], m[2]);
  for (const m of out.matchAll(/\b(?:app|router)\.(get|post|put|patch|delete)\(\s*['"]([^'"]+)/gi)) add(m[1], m[2]);
  for (const m of out.matchAll(/@(?:app|router|bp)\.(get|post|put|patch|delete)\(\s*['"]([^'"]+)/gi)) add(m[1], m[2]);
  const val = (out.match(/\b(?:validate[ds]?|required|filter_var|FILTER_VALIDATE_\w+|max:\d+|min:\d+|maxlength|Joi\.\w+|z\.\w+\()/gi) || []).length;
  const M = [['Prepared statements', /prepare\s*\(|bindParam|bindValue|execute\(\s*\[|parameteri[sz]ed|Eloquent|Prisma|SQLAlchemy|\bORM\b/i], ['Password hashing', /password_hash|bcrypt|argon2|PASSWORD_DEFAULT|Hash::make|make_password/i],
    ['CSRF protection', /csrf|_token|xsrf/i], ['Sessions', /session_start|express-session|session_regenerate_id|Sanctum|JWT/i], ['Output escaping', /htmlspecialchars|htmlentities|esc_html|textContent|auto-?escap/i],
    ['Input validation', /filter_var|validate|Validator|Joi|zod|FILTER_VALIDATE/i], ['Rate limiting', /rate.?limit|throttle/i], ['Security headers', /helmet|Content-Security-Policy|X-Frame-Options/i]];
  return {files, tables, eps: [...ep.values()].slice(0, 40), val, has: M.map(([l, re]) => [l, re.test(out)])};
}
function pzBackendView(S) {
  const be = S.filter(s => s.agent === 'backend').slice(-1)[0]; if (!be) return '';
  if (!be.output) return '<p class="note">The Backend Agent did not return anything.</p>';
  const b = pzBackend(be.output), tile = (n, l) => `<div class="pzt1"><b>${n}</b><span>${l}</span></div>`;
  let h = '<div class="pzt1s">' + tile(b.files.length, 'Files') + tile(b.eps.length, 'Endpoints') + tile(b.tables.length, 'Tables') + tile(b.val, 'Validation rules') + '</div>';
  h += '<div class="pzblk"><h4>Protections found in the code</h4><div class="pzchips">' + b.has.map(([l, ok]) => `<span class="pzchip ${ok ? 'ok' : 'no'}"><i class="bi bi-${ok ? 'check-lg' : 'dash-lg'}"></i>${esc(l)}</span>`).join('') + '</div></div>';
  if (b.eps.length) h += '<div class="pzblk"><h4>Endpoints</h4><div class="pzeps">' + b.eps.map(e => `<div><span class="pzm pzm-${e.m.toLowerCase()}">${esc(e.m)}</span><code>${esc(e.p)}</code></div>`).join('') + '</div></div>';
  if (b.tables.length) h += '<div class="pzblk"><h4>Database tables</h4><div class="pzchips">' + b.tables.map(t => `<span class="pzchip"><i class="bi bi-table"></i>${esc(t)}</span>`).join('') + '</div></div>';
  if (b.files.length) h += '<div class="pzblk"><h4>Files</h4><div class="pzfiles">' + b.files.map(f => `<div><i class="bi bi-file-earmark-code"></i><code>${esc(f.p)}</code><small>${f.kb.toFixed(1)} KB</small></div>`).join('') + '</div></div>';
  h += '<div class="pzblk"><h4>Notes</h4>' + pzSections(be.output) + '</div>';
  return h;
}

/* ---- Implementation overview: security ---- */
const PZ_ICON = {pass: 'check-circle-fill', fail: 'x-circle-fill', partial: 'dash-circle-fill', na: 'slash-circle', unchecked: 'question-circle'};
const pzOpen = r => r.status === 'fail' || r.status === 'partial';
function pzVerdict(c) {
  const o = c.open_by_severity || {}, cn = c.counts || {}, serious = (o.critical || 0) + (o.high || 0), open = (cn.fail || 0) + (cn.partial || 0), sc = c.score == null ? '' : 'Score ' + c.score + '/100';
  if (serious) return ['warn', (sc ? sc + ' \u00b7 ' : '') + serious + ' serious open'];
  if (open) return ['', (sc ? sc + ' \u00b7 ' : '') + open + ' to improve'];
  return ['ok', sc || 'No open issues'];
}
function pzScanHtml(sc) {
  const f = sc.findings || [];
  return `<div class="pzblk"><h4>Code scan <small>${sc.rules} fixed rules \u00b7 ${sc.blocks} code block${sc.blocks === 1 ? '' : 's'}</small></h4>`
    + (f.length ? f.map(x => `<div class="pzf"><span class="sev sev-${pzSevCls(x.sev)}">${esc(x.sev)}</span><div><b>${esc(x.rule)}</b> <code>${esc(x.id)}</code><small>${esc(x.where)}${x.line ? ' \u00b7 line ' + x.line : ''}</small>${x.snippet ? '<pre>' + esc(x.snippet) + '</pre>' : ''}</div></div>`).join('')
      : '<p class="note">No risky patterns found by the fixed rules. That does not replace a real review.</p>') + '</div>';
}
function pzSecView(S) {
  const se = S.filter(s => s.agent === 'security').slice(-1)[0]; if (!se) return '';
  const c = se.checks; let h = '';
  if (c && c.items && c.items.length && c.reviewed) {
    const cn = c.counts || {}, open = (cn.fail || 0) + (cn.partial || 0), sc = c.score;
    if (pzSF === null) pzSF = open ? 'open' : 'all';
    const chip = (k, l) => cn[k] ? `<span class="pzchip st-${k}"><i class="bi bi-${PZ_ICON[k]}"></i>${cn[k]} ${l}</span>` : '';
    h += `<div class="pzsum"><div class="pzring" style="--p:${sc == null ? 0 : sc}"><b>${sc == null ? 'n/a' : sc}</b><small>/100</small></div><div class="pzsumt"><div class="pzchips">${chip('pass', 'passed')}${chip('fail', 'failed')}${chip('partial', 'partial')}${chip('na', 'n/a')}${chip('unchecked', 'not reviewed')}</div>${c.summary ? '<p>' + esc(c.summary) + '</p>' : ''}<div class="pzacts"><button type="button" class="mini" data-copy="1"><i class="bi bi-clipboard"></i> Copy report</button>${open ? '<button type="button" class="mini" data-fix="1"><i class="bi bi-wrench-adjustable"></i> Ask AI to fix open items</button>' : ''}</div></div></div>`;
    const F = [['open', 'Open'], ['serious', 'Critical + high'], ['pass', 'Passed'], ['all', 'All']];
    h += '<div class="ppre pzflt" id="pzflt">' + F.map(([k, l]) => `<button type="button" data-sf="${k}" class="${pzSF === k ? 'on' : ''}">${l}</button>`).join('') + '</div>';
    const keep = r => pzSF === 'all' ? true : pzSF === 'open' ? pzOpen(r) : pzSF === 'serious' ? pzOpen(r) && (r.sev === 'critical' || r.sev === 'high') : r.status === 'pass';
    const cats = pzSec().cats || {}; let any = false;
    Object.keys(cats).concat(['']).forEach(cat => {
      const rows = c.items.filter(r => (cat ? r.cat === cat : !cats[r.cat]) && keep(r)); if (!rows.length) return; any = true;
      h += `<div class="pzcat"><h4>${esc(cats[cat] || 'Other')}</h4>` + rows.map(r =>
        `<div class="pzr s-${pzSevCls(r.status)}"><span class="pzst" title="${esc(r.status)}"><i class="bi bi-${PZ_ICON[r.status] || 'question-circle'}"></i></span><div class="pzrb"><div class="pzrt"><code>${esc(r.id)}</code><b>${esc(r.title)}</b><span class="sev sev-${pzSevCls(r.sev)}">${esc(r.sev)}</span>${r.scan ? '<span class="pzscan" title="Also found by the code scan">scan</span>' : ''}</div>${r.finding ? '<p>' + esc(r.finding) + '</p>' : ''}${r.fix ? '<p class="fix"><i class="bi bi-wrench-adjustable"></i> ' + esc(r.fix) + '</p>' : ''}</div></div>`).join('') + '</div>';
    });
    if (!any) h += '<p class="note">Nothing in this view.</p>';
    const top = String(se.output || '').replace(/```json[\s\S]*?```/gi, '').trim();
    if (top) h += '<div class="pzblk"><h4>Top fixes</h4>' + pzSections(top) + '</div>';
  } else {
    h += '<p class="note">' + (se.status === 'error' ? 'The Security Agent did not finish.' : 'The Security Agent answered without the checklist table, so its notes are shown as written.') + '</p><div class="pzmd">' + pzMd(String(se.output || '').replace(/```json[\s\S]*?```/gi, '')) + '</div>';
  }
  if (se.scan) h += pzScanHtml(se.scan);
  return h;
}
const pzCell = s => String(s || '').replace(/\|/g, '/').replace(/\s+/g, ' ').trim();
/** The security result as Markdown. full = the whole table (for the package); otherwise a short list of what is still open. */
function pzSecMd(full) {
  const se = ((last && last.steps) || []).filter(s => s.agent === 'security').slice(-1)[0]; if (!se) return '(none)';
  const c = se.checks, top = String(se.output || '').replace(/```json[\s\S]*?```\s*/i, '').trim();
  if (!c || !c.items || !c.items.length) return top || '(none)';
  const cn = c.counts || {};
  let m = (full ? '# Security checklist\n\n' : '') + 'Score ' + (c.score == null ? 'n/a' : c.score + '/100') + ' \u00b7 passed ' + (cn.pass || 0) + ' \u00b7 failed ' + (cn.fail || 0) + ' \u00b7 partial ' + (cn.partial || 0) + ' \u00b7 n/a ' + (cn.na || 0) + (cn.unchecked ? ' \u00b7 not reviewed ' + cn.unchecked : '') + '\n\n';
  if (c.summary) m += c.summary + '\n\n';
  if (full) m += '| ID | Severity | Status | Check | Finding | Fix |\n|---|---|---|---|---|---|\n' + c.items.map(r => `| ${r.id} | ${r.sev} | ${r.status}${r.scan ? ' (scan)' : ''} | ${pzCell(r.title)} | ${pzCell(r.finding)} | ${pzCell(r.fix)} |`).join('\n');
  else m += c.items.filter(pzOpen).map(r => `- [${r.status}] ${r.id} (${r.sev}) ${pzCell(r.title)}${r.finding ? ': ' + pzCell(r.finding) : ''}${r.fix ? ' -> ' + pzCell(r.fix) : ''}`).join('\n');
  if (se.scan && se.scan.findings && se.scan.findings.length) m += '\n\n## Code scan\n\n' + se.scan.findings.map(f => `- ${f.sev} ${f.id} ${f.rule} (${f.where}${f.line ? ' line ' + f.line : ''})${f.snippet ? ': ' + f.snippet.replace(/`/g, "'") : ''}`).join('\n');
  if (top) m += '\n\n' + top;
  return m + '\n';
}
function pzFixAsk() {
  const se = ((last && last.steps) || []).filter(s => s.agent === 'security').slice(-1)[0], c = se && se.checks; if (!c) return;
  const rows = c.items.filter(pzOpen).sort((a, b) => ['critical', 'high', 'medium', 'low'].indexOf(a.sev) - ['critical', 'high', 'medium', 'low'].indexOf(b.sev));
  const txt = 'Fix these security findings in the current page and backend, most serious first, and keep everything else the same:\n' + rows.map(r => `- ${r.id} (${r.sev}) ${r.title}${r.finding ? ': ' + pzCell(r.finding) : ''}${r.fix ? ' Fix: ' + pzCell(r.fix) : ''}`).join('\n');
  const p = $('prompt'); p.value = txt; if (typeof grow === 'function') grow(); showOut(false); p.focus(); toast('The fix request is in the message box. Press send.');
}

/* ---- Implementation overview: QA ---- */
function pzQaView(S) {
  const qa = S.filter(s => s.agent === 'qa').slice(-1)[0]; if (!qa) return '';
  if (!qa.output) return '<p class="note">The QA Agent did not return anything.</p>';
  const files = blocks(qa.output).map(b => (b.c.match(/^\s*(?:<\?php\s*)?(?:\/\/|#|\/\*|<!--)\s*file:\s*([\w.\/-]+)/m) || [])[1]).filter(Boolean);
  return (files.length ? '<div class="pzblk"><h4>Test files</h4><div class="pzfiles">' + files.map(f => `<div><i class="bi bi-file-earmark-check"></i><code>${esc(f)}</code></div>`).join('') + '</div></div>' : '') + '<div class="pzblk"><h4>Test plan</h4>' + pzSections(qa.output) + '</div>';
}

/* ---- the card itself ---- */
function pzImpl() {
  const box = $('impl'); if (!box) return;
  const S = (last && last.steps) || [], has = a => S.some(s => s.agent === a && (s.output || s.html));
  const se = S.filter(s => s.agent === 'security').slice(-1)[0], openN = se && se.checks ? (se.checks.counts.fail || 0) + (se.checks.counts.partial || 0) : 0;
  const tabs = [['ux', 'UI/UX', 'palette', has('ux') || has('frontend')], ['be', 'Backend', 'hdd-rack', has('backend')], ['se', 'Security', 'shield-check', has('security')], ['qa', 'QA', 'patch-check', has('qa')]].filter(t => t[3]);
  if (!tabs.length) { box.hidden = true; return; }
  box.hidden = false; if (!tabs.some(t => t[0] === pzTab)) pzTab = tabs[0][0];
  $('impt').innerHTML = tabs.map(([k, l, ic]) => `<button type="button" role="tab" data-it="${k}" aria-selected="${pzTab === k}" class="${pzTab === k ? 'on' : ''}"><i class="bi bi-${ic}"></i> ${l}${k === 'se' && openN ? '<em>' + openN + '</em>' : ''}</button>`).join('');
  const sc = $('impb').scrollTop;
  $('impb').innerHTML = pzTab === 'ux' ? pzUxView(S) : pzTab === 'be' ? pzBackendView(S) : pzTab === 'se' ? pzSecView(S) : pzQaView(S);
  $('impb').scrollTop = sc;
}

/* ---- events ---- */
$('pipepre').addEventListener('click', e => { const b = e.target.closest('[data-pp]'); if (b) pzApplyPreset(b.dataset.pp); });
$('pps').addEventListener('click', e => { const b = e.target.closest('[data-pp]'); if (b) pzApplyPreset(b.dataset.pp); });
$('pipecfg').onclick = () => { openDlg('config'); dtab('pipeline'); };
$('stgs').addEventListener('change', e => {
  const t = e.target.closest('input[data-st]'); if (!t) return; const k = t.dataset.st;
  if (!t.checked && PCA.filter(x => x[0] !== k && pcOn(x[0])).length === 0) { t.checked = true; toast('At least one pipeline stage must stay on'); return; }
  PC.agents[k] = t.checked; pcSave(); pzAll();
});
Object.values(PZ_SEL).forEach(id => { const el = $(id); if (el) el.addEventListener('change', () => pzFlow()); });
const pzNode = e => {
  const n = e.target.closest('.flow .n[data-st]'); if (!n) return; const k = n.dataset.st;
  if (pcOn(k) && PCA.filter(x => x[0] !== k && pcOn(x[0])).length === 0) { toast('At least one pipeline stage must stay on'); return; }
  PC.agents[k] = !pcOn(k); pcSave(); pzAll();
};
$('pipe').addEventListener('click', pzNode);
$('pipe').addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pzNode(e); } });
$('scp').addEventListener('click', e => {
  const b = e.target.closest('[data-sp]'); if (!b) return; const S = pzSec(), p = (S.presets || {})[b.dataset.sp];
  pzSetIds(b.dataset.sp === 'none' ? [] : p ? S.items.filter(i => p.sev.includes(i.sev)).map(i => i.id) : pzIds()); pzDrawChecks();
});
$('scanon').addEventListener('change', e => { PC.scan = e.target.checked; pcSave(); });
$('sclist').addEventListener('change', e => {
  const t = e.target.closest('[data-ck]'); if (!t) return; const s = new Set(pzIds());
  if (t.checked) s.add(t.dataset.ck); else s.delete(t.dataset.ck); pzSetIds([...s]); pzCounts();
});
$('sclist').addEventListener('click', e => {
  const b = e.target.closest('[data-cat]'); if (!b) return; const s = new Set(pzIds());
  pzSec().items.filter(i => i.cat === b.dataset.cat).forEach(i => { if (b.dataset.act === 'all') s.add(i.id); else s.delete(i.id); });
  pzSetIds([...s]); pzDrawChecks();
});
$('impt').addEventListener('click', e => { const b = e.target.closest('[data-it]'); if (b) { pzTab = b.dataset.it; pzImpl(); } });
$('impb').addEventListener('click', async e => {
  const f = e.target.closest('[data-sf]'); if (f) { pzSF = f.dataset.sf; pzImpl(); return; }
  if (e.target.closest('[data-fix]')) { pzFixAsk(); return; }
  if (e.target.closest('[data-copy]')) { try { await navigator.clipboard.writeText(pzSecMd(true)); toast('Security report copied'); } catch (x) { toast('Select the text and copy it'); } }
});
pzAll();
