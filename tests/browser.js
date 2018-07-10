// Only loaded in the disposable copy created by the browser test.
(async()=>{
  const find=selector=>document.querySelector(selector);
  const wait=async test=>{
    for(let n=0;n<300;n++){
      if(test()) return;
      await new Promise(r=>setTimeout(r,40));
    }
    throw Error('Timed out: '+find('#message').textContent);
  };
  const done=async text=>wait(()=>find('#message').textContent.startsWith(text));
  const tab=name=>find('[data-view='+name+']').click();
  const click=selector=>{
    const button=find(selector);
    if(!button || button.disabled) throw Error('Control unavailable '+selector);
    button.focus();
    if(document.activeElement!==button) throw Error('Focus failed');
    button.click();
  };
  try{
    await done('8 stock');
    const fetchStock=window.fetch.bind(window);
    const label='<strong>synthetic</strong>';
    window.fetch=async (...args)=>{
      const rows=await (await fetchStock(...args)).json();
      rows.stock[0].title=label;
      return Response.json(rows);
    };
    click('#low');
    await done('2 stock');
    window.fetch=fetchStock;
    if(find('#stock td').firstChild.textContent!==label || find('#stock td strong')) throw Error('unsafe product label');
    if(document.querySelectorAll('#stock mark').length!==2) throw Error('low stock threshold');
    click('#low');
    await done('8 stock');
    find('#query').value='00003102';
    click('#lookup button');
    await done('2 stock');
    // Discard a real successful response after commit. The retry must reuse the entire body.
    const original=window.fetch.bind(window);
    const posts=[];
    window.fetch=async (url,options)=>{
      const response=await original(url,options);
      if(options?.method==='POST'){
        posts.push([options.body,response.status]);
        if(posts.length===1) throw new TypeError('Lost acknowledgement');
      }
      return response;
    };
    find('#stock tbody input').value='4';
    click('#stock tbody button');
    await done('Outcome unknown');
    if(!find('#stock tbody button').disabled) throw Error('unsafe pending state');
    click('#message button');
    await done('Reserved');
    window.fetch=original;
    if(posts.length!==2 || posts[0][0]!==posts[1][0] || posts[0][1]!==201 || posts[1][1]!==200)
      throw Error('retry mismatch');
    tab('reservations');
    await done('1 open');
    click('#reservations tbody button');
    await done('Released');
    find('#reservations input').value='2';
    click('#reservations tbody button:last-child');
    await done('Shipped');
    if(find('#reservations td:nth-child(5)').textContent!=='1') throw Error('remaining hold');
    tab('stock');
    await done('2 stock');
    click('#stock tbody button:last-child');
    await done('Transferred');
    tab('orders');
    await done('0 open');
    find('[name="FL-01"]').value='3';
    find('[name="CB-04"]').value='2';
    click('#purchase button');
    await done('Created order');
    click('#orders tbody tr:last-child button');
    await done('Received');
    tab('stock');
    await done('2 stock');
    if(find('#stock td:nth-child(5)').textContent!=='4') throw Error('wrong available');
    click('#lookup button[type=reset]');
    await done('8 stock');
    document.title='PASS inventory browser';
  }catch(e){document.title='FAIL '+e.message;}
})();
