const vm=require('node:vm');const fs=require('node:fs');const assert=require('node:assert/strict');
const events={};let notification,opened;
const self={addEventListener:(name,fn)=>events[name]=fn,registration:{scope:'https://example.test/Gestionale25/',showNotification:(title,options)=>{notification={title,options};return Promise.resolve()}}};
vm.runInNewContext(fs.readFileSync(require('node:path').join(__dirname,'../service-worker.js'),'utf8'),{self,URL,clients:{matchAll:async()=>[],openWindow:async url=>{opened=url;}}});
(async()=>{
 let pending;events.push({data:{json:()=>({title:'fake',body:'2 nuovi avvisi'})},waitUntil:p=>pending=p});await pending;
 assert.equal(notification.title,'Gestione Famiglia');assert.equal(notification.options.body,'2 nuovi avvisi');
 events.notificationclick({notification:{close(){}},waitUntil:p=>pending=p});await pending;
 assert.equal(opened,'https://example.test/Gestionale25/organizzazione_bambini.php?avvisi=1');
 console.log('PASS: notifica service worker e link autenticato');
})().catch(e=>{console.error(e);process.exit(1)});
