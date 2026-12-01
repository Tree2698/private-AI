const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const {JSDOM,VirtualConsole}=require('../vendor-js/node_modules/jsdom');
const assets=path.resolve(__dirname,'../../web/assets');
const tick=()=>new Promise(resolve=>setTimeout(resolve,0));
const markup='<button id="account-button">设置</button><dialog id="account-dialog"><button id="account-close"></button><form id="api-settings-form"><input id="api-base-url"><input id="api-key"><input id="clear-api-key" type="checkbox"><button id="api-save"></button><p id="api-settings-status"></p></form><form id="profile-form"><input id="profile-username"><input id="current-password"><input id="new-password"><input id="confirm-new-password"><button id="profile-save"></button><p id="profile-status"></p></form></dialog>';

async function settingsView(){
  const dom=new JSDOM(markup,{runScripts:'outside-only',url:'http://127.0.0.1/chat/'});
  const w=dom.window;w.HTMLDialogElement.prototype.showModal=function(){this.open=true;};w.HTMLDialogElement.prototype.close=function(){this.open=false;};
  w.eval(fs.readFileSync(path.join(assets,'account-view.js'),'utf8'));
  const calls=[],updated=[];let reloaded=false;
  const request=async(endpoint,options={})=>{
    calls.push({endpoint,...options});
    if(options.data?.action==='api')return {ok:true,settings:{api_base_url:options.data.api_base_url,has_api_key:!options.data.clear_api_key}};
    if(options.data?.action==='profile')return {ok:true,user:{username:options.data.username}};
    return {ok:true,user:{id:'a'.repeat(32),username:'Tree'},settings:{api_base_url:'https://relay.example.com/v1',has_api_key:true}};
  };
  w.AccountView.mount({button:w.document.getElementById('account-button'),request,onSettings:s=>updated.push(s),onProfile:()=>{reloaded=true;}});
  w.document.getElementById('account-button').click();await tick();
  assert.equal(w.document.getElementById('api-base-url').value,'https://relay.example.com/v1');
  assert.equal(w.document.getElementById('api-key').value,'','Existing secret is never returned to the input');
  assert.ok(w.document.getElementById('api-key').placeholder.includes('已保存'));
  w.document.getElementById('api-base-url').value='https://new.example.com/v1';
  w.document.getElementById('api-key').value='fixture-new-key';
  w.document.getElementById('api-settings-form').dispatchEvent(new w.Event('submit',{bubbles:true,cancelable:true}));await tick();
  assert.deepEqual({...calls.find(c=>c.data?.action==='api').data},{action:'api',api_base_url:'https://new.example.com/v1',api_key:'fixture-new-key',clear_api_key:false});
  assert.equal(w.document.getElementById('api-key').value,'','New key is cleared after saving');
  assert.equal(updated[0].has_api_key,true);
  w.document.getElementById('clear-api-key').checked=true;
  w.document.getElementById('api-settings-form').dispatchEvent(new w.Event('submit',{bubbles:true,cancelable:true}));await tick();
  assert.equal(calls.filter(c=>c.data?.action==='api').at(-1).data.clear_api_key,true,'Explicit clear is supported');
  w.document.getElementById('profile-username').value='NewName';
  w.document.getElementById('current-password').value='fixture-current-password';
  w.document.getElementById('new-password').value='fixture-new-password';
  w.document.getElementById('confirm-new-password').value='mismatch';
  w.document.getElementById('profile-form').dispatchEvent(new w.Event('submit',{bubbles:true,cancelable:true}));await tick();
  assert.ok(!calls.some(c=>c.data?.action==='profile'),'Mismatched confirmation never sends a request');
  w.document.getElementById('confirm-new-password').value='fixture-new-password';
  w.document.getElementById('profile-form').dispatchEvent(new w.Event('submit',{bubbles:true,cancelable:true}));await tick();
  assert.equal(calls.find(c=>c.data?.action==='profile').data.username,'NewName');
  assert.equal(reloaded,true,'Successful account change reloads the session');
  w.close();
}

async function registrationView(){
  const boot={csrf:'test-token',user:null};
  const html='<body data-page="login"><script id="app-config" type="application/json">'+JSON.stringify(boot)+'</script><button id="login-tab"></button><button id="register-tab"></button><form id="login-form"><input id="username"><input id="password"><div id="register-confirm-wrap" hidden><input id="confirm-password"></div><button id="login-button"></button><p id="login-error"></p></form></body>';
  const dom=new JSDOM(html,{runScripts:'outside-only',url:'http://127.0.0.1/chat/',virtualConsole:new VirtualConsole()});
  const w=dom.window,calls=[];
  w.fetch=async(url,options)=>{calls.push(JSON.parse(options.body));return Response.json({ok:true});};
  w.eval(fs.readFileSync(path.join(assets,'app.js'),'utf8'));
  w.document.getElementById('register-tab').click();
  assert.equal(w.document.getElementById('register-confirm-wrap').hidden,false);
  w.document.getElementById('username').value='Alice';
  w.document.getElementById('password').value='fixture-alice-password';
  w.document.getElementById('confirm-password').value='wrong';
  w.document.getElementById('login-form').dispatchEvent(new w.Event('submit',{bubbles:true,cancelable:true}));await tick();
  assert.equal(calls.length,0,'Mismatched registration passwords never go to the server');
  w.document.getElementById('confirm-password').value='fixture-alice-password';
  w.document.getElementById('login-form').dispatchEvent(new w.Event('submit',{bubbles:true,cancelable:true}));await tick();
  assert.equal(calls[0].action,'register');assert.equal(calls[0].username,'Alice');
  w.close();
}

(async()=>{await settingsView();await registrationView();console.log('PASS account settings, key secrecy, username/password changes and registration UI');})().catch(error=>{console.error(error);process.exitCode=1;});
