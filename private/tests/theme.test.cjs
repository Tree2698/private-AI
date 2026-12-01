const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync((process.env.PRIVATE_AI_ASSET_ROOT || (require('node:path').resolve(__dirname, '../../web/assets') + '/'))+'theme.js', 'utf8');
function setup(saved, systemDark, storageBlocked=false) {
  const events={}, buttonEvents={}, attrs={}, storage={};
  const button={setAttribute:(k,v)=>attrs[k]=v,addEventListener:(k,v)=>buttonEvents[k]=v};
  const meta={}; const root={dataset:{}}; const media={matches:systemDark,addEventListener:(k,v)=>events.media=v};
  vm.runInNewContext(source, {window:{matchMedia:()=>media},document:{documentElement:root,querySelector:()=>meta,getElementById:()=>button,addEventListener:(k,v)=>events[k]=v},localStorage:{getItem:()=>{if(storageBlocked)throw Error('blocked');return saved;},setItem:(k,v)=>{if(storageBlocked)throw Error('blocked');storage[k]=v;}}});
  events.DOMContentLoaded();return {events,buttonEvents,attrs,storage,root,meta};
}
let a=setup(null,false);assert.equal(a.root.dataset.theme,'light');a.buttonEvents.click();assert.equal(a.root.dataset.theme,'dark');assert.equal(a.storage['private-ai-theme'],'dark');assert.equal(a.attrs['aria-pressed'],'true');assert.equal(a.meta.content,'#171717');
assert.equal(setup('dark',false).root.dataset.theme,'dark');assert.equal(setup('light',true).root.dataset.theme,'light');
let b=setup(null,true,true);b.buttonEvents.click();assert.equal(b.root.dataset.theme,'light');
let c=setup(null,false);c.events.media({matches:true});assert.equal(c.root.dataset.theme,'dark');
console.log('PASS theme defaults, persistence, accessibility, system change, blocked storage');
