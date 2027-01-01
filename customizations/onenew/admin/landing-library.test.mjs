import test from 'node:test';
import assert from 'node:assert/strict';
const mod=await import('./src/landing-library.mjs').catch(()=>({}));
test('strict variants retain supported core settings and disclose unsupported cores',()=>{assert.equal(typeof mod.buildLandingVariants,'function');const v=mod.buildLandingVariants('socks://user:pass@example.com:1080');assert.deepEqual(Object.keys(v.variants),['singbox','xray','xray-caddy']);assert.equal(v.variants.singbox.settings.server,'example.com');const tls=mod.buildLandingVariants('trojan://secret@example.com:443?sni=example.com');assert.ok(tls.variants.singbox);assert.ok(!tls.variants.xray);assert.match(tls.unsupported.xray,/./);assert.throws(()=>mod.buildLandingVariants('garbage'),/./)});
test('binding validation prevents duplicate, overlapping domain and nonlast global routes',()=>{assert.equal(typeof mod.validateLandingBindings,'function');assert.equal(mod.validateLandingBindings([{landing_id:1,global:false,domains:['example.com']},{landing_id:2,global:true,domains:[]}]),'');assert.match(mod.validateLandingBindings([{landing_id:1,global:true,domains:[]},{landing_id:2,global:true,domains:[]}]),/全局/);assert.match(mod.validateLandingBindings([{landing_id:1,global:false,domains:['example.com']},{landing_id:2,global:false,domains:['a.example.com']}]),/重叠/);assert.match(mod.validateLandingBindings([{landing_id:1,global:true,domains:[]},{landing_id:1,global:true,domains:[]}]),/重复/)});
const element=(type,props,...children)=>({type,props:{...props,children}});
function all(tree){const out=[];function walk(n){if(!n||typeof n!=='object')return;if(Array.isArray(n)){n.forEach(walk);return}out.push(n);walk(n.props?.children)}walk(tree);return out}
function label(n){if(n==null||n===false)return '';if(typeof n!=='object')return String(n);if(Array.isArray(n))return n.map(label).join(' ');return label(n.props?.children)}
function harness(){const state=[],pending=[];let cursor=0;const react={Fragment:'Fragment',createElement:element,useState(v){const i=cursor++;if(!(i in state))state[i]=typeof v==='function'?v():v;return[state[i],v=>state[i]=typeof v==='function'?v(state[i]):v]},useRef(v){const i=cursor++;return state[i]??(state[i]={current:v})},useEffect(fn,deps){const i=cursor++,old=state[i];if(!old||deps.some((v,i)=>v!==old.deps[i])){state[i]={deps,cleanup:old?.cleanup};pending.push(()=>{state[i].cleanup?.();state[i].cleanup=fn()})}}};return{render(fn,props){cursor=0;return fn({...props,react})},effects(){while(pending.length)pending.shift()()},cleanup(){for(const s of state)s?.cleanup?.()}}}
const tick=()=>new Promise(r=>setImmediate(r));
const click=(tree,text)=>{const n=all(tree).find(n=>n.type==='button'&&label(n)===text);assert.ok(n,`button ${text}`);return n.props.onClick()};
test('node saved bindings read back, use saved per-core probes and watch cleanup without rendering requests',async()=>{const runner=harness(),calls=[],writes=[];let values={id:0,machine_id:4,runtime_metrics:{kernel_type:'singbox'},onenew_landing_bindings:[{landing_id:7,global:true,domains:[]}]},listener,unsubscribed=false;const saved={id:7,name:'Saved',variants:{singbox:{tag:'landing',protocol:'socks',settings:{server:'example.com',server_port:1080}}}};const props={get:async path=>{calls.push(path);return{data:path.endsWith('/7')?saved:[{id:7,name:'Saved',enabled:true}]}},post:()=>{},form:{getValues:()=>values,watch:fn=>{listener=fn;return{unsubscribe(){unsubscribed=true}}},setValue:(k,v,o)=>{values={...values,[k]:v};writes.push([k,v,o]);listener(values)}}};let tree=runner.render(mod.NodeLandingField,props);assert.equal(calls.length,0);runner.effects();await tick();tree=runner.render(mod.NodeLandingField,props);assert.equal(all(tree).find(n=>n.type==='select').props.value,7);const probe=all(tree).find(n=>n.type?.name==='LandingProbe');assert.deepEqual(probe.props.outbound,saved.variants.singbox);assert.equal(writes.length,0);await click(tree,'清空落地，直接连接');tree=runner.render(mod.NodeLandingField,props);click(tree,'取消');assert.equal(values.onenew_landing_bindings.length,1);runner.cleanup();assert.ok(unsubscribed)});
test('legacy remains null until explicit confirmation and cancel preserves native credentials',async()=>{const runner=harness();let values={custom_outbounds:[{password:'secret'}],custom_routes:[],onenew_landing_bindings:null};const props={get:async()=>({data:[]}),form:{getValues:()=>values,watch:()=>({unsubscribe(){}}),setValue:(k,v)=>{values={...values,[k]:v}}}};let tree=runner.render(mod.NodeLandingField,props);click(tree,'选择落地库');tree=runner.render(mod.NodeLandingField,props);click(tree,'取消');assert.equal(values.onenew_landing_bindings,null);tree=runner.render(mod.NodeLandingField,props);click(tree,'选择落地库');tree=runner.render(mod.NodeLandingField,props);click(tree,'确认');assert.deepEqual(values.onenew_landing_bindings,[]);assert.equal(values.custom_outbounds[0].password,'secret');runner.cleanup()});
test('library editing reads original link then cancel and close never post credentials',async()=>{const runner=harness(),posts=[],get=async path=>({data:path.endsWith('/5')?{id:5,name:'existing',link:'socks://u:p@example.com:1080',enabled:true,version:2}:[{id:5,name:'existing',reference_count:1}]}),props={get,post:(...args)=>posts.push(args)};let tree=runner.render(mod.LandingLibraryButton,props);click(tree,'添加落地');tree=runner.render(mod.LandingLibraryButton,props);runner.effects();await tick();tree=runner.render(mod.LandingLibraryButton,props);assert.equal(all(tree).find(n=>n.type==='button'&&label(n)==='删除').props.disabled,true);await click(tree,'编辑');tree=runner.render(mod.LandingLibraryButton,props);assert.equal(all(tree).find(n=>n.type==='textarea').props.value,'socks://u:p@example.com:1080');click(tree,'取消编辑');tree=runner.render(mod.LandingLibraryButton,props);click(tree,'关闭');assert.equal(posts.length,0);runner.cleanup()});
test('node actual metrics selects xray variant and legacy shows saved protocol address immediately',()=>{const runner=harness(),props={get:()=>Promise.resolve({data:[]}),form:{getValues:()=>({metrics:{kernel_type:'xray',onenew_runtime:true},custom_outbounds:[{tag:'old-exit',protocol:'socks',settings:{servers:[{address:'saved.example',port:1080}]}}],onenew_landing_bindings:null}),watch:()=>({unsubscribe(){}})}};const tree=runner.render(mod.NodeLandingField,props);assert.match(label(tree),/Xray（Onenew 扩展）/);assert.match(label(tree),/现有配置（未加入落地库）/);assert.match(label(tree),/old-exit.*socks.*saved.example:1080/);runner.cleanup()});

test('redundant preset suffixes within one landing are accepted',()=>{assert.equal(mod.validateLandingBindings([{landing_id:1,global:false,domains:['example.com','sub.example.com']}]),'')});

test('landing names preserve percent encoded remarks and VMess ps',()=>{
 assert.equal(mod.publicLandingName('socks://u:p@example.com:1080#%E9%A9%AC%E6%9D%A5%E5%AE%B6%E5%AE%BD'),'马来家宽');
 assert.equal(mod.publicLandingName('socks://u:p@example.com:1080'),'');
 assert.equal(mod.publicLandingName('vmess://'+Buffer.from(JSON.stringify({ps:'住宅测试'})).toString('base64')),'住宅测试');
});
test('service toggles restore presets and preserve custom domains without touching input',()=>{
 const original=['custom.example'];const selected=mod.toggleLandingService(original,'8',true);
 assert.ok(selected.includes('telegram.org'));assert.ok(selected.includes('custom.example'));
 assert.deepEqual(mod.toggleLandingService(selected,'8',false),original);assert.deepEqual(original,['custom.example']);
});
test('AI service preset includes Anthropic Auth0 authentication domain',()=>{
 const selected=mod.toggleLandingService([],'a',true);
 assert.ok(selected.includes('anthropic.auth0.com'));
 assert.ok(selected.includes('openai.auth0.com'));
});
test('backup landing validation accepts distinct backup and rejects self-backup',()=>{
 assert.equal(mod.validateLandingBindings([{landing_id:1,backup_landing_id:2,global:true,domains:[]}]),'');
 assert.equal(mod.validateLandingBindings([{landing_id:1,backup_landing_id:null,global:true,domains:[]}]),'');
 assert.match(mod.validateLandingBindings([{landing_id:1,backup_landing_id:1,global:true,domains:[]}]),/相同/);
});
test('tsubasa landing builds all three core variants and derives remark name',()=>{
 const link='tsubasa://secret@exit.example:15300?look=quic&sni=www.dell.com#%E5%AE%B6%E5%AE%BDTsubasa';
 const built=mod.buildLandingVariants(link);
 assert.deepEqual(Object.keys(built.variants),['singbox','xray','xray-caddy']);
 assert.deepEqual(built.unsupported,{});
 assert.equal(built.variants.singbox.protocol,'tsubasa');
 assert.equal(mod.publicLandingName(link),'家宽Tsubasa');
});
test('node landing field probes tsubasa landings via loopback bridge variant',async()=>{
 const runner=harness();
 const values={id:1,machine_id:4,runtime_metrics:{kernel_type:'singbox'},onenew_landing_bindings:[{landing_id:9,global:true,domains:[]}]};
 const bridgeOutbound={tag:'landing',protocol:'socks',settings:{server:'127.0.0.1',server_port:31009,version:'5'}};
 const saved={id:9,name:'TsubasaExit',protocol:'tsubasa',host:'exit.example',port:15300,bridge_port:31009,variants:{singbox:{tag:'landing',protocol:'tsubasa',settings:{server:'exit.example',server_port:15300}}},bridge_variants:{singbox:bridgeOutbound}};
 const props={get:async path=>({data:path.endsWith('/9')?saved:[{id:9,name:'TsubasaExit',enabled:true}]}),post:()=>{},form:{getValues:()=>values,watch:()=>({unsubscribe(){}}),setValue:()=>{}}};
 runner.render(mod.NodeLandingField,props);runner.effects();await tick();
 const tree=runner.render(mod.NodeLandingField,props);
 const probe=all(tree).find(n=>n.type?.name==='LandingProbe');
 assert.deepEqual(probe.props.outbound,bridgeOutbound);
 assert.match(label(tree),/127\.0\.0\.1:31009/);
 runner.cleanup();
});
