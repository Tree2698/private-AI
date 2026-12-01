(() => {
  'use strict';
  const labels={list_files:'查看文件',read_file:'读取文件',view_images:'查看图片',search_files:'检索文件',inspect_archive:'读取压缩包',inspect_docx:'查看 Word 结构',list_skills:'查看技能',list_skill_resources:'查看技能资源',read_skill:'读取技能',create_file:'生成文件',create_document:'生成文档',edit_docx:'编辑 Word 文档',create_zip:'打包文件',read_memory:'读取记忆',update_memory:'更新记忆',workspace:'读写工作区',powershell_workspace:'PowerShell 文件处理'};
  function appendFiles(container,files) {
    for(const file of files||[]) {
      if(!file||typeof file.id!=='string'||!(/^[a-f0-9]{32}$/).test(file.id)||typeof file.filename!=='string')continue;
      if(container.querySelector('[data-file-id="'+file.id+'"]'))continue;
      const card=document.createElement('a');card.className='artifact-card';card.dataset.fileId=file.id;
      card.href='api/download.php?id='+encodeURIComponent(file.id);card.setAttribute('download','');
      const icon=document.createElement('span');icon.className='artifact-icon';icon.textContent='↓';icon.setAttribute('aria-hidden','true');
      const info=document.createElement('span');info.className='artifact-info';
      const name=document.createElement('strong');name.textContent=file.filename;name.title=file.filename;
      const meta=document.createElement('small');const size=Number(file.size_bytes);
      const extension=(file.filename.split('.').pop()||'文件').toUpperCase().slice(0,12);
      meta.textContent=extension+(Number.isFinite(size)&&size>=0?' · '+(size>=1048576?(size/1048576).toFixed(1)+' MB':Math.max(1,Math.round(size/1024))+' KB'):'');
      const action=document.createElement('span');action.className='artifact-action';action.textContent='下载';
      info.append(name,meta);card.append(icon,info,action);
      const preview=window.DocumentView?.button(file,'artifact');
      if(preview){const group=document.createElement('div');group.className='artifact-group';group.append(card,preview);container.append(group);}else container.append(card);
    }
  }
  function progress(container) {
    container.classList.add('tool-progress');container.setAttribute('aria-live','polite');
    const steps=new Map();
    return {update(event){
      if(!event||typeof event.id!=='string'||!(/^[a-zA-Z0-9_-]{1,128}$/).test(event.id)||!['running','done','error','interrupted'].includes(event.status))return;
      let step=steps.get(event.id);
      if(!step){if(steps.size>=16)return;step=document.createElement('div');step.className='tool-step';steps.set(event.id,step);container.append(step);}
      step.dataset.status=event.status;
      const state=event.status==='running'?'处理中':event.status==='error'?'失败':event.status==='interrupted'?'未完成':'完成';
      step.textContent=(event.status==='done'?'✓ ':event.status==='error'?'! ':'◌ ')+(Object.hasOwn(labels,event.name)?labels[event.name]+' ('+event.name+')':'工具')+' · '+state;
      if(event.status==='error'&&typeof event.message==='string')step.title=event.message.slice(0,200);
    }};
  }
  function history(events) {
    const details=document.createElement('details');details.className='tool-history';
    const summary=document.createElement('summary');summary.textContent='工具调用 · '+events.length+' 项';
    const list=document.createElement('div');
    const view=progress(list);
    list.removeAttribute('aria-live');
    for (const event of events) view.update(event);
    details.append(summary,list);
    return details;
  }
  window.ToolView={appendFiles,progress,history};
})();
