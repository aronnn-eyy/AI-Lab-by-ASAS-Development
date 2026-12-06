<dialog id="pvdlg" aria-label="Preview"><div class="pvd"><div class="hd"><b>Preview</b><button type="button" class="mini" id="pvclose"><i class="bi bi-x-lg"></i> Close</button></div><div class="stage"></div><div class="acts"></div></div></dialog>
<dialog id="tdlg" class="sheet" aria-labelledby="ttl"><div class="sheet-in"><div class="sh-grab" aria-hidden="true"></div>
<div class="sh-hd"><h2 id="ttl"><i class="bi bi-sliders"></i> Build target <small id="tcatl" class="tcatl"></small></h2><button type="button" class="iconbtn" id="tclose" aria-label="Close"><i class="bi bi-x-lg"></i></button></div>
<div class="sh-bd"><div class="tchips" id="tchips"></div>
<div class="target" id="target" role="group" aria-label="Build target">
<div class="tg full"><span class="tgl"><i class="bi bi-toggles"></i> Run on</span><div class="btn-group seg2" role="group" id="envseg"><button type="button" class="btn btn-outline-primary active" data-m="local"><i class="bi bi-pc-display"></i> Localhost</button><button type="button" class="btn btn-outline-primary" data-m="online"><i class="bi bi-cloud"></i> Online</button></div></div>
<div class="tg"><label for="lang"><i class="bi bi-code-slash"></i> Language</label><select id="lang" class="form-select"></select></div>
<div class="tg"><label for="stack"><i class="bi bi-stack"></i> Stack</label><select id="stack" class="form-select"></select></div>
<div class="tg"><label for="srv"><i class="bi bi-hdd-network"></i> Server</label><select id="srv" class="form-select"></select></div>
<div class="tg"><label for="css"><i class="bi bi-palette"></i> Styling</label><select id="css" class="form-select"></select></div></div>
<div class="target" id="tcat" role="group" aria-label="Options for this category" hidden></div>
<div class="tinfo" id="tinfo"></div>
<section class="adv" id="advwrap" aria-labelledby="advttl"><div class="adv-hd"><h3 id="advttl"><i class="bi bi-sliders2"></i> Advanced</h3><button type="button" class="mini" id="advrst"><i class="bi bi-arrow-counterclockwise"></i> Reset</button></div>
<div class="adv-pre" id="advpre" role="group" aria-label="Presets"></div>
<div class="adv-tabs" id="advtabs" role="tablist" aria-label="Advanced groups"></div>
<div class="target adv-pn" id="advpn" role="tabpanel"></div>
<details class="adv-pv"><summary><i class="bi bi-eye"></i> What the AI will be told</summary><pre id="advpv"></pre></details></section></div>
<div class="sh-ft"><button type="button" class="btn btn-primary w-100" id="tdone"><i class="bi bi-check-lg"></i> Done</button></div></div></dialog>
<div class="amenu" id="cmenu" role="menu" aria-label="What to create" hidden></div>
<div class="amenu" id="amenu" role="menu" aria-label="Add to message" hidden><button type="button" class="ami" role="menuitem" data-am="cam"><i class="bi bi-camera"></i><span>Camera</span></button><button type="button" class="ami" role="menuitem" data-am="pho"><i class="bi bi-image"></i><span>Photos</span></button><button type="button" class="ami" role="menuitem" data-am="file"><i class="bi bi-file-earmark-arrow-up"></i><span>Files</span></button><button type="button" class="ami" role="menuitem" data-am="zip"><i class="bi bi-file-earmark-zip"></i><span>Project (.zip)</span></button><hr><button type="button" class="ami" role="menuitem" data-am="plugins"><i class="bi bi-plug"></i><span>Plugins</span></button><button type="button" class="ami" role="menuitem" data-am="ext"><i class="bi bi-magic"></i><span>Create</span></button><button type="button" class="ami" role="menuitem" data-am="tpl"><i class="bi bi-layout-text-window-reverse"></i><span>Templates</span></button></div>
<input type="file" id="fcam" accept="image/*" capture="environment" hidden><input type="file" id="fpho" accept="image/*" multiple hidden><input type="file" id="fzip" accept=".zip,application/zip,application/x-zip-compressed" hidden>
