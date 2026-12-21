const fs=require('node:fs'),http=require('node:http'),path=require('node:path'),assert=require('node:assert/strict'),{spawn}=require('node:child_process');
const root=process.cwd(),dir=path.join(root,'storage/framework/testing/orthopedic-row-preview');
const theme=fs.readdirSync(path.join(root,'public/build/assets')).find(n=>n.startsWith('theme-')&&n.endsWith('.css'));
const server=http.createServer((req,res)=>{
 if(req.url==='/runtime.js'){res.setHeader('Content-Type','text/javascript');return res.end(fs.readFileSync(path.join(root,'vendor/livewire/livewire/dist/livewire.esm.js')));}
 if(req.url==='/theme.css'){res.setHeader('Content-Type','text/css');return res.end(fs.readFileSync(path.join(root,'public/build/assets',theme)));}
 const locale=req.url==='/en'?'en':'ka';
 const fragment=fs.readFileSync(path.join(dir,locale+'-fragment.html'),'utf8').replaceAll('$wire','previewWire');
 res.setHeader('Content-Type','text/html;charset=utf-8');
 res.end(`<!doctype html><meta charset="utf-8"><link rel="stylesheet" href="/theme.css"><style>*{box-sizing:border-box}body{margin:0;padding:30px;background:#f1f5f9}.clinical-record-modal{max-width:1240px;margin:auto;background:white;border-radius:10px}.fi-modal-content{padding:18px}[x-cloak]{display:none!important}</style><div class="clinical-record-modal"><div class="fi-modal-content">${fragment}</div></div><script>window.previewWire={$entangle:p=>p.endsWith('.procedures')?[]:null,set(){},get(){return null}};</script><script type="module">import{Alpine}from'/runtime.js';window.Alpine=Alpine;Alpine.start();window.ready=true;</script>`);
});
const delay=ms=>new Promise(r=>setTimeout(r,ms));
(async()=>{
 await new Promise(r=>server.listen(8898,'127.0.0.1',r));
 const chrome=spawn('C:/Program Files/Google/Chrome/Application/chrome.exe',['--no-sandbox','--headless=new','--disable-gpu','--no-first-run','--remote-debugging-port=9239','--user-data-dir='+path.join(dir,'chrome-profile-v2'),'about:blank'],{windowsHide:true,stdio:'ignore'});
 let ws;
 try{
 let tabs;for(let i=0;i<50;i++){try{tabs=await(await fetch('http://127.0.0.1:9239/json')).json();break;}catch{await delay(100);}}
 assert.ok(tabs,'Chrome debug endpoint');ws=new WebSocket(tabs.find(t=>t.type==='page').webSocketDebuggerUrl);
 await new Promise(r=>ws.addEventListener('open',r,{once:true}));let seq=0;const pending=new Map();
 ws.addEventListener('message',e=>{const m=JSON.parse(e.data);if(m.id){const p=pending.get(m.id);pending.delete(m.id);m.error?p.reject(m.error):p.resolve(m.result);}});
 const send=(method,params={})=>new Promise((resolve,reject)=>{const id=++seq;pending.set(id,{resolve,reject});ws.send(JSON.stringify({id,method,params}));});
 const evaluate=async expression=>{const r=await send('Runtime.evaluate',{expression,awaitPromise:true,returnByValue:true});if(r.exceptionDetails)throw Error(JSON.stringify(r.exceptionDetails));return r.result.value;};
 await send('Page.enable');const results=[];
 for(const width of [1280,1440])for(const locale of ['ka','en']){
 await send('Emulation.setDeviceMetricsOverride',{width,height:1000,deviceScaleFactor:1,mobile:false});
 await send('Page.navigate',{url:'http://127.0.0.1:8898/'+locale});
 for(let i=0;i<100;i++){if(await evaluate('!!window.ready'))break;await delay(100);}
 for(const type of ['zirconia','temporary_crown','denture','implant_denture']){
 await evaluate(`(()=>{const w=Alpine.$data(document.querySelector('.clinical-workspace'));w.reset('orthopedics');w.draft.type='${type}';w.procedureChanged();if(w.isCrown()){w.draft.lab_links=[{lab_main_work_id:496,material:'Zirconia',quantity:28,confirmed:false}];w.draft.quantity=28;}})()`);await delay(80);
 const metrics=await evaluate(`(()=>{const t=document.querySelector('[data-clinical-current-procedure]'),visible=e=>e.getBoundingClientRect().width>0&&e.getBoundingClientRect().height>0,rect=e=>{const r=e.getBoundingClientRect();return {top:r.top,left:r.left,right:r.right,height:r.height,width:r.width}},inputs=[...t.querySelectorAll('input,select')].filter(visible),buttons=[...document.querySelectorAll('.cw-procedure-footer button')].filter(visible),footer=document.querySelector('.cw-procedure-footer'),notes=footer.querySelector('input');return {headers:[...t.querySelectorAll('th')].filter(visible).map(e=>e.textContent.trim()),inputs:inputs.map(rect),overflow:t.parentElement.scrollWidth-t.parentElement.clientWidth,notesRatio:notes.getBoundingClientRect().width/footer.getBoundingClientRect().width,buttons:buttons.map(rect),upper:Alpine.$data(document.querySelector('.clinical-workspace')).draft.upper_quantity??null,lower:Alpine.$data(document.querySelector('.clinical-workspace')).draft.lower_quantity??null};})()`);
 fs.writeFileSync(path.join(dir,'last-metrics.json'),JSON.stringify({width,locale,type,...metrics},null,2));fs.writeFileSync(path.join(dir,'last-desktop.png'),Buffer.from((await send('Page.captureScreenshot')).data,'base64'));
 assert.equal(metrics.overflow,0);assert.ok(metrics.inputs.length>=5);
 assert.ok(Math.max(...metrics.inputs.map(r=>r.top))-Math.min(...metrics.inputs.map(r=>r.top))<2,'inputs on same horizontal row');
 assert.ok(metrics.notesRatio>=.39&&metrics.notesRatio<=.45);assert.ok(metrics.buttons.every(r=>r.right<=width-20));
 assert.equal(metrics.upper,null);assert.equal(metrics.lower,null);
 if(type==='zirconia'||type==='temporary_crown')assert.equal(metrics.headers.length,7);else assert.equal(metrics.headers.length,6);
 results.push({width,locale,type,...metrics});
 if(width===1280&&type==='zirconia')fs.writeFileSync(path.join(dir,locale+'-desktop.png'),Buffer.from((await send('Page.captureScreenshot')).data,'base64'));
 }
 }
 fs.writeFileSync(path.join(dir,'desktop-metrics.json'),JSON.stringify(results,null,2));
 console.log('PASS: 16 real Chromium desktop layouts; aligned inputs, no horizontal scrolling, 44% notes, visible actions, no invented jaw quantities');
 }finally{ws?.close();chrome.kill();server.close();}
})().catch(e=>{console.error(e);process.exitCode=1;server.close();});
