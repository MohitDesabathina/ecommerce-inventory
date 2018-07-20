import {writeFile} from 'node:fs/promises';
import {spawn} from 'node:child_process';
import {resolve} from 'node:path';
import {setTimeout as sleep} from 'node:timers/promises';
import assert from 'node:assert/strict';

const chrome=spawn('C:/Program Files/Google/Chrome/Application/chrome.exe',[
  '--headless','--disable-gpu','--no-first-run','--disable-background-networking','--disable-sync',
  '--remote-debugging-pipe','--user-data-dir='+resolve(process.argv[2]),'about:blank'
],{windowsHide:true,stdio:['ignore','ignore','ignore','pipe','pipe']});
let serial=0,buffer='';
const pending=new Map();
chrome.stdio[4].setEncoding('utf8');
chrome.stdio[4].on('data',chunk=>{
  buffer+=chunk;
  while(buffer.includes('\0')){
    const end=buffer.indexOf('\0');
    const packet=JSON.parse(buffer.slice(0,end));
    buffer=buffer.slice(end+1);
    const callback=pending.get(packet.id);
    if(callback)callback(packet);
  }
});
function send(method,params={},sessionId){
  return new Promise((resolve,reject)=>{
    const id=++serial;
    const timeout=setTimeout(()=>reject(Error('Timeout '+method)),8000);
    pending.set(id,packet=>{
      clearTimeout(timeout);
      pending.delete(id);
      if(packet.error)reject(Error(packet.error.message)); else resolve(packet.result);
    });
    chrome.stdio[3].write(JSON.stringify({id,method,params,sessionId})+'\0');
  });
}
try{
  const {targetId}=await send('Target.createTarget',{url:'about:blank'});
  const {sessionId}=await send('Target.attachToTarget',{targetId,flatten:true});
  const page=(method,params)=>send(method,params,sessionId);
  async function read(expression){
    const response=await page('Runtime.evaluate',{expression,returnByValue:true});
    return response.result.value;
  }
  async function waitFor(expression){
    for(let i=0;i<100;i++){
      if(await read(expression))return;
      await sleep(50);
    }
    throw Error('Timeout '+expression);
  }
  async function key(key,code){
    for(const type of ['keyDown','keyUp']){
      await page('Input.dispatchKeyEvent',{type,key,code:key,windowsVirtualKeyCode:code,
        ...(type==='keyDown'&&key==='Enter'?{text:'\r'}:{})});
    }
  }
  async function tab(selector){
    for(let n=0;n<16;n++){
      await key('Tab',9);
      if(await read('document.activeElement.matches('+JSON.stringify(selector)+')')){
        assert.ok(await read('parseFloat(getComputedStyle(document.activeElement).outlineWidth)>=2'),selector);
        return;
      }
    }
    throw Error('Unreachable '+selector);
  }
  await page('Page.navigate',{url:'http://127.0.0.1:8731/'});
  await waitFor("document.querySelector('#message')?.textContent.startsWith('8 stock')");
  await tab('[data-view=stock]');
  await tab('[data-view=reservations]');
  await tab('[data-view=orders]');
  await tab('#query');
  await page('Input.insertText',{text:'00003102'});
  await key('Enter',13);
  await waitFor("document.querySelector('#message').textContent.startsWith('2 stock')");
  await tab('#stock tbody input');
  await tab('#stock tbody button');
  if(process.argv[3]==='save'){
    await key('Enter',13);
    await waitFor("document.querySelector('#message').textContent.startsWith('Reserved')");
    assert.equal(await read('document.activeElement.id'),'message');
  }
  assert.equal(await read("document.querySelector('#stock td:nth-child(5)').firstChild.textContent"),'6');
  await read("document.querySelector('[data-view=orders]').click()");
  await waitFor("!document.querySelector('#purchase').hidden");
  if(process.argv[3]==='save'){
    await read("document.querySelector('#suggest').focus()");
    await key('Enter',13);
    assert.equal(await read("document.querySelector('[name=PK-09]').value"),'1');
    await read("document.querySelector('[name=PK-09]').value='2';document.querySelector('#suggest').click()");
    assert.equal(await read("document.querySelector('[name=PK-09]').value"),'2');
    await read("document.querySelector('[name=PK-09]').dispatchEvent(new Event('input'))");
    await read("document.querySelector('select').value='WEST';document.querySelector('select').onchange()");
    assert.equal(await read("document.querySelector('[name=PK-09]').value"),'0');
    await read("document.querySelector('select').value='EAST';document.querySelector('select').onchange()");
    assert.equal(await read("document.querySelector('[name=PK-09]').value"),'2');
    if(process.env.STOCKROOM_CAPTURE){
      for(const [name,width,theme] of [['light',1240,'light'],['mobile',390,'dark']]){
        await page('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:false});
        await page('Emulation.setEmulatedMedia',{features:[{name:'prefers-color-scheme',value:theme}]});
        assert.ok(await read("document.documentElement.scrollWidth<=innerWidth"));
        const {data}=await page('Page.captureScreenshot',{format:'png'});
        await writeFile(resolve(process.env.STOCKROOM_CAPTURE,name+'.png'),Buffer.from(data,'base64'));
      }
    }
    await read("document.querySelector('#purchase').requestSubmit()");
    await waitFor("document.querySelector('#message').textContent.startsWith('Created order')");
  }
  assert.ok(await read("document.querySelector('#suggest').hidden"));
  assert.equal(await read("document.querySelector('#orders tbody tr td:nth-child(4)').textContent"),'2');
  console.log('PASS shortage, manual override, inbound coverage '+process.argv[3]);
  console.log('PASS keyboard focus, barcode, '+process.argv[3]+', EAST available 6');
}finally{
  try{await send('Browser.close');}finally{if(chrome.exitCode===null)chrome.kill();}
}
