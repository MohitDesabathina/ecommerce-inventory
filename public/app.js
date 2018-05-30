'use strict';
const $ = id => document.getElementById(id);
const tabs = [...document.querySelectorAll('nav button')];
const titles = {stock:'Warehouse stock', reservations:'Open reservations', orders:'Purchase orders'};
const verbs = {reservations:'Reserved',ship:'Shipped',release:'Released',transfer:'Transferred',order:'Created order',receive:'Received'};
let view = 'stock';
let serial = 0;
let page = 1;
let pending = false;
const key = 'stockroom.pending.v1';

function lock(value) {
  pending = value;
  for (const el of document.querySelectorAll('button,input,select')) {
    el.disabled = value || el.dataset.empty === 'yes';
  }
}
function numberField(maximum, label, initial = 1) {
  const input = document.createElement('input');
  Object.assign(input,{type:'number',required:true,min:initial,max:maximum,value:initial,step:1});
  input.setAttribute('aria-label',label);
  return input;
}
function action(form, text, name, disabled=false) {
  const button = document.createElement('button');
  button.textContent = text;
  button.dataset.empty = disabled ? 'yes' : 'no';
  button.disabled = disabled;
  button.setAttribute('aria-label',text+' '+name);
  form.append(button);
  return button;
}
function rowFor(item, locations) {
  const tr = document.querySelector('#'+view+' tbody').insertRow();
  const fields = {
    stock:[item.title,item.warehouse,item.on_hand,item.reserved,item.available],
    reservations:[item.request,item.sku,item.warehouse,item.quantity,item.remaining],
    orders:[item.order_id,item.sku,item.warehouse,item.ordered,item.received]
  };
  for (const v of fields[view]) tr.insertCell().textContent = v;
  const form = document.createElement('form');
  const name = item.sku+' at '+item.warehouse;
  const amount = numberField(item.remaining ?? item.available,'Units for '+name);
  form.append(amount);
  if (view === 'stock') {
    const meta = document.createElement('small');
    meta.textContent = item.sku+' · '+item.barcode;
    tr.firstChild.append(meta);
    if (item.low) {
      const tag = document.createElement('mark');
      tag.textContent = 'Low';
      tr.lastChild.append(tag);
    }
    if (item.low || item.inbound) {
      const forecast = document.createElement('small');
      forecast.textContent = item.inbound+' inbound · '+item.projected+' projected';
      tr.lastChild.append(forecast);
      if (item.low) {
        const hint = document.createElement('small');
        hint.textContent = item.shortfall ? 'Need '+item.shortfall+' to exceed '+item.reorder_at : 'Covered on arrival';
        hint.className = item.shortfall ? 'shortfall' : '';
        tr.lastChild.append(hint);
      }
    }
    const empty = !item.available;
    amount.disabled = empty;
    amount.dataset.empty = empty ? 'yes' : 'no';
    if (empty) amount.value = '';
    action(form, empty?'Unavailable':'Reserve',name,empty);
    const other = locations.find(location => location!==item.warehouse);
    const move = other && action(form,'Move to '+other,name,empty);
    if (move) move.className='reset';
    form.onsubmit = e => {
      e.preventDefault();
      const units={sku:item.sku,quantity:amount.valueAsNumber};
      if (move && e.submitter===move) send('transfer',{...units,from:item.warehouse,to:other});
      else send('reservations',{...units,warehouse:item.warehouse});
    };
  } else if (view === 'reservations') {
    const release = action(form,'Release',name);
    release.className='reset';
    const ship = action(form,'Ship',name);
    form.onsubmit = e => {
      e.preventDefault();
      send(e.submitter===ship?'ship':'release',{reservation:item.request,quantity:amount.valueAsNumber});
    };
  } else {
    action(form,'Receive',name);
    form.onsubmit = e => {
      e.preventDefault();
      send('receive',{order:item.order_id,lines:{[item.sku]:amount.valueAsNumber}});
    };
  }
  tr.insertCell().append(form);
}
function orderForm(stock) {
  const picker=$('purchase').elements.warehouse;
  const previous=picker.value;
  const locations=[...new Set(stock.map(item=>item.warehouse))];
  picker.replaceChildren(...locations.map(location=>new Option(location,location)));
  if (locations.includes(previous)) picker.value=previous;
  const drafts=new Map();
  function lines() {
    $('lines').replaceChildren();
    const positions=stock.filter(row=>row.warehouse===picker.value);
    const gaps=positions.filter(row=>row.shortfall>0);
    const suggest=$('suggest');
    suggest.hidden=!gaps.length;
    suggest.textContent='Fill shortages ('+gaps.length+')';
    suggest.onclick=()=>{
      let filled=0;
      for (const input of $('lines').querySelectorAll('input[data-gap]')) {
        if (input.valueAsNumber===0) {
          input.value=input.dataset.gap;
          input.oninput();
          filled++;
        }
      }
      $('message').textContent=filled
        ? filled+' line'+(filled===1?'':'s')+' filled. Review before creating the order.'
        : 'All suggested lines already have quantities. Your entries are unchanged.';
    };
    for (const item of positions) {
      const label=document.createElement('label');
      label.textContent=item.sku+' · '+item.title;
      const input=numberField(1000000,'Order '+item.title,0);
      input.name=item.sku;
      const draftKey=item.warehouse+'/'+item.sku;
      if (drafts.has(draftKey)) input.value=drafts.get(draftKey);
      input.oninput=()=>drafts.set(draftKey,input.value);
      if (item.shortfall) {
        input.dataset.gap=Math.min(item.shortfall,1000000);
        label.append(' · gap '+item.shortfall+' after '+item.inbound+' inbound');
      }
      label.append(input);
      $('lines').append(label);
    }
  }
  picker.onchange=()=>{
    lines();
    $('message').textContent='Review quantities for '+picker.value+'.';
  };
  lines();
  $('purchase').onsubmit=e=>{
    e.preventDefault();
    const entries=[...$('lines').querySelectorAll('input')].filter(el=>el.valueAsNumber>0);
    if (!entries.length) {
      $('message').textContent='Enter units for at least one SKU.';
      $('lines').querySelector('input')?.focus();
      return;
    }
    if (entries.length>100) {
      $('message').textContent='An order can have at most 100 lines. Reduce the selection.';
      return;
    }
    send('order',{warehouse:picker.value,lines:Object.fromEntries(entries.map(el=>[el.name,el.valueAsNumber]))});
  };
}
async function get(path) {
  const response=await fetch('/api/v1/'+path,{signal:AbortSignal.timeout(6000)});
  if (!response.ok) throw Error();
  return response.json();
}
async function refresh(notice='') {
  const ticket=++serial;
  const body=document.querySelector('#'+view+' tbody');
  body.replaceChildren();
  $('message').textContent=notice || 'Loading…';
  $('purchase').hidden=true;
  try {
    const params=new URLSearchParams({q:$('query').value.trim(),low:Number($('low').checked),page});
    const result=await get(view==='stock'?'stock?'+params:view);
    const stock=view==='orders'?(await get('stock')).stock:result.stock;
    if (ticket!==serial) return;
    if (view==='orders') {
      orderForm(stock);
      $('purchase').hidden=false;
    }
    const rows=result[view];
    if (view==='stock') {
      $('pages').hidden=page===1 && !result.more;
      $('current').textContent='Page '+page;
      $('prev').hidden=page===1;
      $('next').hidden=!result.more;
    }
    for (const item of rows) rowFor(item,item.destinations || []);
    const label={stock:'stock positions',reservations:'open reservations',orders:'open purchase lines'}[view];
    $('message').textContent=notice || (rows.length+' '+label);
  } catch {
    if (ticket!==serial) return;
    body.replaceChildren();
    $('message').textContent=notice+' Could not load this view. Select the tab to retry.';
  }
}
function retry(command) {
  lock(true);
  $('message').textContent='Outcome unknown. ';
  const button=document.createElement('button');
  button.textContent='Retry same request';
  button.onclick=()=>submit(command);
  $('message').append(button);
  button.focus();
}
function send(kind, fields) {
  if (pending) return;
  const command={kind,body:{request:crypto.randomUUID(),...fields}};
  try { sessionStorage.setItem(key,JSON.stringify(command)); }
  catch {
    $('message').textContent='Enable session storage to protect retries before saving.';
    return;
  }
  submit(command);
}
async function submit(command) {
  ++serial;
  lock(true);
  $('message').textContent='Saving…';
  const {kind,body}=command;
  try {
    const response=await fetch('/api/v1/'+kind,{
      method:'POST',headers:{'Content-Type':'application/json','X-Inventory':'reserve'},
      body:JSON.stringify(body),signal:AbortSignal.timeout(6000)
    });
    const result=await response.json();
    if (response.status>=500) throw Error();
    sessionStorage.removeItem(key);
    const notice=response.ok ? verbs[kind]+' · '+result.request+(result.closed?' · Order complete':'') : result.error;
    await refresh(notice);
    lock(false);
    $('message').focus();
  } catch { retry(command); }
}
for (const tab of tabs) tab.onclick=()=>{
  if (pending) return;
  view=tab.dataset.view;
  for (const button of tabs) {
    button.setAttribute('aria-pressed',String(button===tab));
    $(button.dataset.view).hidden=button!==tab;
  }
  document.querySelector('h1').textContent=titles[view];
  $('lookup').hidden=view!=='stock';
  refresh();
};
function goTo(n) {
  if (pending) return;
  page=n;
  refresh();
}
$('prev').onclick=()=>goTo(Math.max(1,page-1));
$('next').onclick=()=>goTo(page+1);
$('low').onchange=()=>goTo(1);
$('lookup').onsubmit=e=>{e.preventDefault(); goTo(1);};
$('lookup').onreset=()=>setTimeout(()=>goTo(1),0);
try {
  const saved=JSON.parse(sessionStorage.getItem(key));
  if (saved && Object.hasOwn(verbs,saved.kind)) retry(saved);
  else refresh();
} catch { refresh(); }
