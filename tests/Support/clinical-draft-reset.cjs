const fs=require('node:fs'), http=require('node:http'), path=require('node:path'), assert=require('node:assert/strict'), {spawn}=require('node:child_process');
const root=process.cwd(), dir=path.join(root,'storage/framework/testing/clinical-draft-reset');
const fixture=JSON.parse(fs.readFileSync(path.join(dir,'fixture.json'),'utf8'));
const server=http.createServer((req,res)=>{
    if(req.url==='/runtime.js'){res.setHeader('Content-Type','text/javascript');return res.end(fs.readFileSync(path.join(root,'vendor/livewire/livewire/dist/livewire.esm.js')));}
    res.setHeader('Content-Type','text/html;charset=utf-8');
    res.end(`<!doctype html><meta charset="utf-8">${fixture.html.replaceAll('$wire','previewWire')}<script>window.previewWire={values:{},set(p,v){this.values[p]=v},get(){return null},$entangle(p){return p.endsWith('.procedures')?[]:null}};</script><script type="module">import{Alpine}from'/runtime.js';window.Alpine=Alpine;Alpine.start();window.ready=true;</script>`);
});
const delay=ms=>new Promise(r=>setTimeout(r,ms));
(async()=>{
    await new Promise(r=>server.listen(0,'127.0.0.1',r));
    const profile=fs.mkdtempSync(path.join(dir,'chrome-'));
    const chrome=spawn('C:/Program Files/Google/Chrome/Application/chrome.exe',['--no-sandbox','--headless=new','--disable-gpu','--no-first-run','--remote-debugging-port=0','--user-data-dir='+profile,'about:blank'],{windowsHide:true,stdio:'ignore'});
    let ws;
    try{
        let tabs; for(let i=0;i<70;i++){try{const port=fs.readFileSync(path.join(profile,'DevToolsActivePort'),'utf8').split('\n')[0];tabs=await(await fetch('http://127.0.0.1:'+port+'/json')).json();break;}catch{await delay(100);}}
        assert.ok(tabs); ws=new WebSocket(tabs.find(t=>t.type==='page').webSocketDebuggerUrl);
        await new Promise(r=>ws.addEventListener('open',r,{once:true})); let seq=0;const pending=new Map();
        ws.addEventListener('message',e=>{const m=JSON.parse(e.data);if(m.id){const p=pending.get(m.id);pending.delete(m.id);m.error?p.reject(m.error):p.resolve(m.result);}});
        const send=(method,params={})=>new Promise((resolve,reject)=>{const id=++seq;pending.set(id,{resolve,reject});ws.send(JSON.stringify({id,method,params}));});
        const evaluate=async expression=>{const r=await send('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});if(r.exceptionDetails)throw Error(JSON.stringify(r.exceptionDetails));return r.result.value;};
        await send('Page.navigate',{url:'http://127.0.0.1:'+server.address().port+'/'});
        for(let i=0;i<70;i++){if(await evaluate('!!window.ready'))break;await delay(100);}
        const state=()=>evaluate(`(()=>{const e=Alpine.$data(document.querySelector('.clinical-workspace'));return {rows:JSON.parse(JSON.stringify(e.rows)),draft:JSON.parse(JSON.stringify(e.draft)),backup:e.draftBackup,dirty:e.dirty,pending:previewWire.values['mountedActions.0.data.clinical_draft_pending']}})()`);
        const action=async code=>{await evaluate(`(()=>{const e=Alpine.$data(document.querySelector('.clinical-workspace'));${code}})()`);await delay(120);};
        await action("e.draft.type='implantation';e.procedureChanged();e.toggleTooth('11');");
        assert.equal((await state()).dirty,true);
        await action('e.commit();');assert.equal((await state()).dirty,false);
        await action("e.draft.type='implant_removal';e.procedureChanged();e.toggleTooth('21');e.draft.quantity=1;");
        const immediate=await evaluate(`(()=>{const e=Alpine.$data(document.querySelector('.clinical-workspace'));e.commit();return previewWire.values['mountedActions.0.data.clinical_draft_pending']})()`);
        assert.equal(immediate,false,'Save immediately after Add must receive a clean pending flag');
        await delay(120);
        const saved=await state();assert.equal(saved.rows.length,2);assert.equal(saved.dirty,false);assert.equal(saved.pending,false);assert.equal(saved.backup,null);
        assert.equal(await evaluate("previewWire.values['mountedActions.0.data.clinical_procedure_draft']"),null);
        assert.deepEqual(saved.rows.map(r=>[r.type,r.teeth]),[['implantation',['11']],['implant_removal',['21']]]);
        // Empty hidden x-model fields/default dates must remain clean after all effects settle.
        await action("e.draft.quantity='';e.draft.manufacturer_name='';e.changeDirection('therapy');");assert.equal((await state()).dirty,false);
        await action("e.draft.notes='Unfinished note';");assert.equal((await state()).pending,true);
        await action('e.reset();e.edit(0);');assert.equal((await state()).dirty,false);
        await action("e.draft.notes='Changed implant note';");assert.equal((await state()).dirty,true);
        await action('e.commit();');assert.equal((await state()).pending,false);assert.equal((await state()).rows.length,2);
        await action("e.changeDirection('therapy');e.draft.type='check';e.procedureChanged();e.commit();");assert.equal((await state()).dirty,false);assert.equal((await state()).rows.length,3);
        fs.writeFileSync(path.join(dir,'result.json'),JSON.stringify(saved));
        console.log('PASS: actual Alpine hidden inputs, add/update resets, mixed directions, meaningful unfinished edits, and deferred pending synchronization');
    }finally{if(ws){ws.send(JSON.stringify({id:99999,method:'Browser.close'}));ws.close();}chrome.kill();server.closeAllConnections();server.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
