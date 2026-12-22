const fs=require('node:fs'), http=require('node:http'), path=require('node:path'), assert=require('node:assert/strict'), {spawn}=require('node:child_process');
const root=process.cwd(), dir=path.join(root,'storage/framework/testing/clinical-save-http');
const fixture=JSON.parse(fs.readFileSync(path.join(dir,'preview.json'),'utf8'));
const delay=ms=>new Promise(r=>setTimeout(r,ms));
(async()=>{

    const profile=fs.mkdtempSync(path.join(dir,'chrome-'));
    const chrome=spawn('C:/Program Files/Google/Chrome/Application/chrome.exe',['--no-sandbox','--headless=new','--disable-gpu','--no-first-run','--remote-debugging-port=0','--user-data-dir='+profile,'about:blank'],{windowsHide:true,stdio:'ignore'});
    let ws;let requests=[],exceptions=[];
    try{
        let tabs; for(let i=0;i<70;i++){try{const port=fs.readFileSync(path.join(profile,'DevToolsActivePort'),'utf8').split('\n')[0];tabs=await(await fetch('http://127.0.0.1:'+port+'/json')).json();break;}catch{await delay(100);}}
        assert.ok(tabs); ws=new WebSocket(tabs.find(t=>t.type==='page').webSocketDebuggerUrl);
        await new Promise(r=>ws.addEventListener('open',r,{once:true})); let seq=0;const pending=new Map();
        ws.addEventListener('message',e=>{const m=JSON.parse(e.data);if(m.id){const p=pending.get(m.id);pending.delete(m.id);m.error?p.reject(m.error):p.resolve(m.result);}});
        const send=(method,params={})=>new Promise((resolve,reject)=>{const id=++seq;pending.set(id,{resolve,reject});ws.send(JSON.stringify({id,method,params}));});
        const evaluate=async expression=>{const r=await send('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});if(r.exceptionDetails)throw Error(JSON.stringify(r.exceptionDetails));return r.result.value;};
        await send('Page.enable');await send('Runtime.enable');await send('Network.enable');
        requests=[];exceptions=[];ws.addEventListener('message',e=>{const m=JSON.parse(e.data);if(m.method==='Network.requestWillBeSent'&&m.params.request.url.includes('/livewire'))requests.push({id:m.params.requestId,request:m.params.request.postData});if(m.method==='Runtime.exceptionThrown')exceptions.push(m.params.exceptionDetails);});
        const results=[];
        for(const role of ['restricted','owner']){
          await send('Network.clearBrowserCookies');await send('Page.navigate',{url:'http://127.0.0.1:8894/__save-test/'+fixture.token+'/'+role});await delay(1600); fs.writeFileSync(path.join(dir,role+'-initial.html'),await evaluate('document.documentElement.outerHTML')); for(let i=0;i<40;i++){if(await evaluate('!!window.Livewire'))break;await delay(200);}
          await evaluate(`window.pageWire=Livewire.all().find(c=>c.name.toLowerCase().includes('clinicalhistory')||c.name.includes('clinical-history')).$wire;pageWire.mountAction('addClinical',{}, {table:true})`);await delay(1000);
          await evaluate(`pageWire.set('mountedActions.0.data.patient_id',${fixture[role+'_patient'] || fixture.patient});`);await delay(600);
          await evaluate(`pageWire.set('mountedActions.0.data.doctor_id',${fixture.doctor});`);await delay(600);
          await evaluate(`window.editor=Alpine.$data(document.querySelector('.clinical-workspace'));editor.draft.type='implantation';editor.procedureChanged();editor.toggleTooth('11');editor.commit();`);await delay(300);
          await evaluate(`editor.draft.type='implant_removal';editor.procedureChanged();editor.toggleTooth('21');editor.commit();`);await delay(300);
          const before=await evaluate(`({rows:JSON.parse(JSON.stringify(editor.rows)),draft:JSON.parse(JSON.stringify(editor.draft)),pending:pageWire.get('mountedActions.0.data.clinical_draft_pending'),invalid:[...document.querySelectorAll('input:invalid,select:invalid')].map(e=>({label:e.getAttribute('aria-label'),value:e.value,min:e.min,visible:!!e.getBoundingClientRect().height}))})`);
          const count=requests.length;
          await evaluate(`[...document.querySelectorAll('button')].find(b=>b.innerText.trim()==='Save'&&b.getBoundingClientRect().height>0).click()`);await delay(1200);
          const after=await evaluate(`({modal:!!document.querySelector('.clinical-workspace'),text:document.body.innerText,errors:pageWire.__instance?.effects?.errors||null})`);
          const responses=[];for(const r of requests.slice(count)){try{responses.push({request:r.request,response:(await send('Network.getResponseBody',{requestId:r.id})).body});}catch{}}
          if(process.argv.includes('--verify')){
            assert.equal(after.modal,false,role+' saves successfully');assert.ok(requests.length>count);
            const database=JSON.parse(require('node:child_process').execFileSync('C:/Users/x/.config/herd/bin/php84/php.exe',['tests/Support/clinical-save-http.php','inspect'],{encoding:'utf8'}));
            const record=database.find(r=>r.patient_id===fixture[role+'_patient']);assert.ok(record);assert.equal(record.created_by,fixture[role]);assert.equal(record.procedures.length,2);assert.equal(record.procedures[1].details.quantity,1);assert.equal(record.audits.length,1);
            await send('Network.clearBrowserCookies');await send('Page.navigate',{url:'http://127.0.0.1:8894/__save-test/'+fixture.token+'/'+role});for(let i=0;i<70;i++){if(await evaluate('document.readyState==="complete" && !!window.Livewire && !window.pageWire'))break;await delay(200);}
            await evaluate(`window.pageWire=Livewire.all().find(c=>c.name.toLowerCase().includes('clinicalhistory')||c.name.includes('clinical-history')).$wire`);await delay(500);
            await evaluate(`[...document.querySelectorAll('button')].find(b=>b.getBoundingClientRect().height>0 && [...b.attributes].some(a=>a.value.includes('editClinical'))).click()`);await delay(700);
            const reopened=await evaluate(`Alpine.$data(document.querySelector('.clinical-workspace')).rows.map(r=>({type:r.type,teeth:Object.values(r.teeth||{}),quantity:r.quantity}))`);assert.equal(reopened.length,2);assert.deepEqual(reopened[1],{type:'implant_removal',teeth:['21'],quantity:1});
            // Forge a missing quantity only for the validation regression; never persist it.
            await evaluate(`var rows=JSON.parse(JSON.stringify(pageWire.get('mountedActions.0.data.procedures')));delete rows[1].quantity;pageWire.set('mountedActions.0.data.procedures',rows,false);`);
            await evaluate(`[...document.querySelectorAll('button')].find(b=>b.innerText.trim()==='Save'&&b.getBoundingClientRect().height>0).click()`);await delay(700);
            const visible=await evaluate('document.body.innerText');assert.ok(visible.includes('Implant removal')&&visible.includes('Quantity')&&visible.includes('Procedure 2'));assert.ok(await evaluate('!!document.querySelector(".fi-no-notification-body")'));
            await evaluate(`var rows=JSON.parse(JSON.stringify(pageWire.get('mountedActions.0.data.procedures')));rows[1].quantity=1;pageWire.set('mountedActions.0.data.procedures',rows,false);window.editor=Alpine.$data(document.querySelector('.clinical-workspace'));editor.draft.type='implant_removal';editor.procedureChanged();editor.toggleTooth('22');`);await delay(200);
            await evaluate(`[...document.querySelectorAll('button')].find(b=>b.innerText.trim()==='Save'&&b.getBoundingClientRect().height>0).click()`);await delay(600);
            assert.ok(await evaluate('document.body.innerText.includes(editor.config.labels.add_draft_first)'));
            after.unfinishedBlocked=true;
            await evaluate('editor.reset();pageWire.unmountAction()');await delay(300);
            after.persistedId=record.id;after.reopened=reopened;after.visibleValidation=true;
          }
          results.push({role,before,after,responses,requestsAfterSave:requests.length-count});
          await send('Page.captureScreenshot').then(r=>fs.writeFileSync(path.join(dir,role+'-save.png'),Buffer.from(r.data,'base64')));
        }
        fs.writeFileSync(path.join(dir,'browser-result.json'),JSON.stringify({results,exceptions},null,2));assert.deepEqual(exceptions,[]);console.log(JSON.stringify(results.map(r=>({role:r.role,before:r.before,modal:r.after.modal,requestsAfterSave:r.requestsAfterSave,persistedId:r.after.persistedId,reopened:r.after.reopened,visibleValidation:r.after.visibleValidation,unfinishedBlocked:r.after.unfinishedBlocked})),null,2));
    }finally{fs.writeFileSync(path.join(dir,'request-debug.json'),JSON.stringify({requests,exceptions},null,2));if(ws){ws.send(JSON.stringify({id:99999,method:'Browser.close'}));ws.close();}chrome.kill();}
})().catch(e=>{console.error(e);process.exitCode=1;});
