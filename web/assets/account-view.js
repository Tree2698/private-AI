(() => {
  'use strict';
  function mount({button,request,onSettings=()=>{},onProfile=()=>{}}) {
    const byId=id=>document.getElementById(id);
    const dialog=byId('account-dialog'),close=byId('account-close');
    const apiForm=byId('api-settings-form'),base=byId('api-base-url'),key=byId('api-key');
    const clear=byId('clear-api-key'),apiSave=byId('api-save'),apiStatus=byId('api-settings-status');
    const profile=byId('profile-form'),username=byId('profile-username'),current=byId('current-password');
    const password=byId('new-password'),confirmation=byId('confirm-new-password'),profileSave=byId('profile-save'),profileStatus=byId('profile-status');
    let busy=false,serial=0,hasKey=false;
    const status=(node,text,error=false)=>{node.textContent=text;node.dataset.error=error?'true':'false';};
    function controls() {
      apiSave.disabled=busy;profileSave.disabled=busy;close.disabled=busy;
      clear.disabled=busy||!hasKey;key.disabled=busy||clear.checked;base.disabled=busy;
      username.disabled=busy;current.disabled=busy;password.disabled=busy;confirmation.disabled=busy;
    }
    function resetSecrets(){key.value='';current.value='';password.value='';confirmation.value='';}
    function setSettings(settings) {
      base.value=settings.api_base_url||'';hasKey=!!settings.has_api_key;
      key.value='';clear.checked=false;key.placeholder=hasKey?'已保存，留空表示不更改':'输入自己的 API Key';
      onSettings(settings);controls();
    }
    async function open() {
      if(dialog.open||busy)return;
      const token=++serial;resetSecrets();status(apiStatus,'正在读取…');status(profileStatus,'');
      if(typeof dialog.showModal==='function')dialog.showModal();else dialog.setAttribute('open','');
      busy=true;controls();
      try {
        const result=await request('account.php');
        if(token!==serial)return;
        username.value=result.user.username;setSettings(result.settings);status(apiStatus,'');
      } catch(error) { if(token===serial)status(apiStatus,error.message,true); }
      finally { if(token===serial){busy=false;controls();} }
    }
    function dismiss(){if(busy)return;serial++;resetSecrets();if(typeof dialog.close==='function')dialog.close();else dialog.removeAttribute('open');}
    button.addEventListener('click',open);close.addEventListener('click',dismiss);
    dialog.addEventListener('cancel',event=>{if(busy)event.preventDefault();else{serial++;resetSecrets();}});
    clear.addEventListener('change',()=>{if(clear.checked)key.value='';controls();});
    apiForm.addEventListener('submit',async event=>{
      event.preventDefault();if(busy)return;busy=true;controls();status(apiStatus,'正在保存…');
      try {
        const result=await request('account.php',{method:'POST',data:{action:'api',api_base_url:base.value.trim(),api_key:key.value,clear_api_key:clear.checked}});
        setSettings(result.settings);status(apiStatus,'已保存');
      } catch(error){status(apiStatus,error.message,true);}
      finally{busy=false;controls();}
    });
    profile.addEventListener('submit',async event=>{
      event.preventDefault();if(busy)return;
      if(password.value!==confirmation.value){status(profileStatus,'两次输入的新密码不一致。',true);return;}
      busy=true;controls();status(profileStatus,'正在保存…');
      try {
        await request('account.php',{method:'POST',data:{action:'profile',username:username.value.trim(),current_password:current.value,new_password:password.value}});
        resetSecrets();status(profileStatus,'已保存');onProfile();
      } catch(error){status(profileStatus,error.message,true);}
      finally{busy=false;controls();}
    });
    return {open};
  }
  window.AccountView={mount};
})();
