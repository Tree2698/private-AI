(() => {
  'use strict';
  function mount({button,request,ensureChat,currentChat,isBusy,toast}) {
    const dialog=document.createElement('dialog');dialog.className='memory-dialog';dialog.setAttribute('aria-labelledby','memory-title');
    const head=document.createElement('div');head.className='memory-head';
    const title=document.createElement('h2');title.id='memory-title';title.textContent='会话记忆';
    const closeButton=makeButton('关闭','close');head.append(title,closeButton);
    const hint=document.createElement('p');hint.className='memory-hint';hint.textContent='只用于当前对话。可记录偏好、项目结论和待办；不要填写密码或密钥。';
    const area=document.createElement('textarea');area.maxLength=12000;area.rows=12;area.setAttribute('aria-label','当前会话的长期记忆');area.spellcheck=false;
    const status=document.createElement('p');status.className='memory-status';status.setAttribute('role','status');status.setAttribute('aria-live','polite');
    const actions=document.createElement('div');actions.className='memory-actions';
    const reload=makeButton('重新读取','reload'),clear=makeButton('清空内容','clear'),save=makeButton('保存','save');save.className='memory-save';actions.append(reload,clear,save);
    dialog.append(head,hint,area,status,actions);document.body.append(dialog);
    let serial=0,chatId=null,revision=null,original='',loading=false,saving=false;
    function makeButton(label,action){const b=document.createElement('button');b.type='button';b.textContent=label;b.dataset.action=action;return b;}
    function controls(){area.disabled=loading||saving||!revision;save.disabled=loading||saving||!revision;reload.disabled=loading||saving||!chatId;clear.disabled=loading||saving||!revision;closeButton.disabled=saving||(loading&&!chatId);}
    function valid(token){return dialog.open&&token===serial&&chatId===currentChat();}
    function showError(e){status.textContent=e.message||'读取失败，请重试。';status.dataset.error='true';}
    function close(){if(saving)return;serial++;dialog.close();chatId=null;revision=null;area.value='';original='';}
    function dismiss(){if(saving||(loading&&!chatId))return;if(area.value!==original&&!loading&&!confirm('放弃尚未保存的记忆修改？'))return;close();}
    async function read(token){
      loading=true;controls();status.textContent='正在读取…';delete status.dataset.error;
      try{const m=await request('memory.php?chat_id='+encodeURIComponent(chatId));if(!valid(token))return;area.value=m.content;original=m.content;revision=m.revision;status.textContent='已读取当前会话记忆';}
      catch(e){if(valid(token))showError(e);}
      finally{if(valid(token)){loading=false;controls();}}
    }
    async function open(){
      if(isBusy()||dialog.open)return;
      const token=++serial;chatId=null;revision=null;original='';area.value='';loading=true;saving=false;controls();status.textContent='正在读取…';delete status.dataset.error;dialog.showModal();
      try{const id=await ensureChat();if(!dialog.open||token!==serial)return;chatId=id;if(chatId!==currentChat()){close();return;}await read(token);}
      catch(e){if(dialog.open&&token===serial){loading=false;showError(e);controls();}}
    }
    button.addEventListener('click',()=>{open().catch(e=>toast(e.message));});
    closeButton.addEventListener('click',dismiss);
    dialog.addEventListener('cancel',e=>{e.preventDefault();dismiss();});
    dialog.addEventListener('close',()=>{serial++;});
    clear.addEventListener('click',()=>{area.value='';status.textContent='内容已清空，保存后生效';area.focus();});
    reload.addEventListener('click',()=>{if(area.value!==original&&!confirm('重新读取会丢弃尚未保存的修改，继续？'))return;read(serial);});
    save.addEventListener('click',async()=>{
      if(loading||saving||!revision)return;
      if(chatId!==currentChat()){status.textContent='当前对话已切换，请关闭后重新打开记忆。';save.disabled=true;return;}
      const token=serial,content=area.value,id=chatId,version=revision;saving=true;controls();status.textContent='正在保存…';delete status.dataset.error;
      try{const m=await request('memory.php',{method:'POST',data:{chat_id:id,content,revision:version}});if(!valid(token))return;original=m.content;area.value=m.content;revision=m.revision;status.textContent='已保存';}
      catch(e){if(valid(token))showError(e);}
      finally{if(dialog.open&&token===serial){saving=false;controls();}}
    });
    return {open,close};
  }
  window.ConversationMemory={mount};
})();
