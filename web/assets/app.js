'use strict';

// Public access uses HTTPS; local development can continue on loopback HTTP.
if (location.protocol !== 'https:' && !['localhost','127.0.0.1','[::1]'].includes(location.hostname)) {
  location.replace('https://' + location.host + location.pathname + location.search + location.hash);
}

const boot = JSON.parse(document.getElementById('app-config').textContent);
const page = document.body.dataset.page;
const csrf = boot.csrf;

async function request(endpoint, {method='GET', data, formData}={}) {
  const options = {method, headers: {'X-CSRF-Token': csrf}, credentials:'same-origin'};
  if(boot.user?.id)options.headers['X-Account-Id']=boot.user.id;
  if (formData) options.body = formData;
  else if (data !== undefined) {
    options.headers['Content-Type'] = 'application/json';
    options.body = JSON.stringify(data);
  }
  const retryable = (method === 'GET' && /^(?:chats|messages|stream)\.php(?:\?|$)/.test(endpoint))
    || endpoint === 'stream.php?background=1';
  for (let attempt = 0; ; attempt++) {
    const controller = retryable ? new AbortController() : null;
    const timeout = controller && setTimeout(() => controller.abort(), 8000);
    let response, json;
    try {
      response = await fetch('api/' + endpoint, controller ? {...options, signal:controller.signal} : options);
      json = await response.json();
    } catch {
      // A broken connection or a proxy error page can leave no JSON body.
    } finally {
      if (timeout) clearTimeout(timeout);
    }
    const transient = !response || [408, 502, 503, 504].includes(response.status) || (response.ok && !json);
    if (retryable && transient && attempt < 2) {
      await new Promise(resolve => setTimeout(resolve, 250 * (attempt + 1)));
      continue;
    }
    if (transient) throw new Error(json?.error || '连接暂时中断，请重试。');
    if (!response.ok || json?.ok === false) {
      const error = new Error(json?.error || `HTTP ${response.status} 请求失败`);
      error.status = response.status;
      throw error;
    }
    return json;
  }
}

function uploadRequest(form, onProgress) {
  return new Promise((resolve,reject)=>{
    const xhr=new XMLHttpRequest();
    xhr.open('POST','api/upload.php');xhr.timeout=300000;
    xhr.setRequestHeader('X-CSRF-Token',csrf);
    if(boot.user?.id)xhr.setRequestHeader('X-Account-Id',boot.user.id);
    xhr.upload.onprogress=event=>onProgress(event.lengthComputable?Math.min(100,Math.round(event.loaded/event.total*100)):null,false);
    xhr.upload.onload=()=>onProgress(100,true);
    xhr.onload=()=>{
      let result;try{result=JSON.parse(xhr.responseText);}catch{reject(new Error('上传响应无效，请稍后重试。'));return;}
      if(xhr.status<200||xhr.status>=300||result.ok===false){reject(new Error(result.error||`HTTP ${xhr.status} 上传失败`));return;}
      resolve(result);
    };
    xhr.onerror=()=>reject(new Error('上传连接中断，请检查网络后重试。'));
    xhr.ontimeout=()=>reject(new Error('上传或文件处理超时，请稍后重试。'));
    xhr.onabort=()=>reject(new Error('上传已取消。'));
    xhr.send(form);
  });
}

async function uploadFile(file,chatId,onProgress) {
  const chunkBytes=2*1024*1024;
  if(file.size<=chunkBytes){
    const form=new FormData();form.append('chat_id',chatId);form.append('file',file);
    return uploadRequest(form,onProgress);
  }
  const transfer=await request('upload.php',{method:'POST',data:{action:'upload_start',chat_id:chatId,filename:file.name,size_bytes:file.size}});
  if(!/^[a-f0-9]{32}$/.test(transfer.transfer_id||'')||transfer.chunk_size!==chunkBytes)throw new Error('上传任务响应无效。');
  try{
    for(let offset=0;offset<file.size;offset+=chunkBytes){
      const part=file.slice(offset,Math.min(offset+chunkBytes,file.size));
      const form=new FormData();form.append('action','upload_chunk');form.append('transfer_id',transfer.transfer_id);form.append('offset',String(offset));form.append('file',part,'chunk.bin');
      const received=await uploadRequest(form,percent=>onProgress(Math.floor((offset+part.size*(percent===null?0:percent)/100)/file.size*100),false));
      if(received.received_bytes!==offset+part.size)throw new Error('上传分段校验失败，请重新上传。');
    }
    onProgress(100,true);
    return await request('upload.php',{method:'POST',data:{action:'upload_finish',transfer_id:transfer.transfer_id}});
  }catch(error){
    try{await request('upload.php',{method:'POST',data:{action:'upload_abort',transfer_id:transfer.transfer_id}});}catch{}
    throw error;
  }
}

if (page === 'login') {
  let authMode='login';
  const loginTab=document.getElementById('login-tab'),registerTab=document.getElementById('register-tab');
  const password=document.getElementById('password'),confirmPassword=document.getElementById('confirm-password');
  function setAuthMode(mode) {
    authMode=mode;
    loginTab.setAttribute('aria-selected',String(mode==='login'));registerTab.setAttribute('aria-selected',String(mode==='register'));
    document.getElementById('register-confirm-wrap').hidden=mode!=='register';
    confirmPassword.required=mode==='register';confirmPassword.value='';
    password.autocomplete=mode==='register'?'new-password':'current-password';
    document.getElementById('login-button').textContent=mode==='register'?'注册并登录':'登录';
    document.getElementById('login-error').textContent='';
  }
  loginTab.addEventListener('click',()=>setAuthMode('login'));
  registerTab.addEventListener('click',()=>setAuthMode('register'));
  document.getElementById('login-form').addEventListener('submit', async e => {
    e.preventDefault();
    const button = document.getElementById('login-button');
    const error = document.getElementById('login-error');
    button.disabled = true;
    error.textContent = '';
    if(authMode==='register' && (Array.from(password.value).length<12 || password.value!==confirmPassword.value)) {
      error.textContent=Array.from(password.value).length<12?'新密码至少需要 12 个字符。':'两次输入的密码不一致。';
      button.disabled=false;return;
    }
    try {
      await request('auth.php', {method:'POST', data:{action:authMode,username:document.getElementById('username').value.trim(),password:password.value}});
      location.reload();
    } catch (err) { error.textContent = err.message; button.disabled = false; }
  });
}

if (page === 'chat') initializeChat();

function initializeChat() {
  const el = {
    list:document.getElementById('chat-list'), messages:document.getElementById('conversation-inner'),
    conversation:document.getElementById('conversation'), title:document.getElementById('current-title'),
    model:document.getElementById('model-select'), prompt:document.getElementById('prompt'),
    reasoning:document.getElementById('reasoning-select'),
    files:document.getElementById('pending-files'), fileInput:document.getElementById('file-input'),
    attach:document.getElementById('attach'), send:document.getElementById('send'),
    hint:document.getElementById('status-note'), drop:document.getElementById('drop-zone'),
    sidebar:document.getElementById('sidebar'), shade:document.getElementById('mobile-shade'),
    toast:document.getElementById('toast'), memory:document.getElementById('memory-button'),account:document.getElementById('account-button'),
    layout:document.getElementById('app')||document.body, search:document.getElementById('chat-search'),
  };
  const jobs = new Map();
  const drafts = new Map();
  const activeJob = job => job?.status === 'queued' || job?.status === 'running';
  const pause = ms => new Promise(resolve => setTimeout(resolve, ms));
  const maxParallelChats = 2;
  let creatingChat = null;
  let submitting = false;
  const state = {
    chats:[], chatId:null, messages:[], pending:[], uploading:false, apiConfigured:boot.api_configured!==false,
    get busy() {return submitting || jobs.has(this.chatId);},
    get streaming() {return !!jobs.get(this.chatId)?.streaming;},
    get stopping() {return !!jobs.get(this.chatId)?.stopping;},
    get temporaryMessage() {return jobs.get(this.chatId)?.message;},
    get queued() {return jobs.get(this.chatId)?.status === 'queued';},
    get toolLabel() {return jobs.get(this.chatId)?.toolLabel || '';},
  };
  let streamView=null,streamNode=null,toolView=null,artifactNode=null,generationNode=null,followOutput=true,scrollFrame=null;
  const preferenceSuffix=boot.user?.id?'-'+boot.user.id:'';
  const activeChatKey = boot.user?.id ? 'private-ai-active-chat:' + location.pathname + ':' + boot.user.id : null;
  let selection = 0;
  let openingChat = false;
  function rememberChat(chatId) {
    if (!activeChatKey) return;
    try {
      if (chatId) sessionStorage.setItem(activeChatKey, chatId);
      else sessionStorage.removeItem(activeChatKey);
    } catch { /* Sessions remain usable when browser storage is disabled. */ }
  }
  const modelKey = 'private-ai-model-v2'+preferenceSuffix;
  function setModels(models) {
    const preferred = localStorage.getItem(modelKey) || el.model.value;
    const options = models.map(model => {
      const option = document.createElement('option');
      option.value = option.textContent = model;
      return option;
    });
    el.model.replaceChildren(...options);
    el.model.value = [preferred, boot.default_model, models[0]].find(model=>models.includes(model)) || '';
  }
  setModels(boot.models);
  el.model.addEventListener('change', () => localStorage.setItem(modelKey, el.model.value));
  let modelLoad = 0;
  async function loadModels() {
    const token = ++modelLoad;
    if (!state.apiConfigured) {setModels(boot.models);return;}
    try {
      const result = await request('account.php?models=1');
      if (token !== modelLoad) return;
      if (Array.isArray(result.models) && result.models.length && result.models.every(model=>typeof model==='string')) {
        setModels(result.models);
        el.model.title = result.source==='relay' ? '当前 API 线路的模型' : result.source==='cache' ? '当前线路上次获取的模型' : '服务器预设模型';
      }
    } catch {
      if (token === modelLoad) {setModels(boot.models);el.model.title='暂时无法获取线路模型，已显示服务器预设模型';}
    }
  }
  if (el.reasoning) {
    const labels = {none:'关闭',minimal:'极低',low:'低',medium:'中',high:'高',xhigh:'极高'};
    const efforts = boot.reasoning_efforts || [];
    const savedEffort = localStorage.getItem('private-ai-reasoning-effort'+preferenceSuffix);
    for (const effort of efforts) {
      const option = document.createElement('option');
      option.value = effort;
      option.textContent = '思考：' + (labels[effort] || effort);
      el.reasoning.append(option);
    }
    el.reasoning.value = efforts.includes(savedEffort) ? savedEffort : boot.default_reasoning_effort;
    el.reasoning.addEventListener('change', () => localStorage.setItem('private-ai-reasoning-effort'+preferenceSuffix, el.reasoning.value));
  }

  let toastTimer;
  function toast(message) {
    el.toast.textContent = message;
    el.toast.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => el.toast.classList.remove('show'), 4300);
  }
  const accountView=el.account&&window.AccountView ? window.AccountView.mount({
    button:el.account,request,onSettings:settings=>{state.apiConfigured=!!settings.api_base_url&&!!settings.has_api_key;setModels(boot.models);loadModels();},
    onProfile:()=>location.reload(),
  }) : null;
  async function refreshFileHistory(file=null){
    if (file) {
      state.pending=state.pending.filter(f=>f.id!==file.id);
      for (const draft of drafts.values()) draft.files=draft.files.filter(f=>f.id!==file.id);
    }
    if (state.chatId && !state.busy) {
      const chatId = state.chatId;
      const target = selection;
      const result = await request('messages.php?chat_id='+encodeURIComponent(chatId));
      if (target===selection && chatId===state.chatId && !state.busy) {state.messages=result.messages;renderMessages();}
    }
    renderPending();
  }
  if (boot.user?.id) loadModels();
  const storageButton=document.getElementById('storage-button');
  if(storageButton&&window.StorageView)window.StorageView.mount({button:storageButton,request,onChange:refreshFileHistory,isBusy:()=>state.uploading,currentChat:()=>state.chatId,toast});
  function setBusy() {
    el.send.disabled = state.uploading || (state.busy && (!state.streaming || state.stopping));
    el.attach.disabled = state.busy || state.uploading;
    if(el.memory)el.memory.disabled=state.busy||state.uploading;
    el.send.textContent = state.streaming ? '■' : '↑';
    el.send.classList.toggle('stop-mode', state.streaming);
    el.send.title = state.streaming ? (state.stopping ? '正在停止' : '停止生成') : '发送消息';
    el.send.setAttribute('aria-label', el.send.title);
    el.hint.textContent = state.uploading ? '正在读取并上传文件…'
      : state.stopping ? '正在通知服务器停止生成…'
      : state.queued ? '等待后台处理…'
      : state.streaming ? (state.toolLabel || '正在生成…')
      : state.busy ? '正在连接模型…'
      : '';
    updateGenerationStatus();
  }
  function updateGenerationStatus() {
    if(!generationNode)return;
    const label=state.stopping ? '正在停止…'
      : state.queued ? '等待后台处理…'
      : state.toolLabel || (state.temporaryMessage?.answer ? '正在生成…'
      : state.streaming ? '正在思考…' : '正在连接模型…');
    const text=generationNode.querySelector('.generation-label');
    if(text.textContent!==label)text.textContent=label;
  }
  function finishGeneration() {
    generationNode?.remove();generationNode=null;
    streamNode?.closest('.message')?.removeAttribute('aria-busy');
    streamNode?.classList.remove('stream-answer');
  }
  function scrollBottom() { el.conversation.scrollTop = el.conversation.scrollHeight; }
  function scheduleScroll(){if(!followOutput||scrollFrame!==null)return;scrollFrame=requestAnimationFrame(()=>{scrollFrame=null;if(followOutput)scrollBottom();});}
  el.conversation.addEventListener('scroll',()=>{followOutput=el.conversation.scrollHeight-el.conversation.scrollTop-el.conversation.clientHeight<100;},{passive:true});
  const menuButton=document.getElementById('menu-button');
  function syncSidebarButton() {
    const open=window.innerWidth<=820 ? el.sidebar.classList.contains('open') : !el.layout.classList.contains('sidebar-collapsed');
    menuButton.setAttribute('aria-expanded',String(open));
    el.sidebar.setAttribute('aria-hidden',String(!open));
    el.sidebar.inert=!open;
  }
  function closeMenu() {el.sidebar.classList.remove('open');el.shade.classList.remove('show');syncSidebarButton();}
  function toggleSidebar() {
    if(window.innerWidth<=820) {el.sidebar.classList.toggle('open');el.shade.classList.toggle('show');}
    else {el.layout.classList.toggle('sidebar-collapsed');}
    syncSidebarButton();
  }
  menuButton.onclick=toggleSidebar;
  document.getElementById('sidebar-collapse')?.addEventListener('click',()=>{toggleSidebar();menuButton.focus({preventScroll:true});});
  el.shade.onclick = closeMenu;
  window.addEventListener('resize',closeMenu);
  syncSidebarButton();

  async function refreshChats() {
    const result = await request('chats.php');
    if (!Array.isArray(result.chats)) throw new Error('历史对话加载失败，请重试。');
    state.chats = result.chats;
    for (const {id, job} of state.chats) {
      if (activeJob(job) && !jobs.has(id)) restoreJob(job);
    }
    renderChats();
  }
  function renderChats() {
    const scrollTop = el.list.scrollTop;
    el.list.replaceChildren();
    const query=(el.search?.value||'').trim().toLocaleLowerCase();
    for (const chat of state.chats) {
      if(query&&!String(chat.title||'').toLocaleLowerCase().includes(query))continue;
      const wrapper = document.createElement('div'); wrapper.className = 'chat-entry' + (chat.id === state.chatId ? ' active' : '');
      const link = document.createElement('button'); link.className = 'chat-switch'; link.textContent = chat.title; link.title = chat.title;
      link.onclick = () => selectChat(chat.id);
      if (jobs.has(chat.id)) {
        const spinner = document.createElement('span');
        spinner.className = 'chat-running';
        spinner.setAttribute('aria-hidden','true');
        link.prepend(spinner);
        const label = jobs.get(chat.id).status === 'queued' ? '等待后台处理' : '正在生成';
        link.setAttribute('aria-label',chat.title+'，'+label);
        link.title = chat.title+' · '+label;
      } else if (jobNotice(chat.job)) {
        link.title = chat.title+' · '+jobNotice(chat.job);
        link.setAttribute('aria-label',link.title);
      }
      const del = document.createElement('button'); del.className = 'delete-chat'; del.textContent = '×'; del.title = '删除此对话';del.setAttribute('aria-label','删除对话');
      del.disabled = jobs.has(chat.id);
      del.onclick = async () => {
        if (jobs.has(chat.id) || submitting || creatingChat || state.uploading || !confirm('确定永久删除这个对话、记忆、附件及工作区吗？')) return;
        try {
          await request('chats.php', {method:'POST', data:{action:'delete',chat_id:chat.id}});
          if (state.chatId === chat.id) {++selection;openingChat=false;showChat(null);}
          drafts.delete(chat.id);
          await refreshChats();
        } catch (e) {toast(e.message);}
      };
      wrapper.append(link,del);el.list.append(wrapper);
    }
    el.list.scrollTop = scrollTop;
  }
  el.search?.addEventListener('input',renderChats);
  function showChat(chatId) {
    drafts.set(state.chatId,{text:el.prompt.value, files:state.pending});
    state.chatId = chatId;
    const draft = drafts.get(chatId);
    el.prompt.value = draft?.text || '';
    state.pending = draft?.files || [];
    state.messages = jobs.get(chatId)?.history || [];
    followOutput = true;
    rememberChat(chatId);
    el.title.textContent = state.chats.find(chat=>chat.id===chatId)?.title || '新对话';
    renderChats();renderPending();renderMessages();setBusy();closeMenu();
  }
  async function selectChat(chatId) {
    if (submitting || creatingChat || state.uploading) return;
    if (state.chatId===chatId && jobs.has(chatId)) {closeMenu();return;}
    const target = ++selection;
    const running = jobs.has(chatId);
    openingChat = !running;
    showChat(chatId);
    if (running) return;
    try {
      const response = await request('messages.php?chat_id=' + encodeURIComponent(chatId));
      if (target !== selection || jobs.has(chatId)) return;
      if (!Array.isArray(response.messages)) throw new Error('聊天记录加载失败，请重试。');
      state.messages = response.messages;
      renderMessages();
    } catch (error) {
      if (target === selection) showReadRetry(el.messages, error.message, () => selectChat(chatId));
    } finally {
      if (target === selection) openingChat = false;
    }
  }
  function showReadRetry(container, message, retry) {
    const status = document.createElement('div');
    status.className = 'history-retry';
    status.setAttribute('role', 'status');
    const label = document.createElement('span');
    label.textContent = message;
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'quiet-button';
    button.textContent = '重试';
    button.onclick = () => { button.disabled = true; retry(); };
    status.append(label, button);
    container.replaceChildren(status);
  }
  function newChat() {
    if (submitting || creatingChat || state.uploading) return;
    ++selection;
    openingChat = false;
    showChat(null);
    el.prompt.focus({preventScroll:true});
  }
  document.getElementById('new-chat').onclick = newChat;
  document.getElementById('logout').onclick = async () => {
    try {await request('auth.php',{method:'POST',data:{action:'logout'}});location.reload();}
    catch(e) {toast(e.message);}
  };
  async function ensureChat() {
    if (state.chatId) return state.chatId;
    if (!creatingChat) {
      creatingChat = request('chats.php', {method:'POST',data:{action:'create'}}).then(response=>{
        state.chatId = response.chat.id;
        drafts.delete(null);
        rememberChat(state.chatId);
        state.chats.unshift(response.chat);
        renderChats();
        return state.chatId;
      }).finally(()=>{creatingChat = null;});
    }
    return creatingChat;
  }
  if(el.memory&&window.ConversationMemory)window.ConversationMemory.mount({button:el.memory,request,ensureChat,currentChat:()=>state.chatId,isBusy:()=>state.busy||state.uploading,toast});
  function renderPending() {
    el.files.replaceChildren();
    for (const file of state.pending) {
      const item = document.createElement('div');item.className='pending-item';
      const label=document.createElement('span');
      const imageNote=file.input_mode==='docx_vision' && Number.isInteger(file.visual_count) ? ' · '+file.visual_count+' 张图片' : '';
      label.textContent=(file.is_image?'▧ ':'▤ ')+file.filename+imageNote;label.title=file.filename+imageNote;
      const documentPreview=window.DocumentView?.button(file,'upload');
      const del=document.createElement('button');del.type='button';del.textContent='×';del.title='移除附件';
      del.setAttribute('aria-label','移除 '+file.filename);
      del.onclick=async()=>{
        state.pending=state.pending.filter(f=>f.id!==file.id);renderPending();
        try {await request('upload.php',{method:'POST',data:{action:'discard',file_id:file.id}});} catch(e){toast(e.message);}
      };
      if(file.is_image && /^[a-f0-9]{32}$/.test(file.id||'')) {
        const thumbnail=document.createElement('img');thumbnail.className='pending-thumbnail';
        thumbnail.src='api/file.php?id='+encodeURIComponent(file.id);thumbnail.alt='';item.append(thumbnail);
      }
      item.append(label);if(documentPreview)item.append(documentPreview);item.append(del);el.files.append(item);
    }
  }
  async function uploadFiles(files) {
    if (state.busy || state.uploading || !files.length) return;
    if (openingChat) {toast('聊天记录正在加载，请稍后再上传。');return;}
    if (files.length+state.pending.length > boot.max_attachments) {
      toast(`单条消息最多 ${boot.max_attachments} 个附件`);return;
    }
    state.uploading=true;setBusy();
    try {
      const chatId=await ensureChat();
      for (const file of files) {
        if (file.size > boot.max_file_mb*1024*1024) {toast(`${file.name} 超过 ${boot.max_file_mb}MB 限制`);continue;}
        const item=document.createElement('div');item.className='pending-item uploading-item';
        const name=document.createElement('span');name.textContent=file.name;name.title=file.name;
        const progress=document.createElement('progress');progress.max=100;progress.value=0;progress.setAttribute('aria-label',file.name+' 上传进度');
        const status=document.createElement('small');status.textContent='0%';status.setAttribute('role','status');
        item.append(name,progress,status);el.files.append(item);
        try {
          const result=await uploadFile(file,chatId,(percent,processing)=>{
            if(percent===null)progress.removeAttribute('value');else progress.value=percent;
            status.textContent=processing?'正在解析…':(percent===null?'上传中…':percent+'%');
          });
          state.pending.push(result.file);renderPending();
          if(result.file.removed_files){await refreshFileHistory();toast('空间不足，已自动清理 '+result.file.removed_files+' 个较早的文件');}
          if(result.file.visual_notice)toast(result.file.visual_notice);
        } catch(e) {toast(`${file.name}：${e.message}`);} finally {item.remove();}
      }
    } catch(e){toast(e.message);}
    finally {state.uploading=false;setBusy();el.fileInput.value='';}
  }
  el.attach.onclick=()=>el.fileInput.click();
  el.fileInput.onchange=()=>uploadFiles([...el.fileInput.files]);
  document.addEventListener('paste',event=>{
    const target=event.target;
    if(target!==el.prompt && (document.querySelector('dialog[open]') ||
        (target instanceof Element && target.closest('input,textarea,select,[contenteditable]:not([contenteditable="false"])'))))return;
    const clipboard=event.clipboardData;if(!clipboard)return;
    const items=Array.from(clipboard.items||[]).filter(item=>item.kind==='file' && String(item.type).startsWith('image/'));
    let images=items.map(item=>({file:typeof item.getAsFile==='function'?item.getAsFile():null,type:item.type})).filter(item=>item.file);
    if(!images.length)images=Array.from(clipboard.files||[]).filter(file=>String(file.type).startsWith('image/')).map(file=>({file,type:file.type}));
    if(!images.length)return;
    if(!clipboard.getData('text/plain'))event.preventDefault();
    if(state.busy||state.uploading){toast('请等当前操作完成后再粘贴截图。');return;}
    const extensions={'image/png':'png','image/jpeg':'jpg','image/webp':'webp'},ready=[];
    for(const [index,item] of images.entries()) {
      const file=item.file,type=String(file.type||item.type||'').toLowerCase(),ext=extensions[type];
      if(!ext){toast('截图请使用 PNG、JPG 或 WebP 格式。');continue;}
      const name=String(file.name||''),pattern=type==='image/jpeg'?/\.(?:jpg|jpeg)$/i:new RegExp('\\.'+ext+'$','i');
      ready.push(pattern.test(name)&&file.type===type?file:new File([file],'截图-'+Date.now()+'-'+(index+1)+'.'+ext,{type,lastModified:Date.now()}));
    }
    if(ready.length)uploadFiles(ready);
  });
  el.drop.addEventListener('dragover',e=>{e.preventDefault();el.drop.classList.add('dragging');});
  el.drop.addEventListener('dragleave',e=>{e.preventDefault();el.drop.classList.remove('dragging');});
  el.drop.addEventListener('drop',e=>{e.preventDefault();el.drop.classList.remove('dragging');uploadFiles([...e.dataTransfer.files]);});

  function appendText(parent, className, text) {
    const node=document.createElement('div');node.className=className;node.textContent=text;parent.append(node);return node;
  }
  function renderMessages() {
    streamView?.dispose();streamView=null;streamNode=null;
    generationNode=null;
    el.messages.replaceChildren();
    const empty=!state.messages.length && !state.temporaryMessage;
    el.layout.classList.toggle('empty-chat',empty);
    if (empty) {
      const welcome=document.createElement('div');welcome.className='welcome';
      appendText(welcome,'welcome-icon','✦');
      const h=document.createElement('h2');h.textContent='有什么可以帮忙？';welcome.append(h);
      el.messages.append(welcome);return;
    }
    const show=[...state.messages];
    if(state.temporaryMessage) {
      show.push({role:'user',content:state.temporaryMessage.text,attachments:state.temporaryMessage.files,context_status:state.temporaryMessage.contextStatus});
      show.push({role:'assistant',content:state.temporaryMessage.answer,waiting:true,streaming:true,attachments:[],artifacts:state.temporaryMessage.artifacts,toolEvents:state.temporaryMessage.toolEvents});
    }
    for(const msg of show) {
      const row=document.createElement('article');row.className='message '+msg.role;
      appendText(row,'message-avatar',msg.role==='user'?'你':'✦');
      const body=document.createElement('div');body.className='message-body';
      appendText(body,'message-header',msg.role==='user'?'你':'Private AI');
      if(msg.attachments?.length) {
        const files=document.createElement('div');files.className='message-files';
        for(const file of msg.attachments) {
          if(file.mime?.startsWith('image/')) {
            const img=document.createElement('img');img.className='image-thumb';
            img.src='api/file.php?id='+encodeURIComponent(file.id);
            img.alt=file.filename;img.loading='lazy';
            const preview=document.createElement('button');preview.type='button';preview.className='image-preview';preview.setAttribute('aria-label','放大查看 '+file.filename);
            preview.addEventListener('click',()=>window.MessageView.openImage(img.src,file.filename,preview));
            img.addEventListener('load',scheduleScroll,{once:true});preview.append(img);files.append(preview);
          } else {
            const item=document.createElement('div');item.className='message-file';
            const name=document.createElement('span');name.textContent='▤ '+file.filename;item.append(name);
            const preview=window.DocumentView?.button(file,'upload');if(preview)item.append(preview);files.append(item);
          }
        }
        body.append(files);
      }
      if(msg.streaming) {
        row.setAttribute('aria-busy','true');
        const textNode=appendText(body,'message-text stream-answer',msg.content || '');
        textNode.setAttribute('aria-label','AI 正在生成的回答');
        streamNode=textNode;streamView=window.MessageView.stream(textNode,scheduleScroll);
        if(msg.content)streamView.append(msg.content);
        const progress=document.createElement('div');body.append(progress);toolView=window.ToolView.progress(progress);
        for(const event of msg.toolEvents||[])toolView.update(event);
        generationNode=document.createElement('div');generationNode.className='generation-status';
        generationNode.setAttribute('role','status');
        const typing=document.createElement('span');typing.className='typing';typing.setAttribute('aria-hidden','true');
        for(let i=0;i<3;i++)typing.append(document.createElement('i'));
        generationNode.append(typing);
        appendText(generationNode,'generation-label','');
        body.append(generationNode);updateGenerationStatus();
      } else if(msg.waiting) {
        const typing=document.createElement('div');typing.className='typing';
        for(let i=0;i<3;i++) typing.append(document.createElement('i'));
        body.append(typing);
      } else if(msg.content) {
        const messageNode=appendText(body,'message-text','');
        window.MessageView.render(messageNode,msg.content,msg.role==='assistant');
        if(msg.role==='assistant') {
          const copy=document.createElement('button');copy.type='button';copy.className='copy-message';copy.textContent='复制回复';
          copy.onclick=async()=>{try{await navigator.clipboard.writeText(msg.content);toast('已复制到剪贴板');}catch(e){toast('复制失败，请手动选择文字');}};
          body.append(copy);
        }
      }
      const generated=document.createElement('div');generated.className='generated-files';
      window.ToolView.appendFiles(generated,msg.artifacts);body.append(generated);
      if(msg.streaming)artifactNode=generated;
      row.append(body);el.messages.append(row);
      if (msg.role==='user' && msg.tool_steps?.length) {
        el.messages.append(window.ToolView.history(msg.tool_steps));
      }
      if(msg.role==='user'&&(msg.context_compressed||msg.context_status)) {
        const notice=createContextNotice(msg.context_status||'done');
        if(msg.context_status)notice.dataset.pendingContext='true';
        el.messages.append(notice);
      }
    }
    const notice = !state.busy && jobNotice(state.chats.find(chat=>chat.id===state.chatId)?.job);
    if (notice) appendText(el.messages,'context-notice',notice).setAttribute('role','status');
    scheduleScroll();
  }

  function jobNotice(job) {
    if (job?.status === 'stopped') return '已停止后台任务。';
    if (job?.status === 'error' || job?.status === 'interrupted') return job.error || '后台任务中断，请重试。';
    return '';
  }

  function randomRequestId() {
    const bytes=new Uint8Array(16);crypto.getRandomValues(bytes);
    return Array.from(bytes, n=>n.toString(16).padStart(2,'0')).join('');
  }
  function createContextNotice(status) {
    const notice=document.createElement('div');notice.className='context-notice';notice.setAttribute('role','status');
    const labels={start:'正在压缩对话上下文…',done:'已压缩对话上下文，原始消息仍保留。',stopped:'已停止上下文压缩。',failed:'上下文压缩未完成，原始消息仍保留。'};
    notice.textContent=labels[status]||labels.start;
    return notice;
  }
  function showStreamContext(job, event) {
    if (!['start','done','stopped','failed'].includes(event.status)) return;
    job.message.contextStatus = event.status;
    job.toolLabel = event.status==='start' ? '正在压缩上下文…' : '';
    if (state.chatId!==job.chatId) return;
    let notice = el.messages.querySelector('[data-pending-context]');
    if (!notice) {
      notice = createContextNotice(event.status);
      notice.dataset.pendingContext = 'true';
      const assistant = streamNode?.closest('.message');
      if (assistant) assistant.before(notice);
      else el.messages.append(notice);
    } else notice.textContent = createContextNotice(event.status).textContent;
    setBusy();scheduleScroll();
  }
  function showStreamDelta(job, delta) {
    job.message.answer += delta;
    if (!job.firstTextAt) job.firstTextAt = performance.now();
    job.receivedChars += Array.from(delta).length;
    job.toolLabel = '';
    if (state.chatId!==job.chatId) return;
    updateGenerationStatus();
    streamView?.append(delta);
  }
  function showStreamTool(job, event) {
    job.message.toolEvents.push(event);
    if (event.file) job.message.artifacts.push(event.file);
    const status = {inspect_archive:'正在读取压缩包…',search_files:'正在检索文件…',view_images:'正在查看图片…'};
    job.toolLabel = event.status==='running' ? (status[event.name] || '正在处理文件/技能…') : '正在整理回复…';
    if (state.chatId!==job.chatId) return;
    toolView?.update(event);
    if (event.file && artifactNode) window.ToolView.appendFiles(artifactNode,[event.file]);
    setBusy();scheduleScroll();
  }
  async function stopStreaming() {
    const job = jobs.get(state.chatId);
    if (!job?.streaming || job.stopping) return;
    job.stopping = true;
    setBusy();
    try {
      await request('stop.php',{method:'POST',data:{chat_id:job.chatId,request_id:job.requestId,background:true}});
    } catch (error) {
      if (jobs.get(job.chatId)!==job) return;
      job.stopping = false;
      if (state.chatId===job.chatId) {toast('停止请求失败：'+error.message);setBusy();}
    }
  }
  async function sendMessage() {
    if (openingChat) {toast('聊天记录正在加载，请稍后再发送。');return;}
    if (state.busy || state.uploading || creatingChat) return;
    const text = el.prompt.value.trim();
    const files = [...state.pending];
    if (!text && !files.length) return;
    if (!state.apiConfigured) {toast('请先在账号设置中填写 API 线路和 Key。');accountView?.open();return;}
    if (jobs.size>=maxParallelChats) {toast('已有两个会话正在生成，请等其中一个完成。');return;}
    const model = el.model.value;
    const effort = el.reasoning?.value || null;
    submitting = true;
    setBusy();
    let job;
    try {
      const chatId = await ensureChat();
      job = {
        chatId, requestId:randomRequestId(), history:state.messages,
        message:{text,files,answer:'',toolEvents:[],artifacts:[],contextStatus:null},
        status:null, cursor:0, streaming:false, stopping:false, toolLabel:'', sentAt:performance.now(), firstTextAt:0, receivedChars:0,
      };
      jobs.set(chatId,job);
      el.prompt.value = '';
      state.pending = [];
      followOutput = true;
      renderPending();renderChats();renderMessages();
    } catch (error) {toast(error.message);}
    finally {submitting = false;setBusy();}
    if (job) await runChat(job,model,effort);
  }
  function updateJob(job, remote) {
    job.status = remote.status;
    job.stopping ||= remote.stopping;
  }
  function progressUrl(job) {
    return 'stream.php?chat_id='+encodeURIComponent(job.chatId)+'&request_id='+encodeURIComponent(job.requestId)+'&after='+job.cursor;
  }
  async function restoreJob(remote) {
    const chatId = remote.chat_id;
    const job = {
      chatId, requestId:remote.request_id, cursor:0, status:remote.status,
      history:[], message:null, streaming:true, stopping:remote.stopping, toolLabel:'',
      firstTextAt:0, receivedChars:0,
    };
    jobs.set(chatId,job);
    try {
      while (!job.message) {
        try {
          const result = await request('messages.php?chat_id='+encodeURIComponent(chatId));
          const message = result.messages.find(item=>Number(item.id)===remote.message_id);
          if (!message) throw new Error('未找到任务对应的消息。');
          job.history = result.messages.filter(item=>Number(item.id)<remote.message_id);
          job.message = {text:message.content,files:message.attachments||[],answer:'',toolEvents:[],artifacts:[],contextStatus:null};
        } catch (error) {
          if (error.status || document.visibilityState === 'hidden') throw error;
          await pause(1800);
        }
      }
      if (state.chatId===chatId) {state.messages=job.history;renderMessages();setBusy();}
      await followJob(job);
    } catch (error) {
      if (jobs.get(chatId)===job) {jobs.delete(chatId);renderChats();setBusy();}
      if (state.chatId===chatId) showReadRetry(el.messages,error.message,()=>selectChat(chatId));
    }
  }
  async function runChat(job, model, effort) {
    const {chatId, requestId, message} = job;
    try {
      let remote;
      try {
        const result = await request('stream.php?background=1',{method:'POST',data:{
          chat_id:chatId, request_id:requestId, text:message.text, model, reasoning_effort:effort,
          file_ids:message.files.map(file=>file.id),
        }});
        remote = result.job;
      } catch (error) {
        if (error.status) throw error;
        // A lost HTTP response does not invalidate an already accepted submission.
        remote = (await request(progressUrl(job))).job;
      }
      job.streaming = true;
      updateJob(job,remote);
      renderChats();
      if (state.chatId===chatId) setBusy();
      await followJob(job);
    } catch (error) {
      jobs.delete(chatId);
      renderChats();
      toast(error.message);
      if (state.chatId===chatId) {
        if (!job.streaming) {el.prompt.value ||= message.text;state.pending=message.files;renderPending();}
        setBusy();renderMessages();
      } else if (!job.streaming && !drafts.get(chatId)?.text) {
        drafts.set(chatId,{text:message.text,files:message.files});
      }
    }
  }
  async function followJob(job) {
    const {chatId, message} = job;
    let remote;
    while (true) {
      let batch;
      try {
        batch = await request(progressUrl(job));
      } catch (error) {
        if (error.status) throw error;
        await pause(1800);
        continue;
      }
      remote = batch.job;
      const prior = job.status;
      updateJob(job,remote);
      if (prior!==job.status) renderChats();
      if (state.chatId===chatId) setBusy();
      for (const event of batch.events) {
        job.cursor = event.seq;
        if (event.kind==='delta' && typeof event.data.text==='string') showStreamDelta(job,event.data.text);
        else if (event.kind==='context') showStreamContext(job,event.data);
        else if (event.kind==='tool') showStreamTool(job,event.data);
        else if (event.kind==='progress') {
          const phases = {connecting:'正在等待模型响应…',continuing:'工具已返回，正在等待模型继续…',thinking:'模型正在推理…',preparing_tool:'模型正在准备工具调用…',replying:'模型正在输出回答…'};
          job.toolLabel = Object.hasOwn(phases,event.data.phase) ? phases[event.data.phase] : '';
          if (state.chatId===chatId) setBusy();
        }
      }
      if (batch.events.length>=100) continue;
      if (!activeJob(remote)) break;
      await pause(state.chatId===chatId ? 350 : 1000);
    }
    const endedAt = performance.now();
    const rate = job.sentAt && job.firstTextAt && `首字 ${((job.firstTextAt-job.sentAt)/1000).toFixed(1)} 秒 · ${Math.round(job.receivedChars/Math.max(.001,(endedAt-job.firstTextAt)/1000))} 字符/秒 · 总计 ${((endedAt-job.sentAt)/1000).toFixed(1)} 秒`;
    if (state.chatId===chatId) {streamView?.flush();finishGeneration();}
    try {
      const result = await request('messages.php?chat_id='+encodeURIComponent(chatId));
      if (!Array.isArray(result.messages)) throw new Error('聊天记录加载失败，请重试。');
      job.history = result.messages;
    } catch (error) {
      // Keep accepted input and visible output until history can be read again.
      job.history = [...job.history,{role:'user',content:message.text,attachments:message.files},
        ...(message.answer||message.artifacts.length?[{role:'assistant',content:message.answer,artifacts:message.artifacts}]:[])];
      toast(error.message);
    }
    const chat = state.chats.find(item=>item.id===chatId);
    if (chat) chat.job = remote;
    jobs.delete(chatId);
    renderChats();
    const notice = jobNotice(remote);
    if (notice && state.chatId!==chatId) toast((chat?.title||'对话')+' · '+notice);
    if (state.chatId===chatId) {
      state.messages = job.history;
      setBusy();renderMessages();
      if (!notice && rate) el.hint.textContent = rate;
    }
    refreshChats().then(()=>{
      if (state.chatId===chatId) el.title.textContent=state.chats.find(item=>item.id===chatId)?.title||'对话';
    }).catch(()=>{});
  }
  el.send.onclick=()=>state.streaming?stopStreaming():sendMessage();
  el.prompt.addEventListener('keydown',event=>{
    if(event.key==='Enter'&&!event.shiftKey&&!event.isComposing){event.preventDefault();sendMessage();}
  });
  async function loadHistory() {
    const initialSelection = selection;
    try {
      await refreshChats();
      if (selection !== initialSelection || state.chatId || state.busy || state.uploading) return;
      let saved = null;
      try { if (activeChatKey) saved = sessionStorage.getItem(activeChatKey); } catch {}
      if (state.chats.some(chat => chat.id === saved)) await selectChat(saved);
      else if (jobs.size) await selectChat(jobs.keys().next().value);
      else {if (saved) rememberChat(null);renderMessages();}
    } catch (error) {
      showReadRetry(el.list, error.message, loadHistory);
    }
  }
  loadHistory();
  window.addEventListener('pageshow', event=>{if(event.persisted) refreshChats().catch(()=>{});});
  document.addEventListener('visibilitychange',()=>{if(!document.hidden) refreshChats().catch(()=>{});});
}
