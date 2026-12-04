const root='/api/onenew/admin/subscription-logs';
export function subscriptionLogParams(user,page=1,search=''){
 const params={page,search};
 if(user)params.user_id=Number(user);
 return params;
}
function clientBadge(ua){
 const s=String(ua||'');
 const m=s.match(/^(Shadowrocket|ClashMeta|clash-verge|FlClash|v2rayN|Stash|Surge|Quantumult|Loon|NekoBox|Hiddify|Sing-box|sing-box|mihomo)\b/i);
 if(m)return m[1];
 if(/mihomo/i.test(s))return 'Mihomo';
 if(/Mozilla/i.test(s))return 'Browser';
 return '';
}
export function SubscriptionLogsPage({react:React,get}){
 const h=React.createElement,[users,setUsers]=React.useState([]),[selected,setSelected]=React.useState(null),[term,setTerm]=React.useState(''),[search,setSearch]=React.useState(''),[rows,setRows]=React.useState([]),[page,setPage]=React.useState(1),[pages,setPages]=React.useState(1),[total,setTotal]=React.useState(0),[busy,setBusy]=React.useState(false),[error,setError]=React.useState(''),[available,setAvailable]=React.useState(true),[stats,setStats]=React.useState({today_pulls:0,today_users:0}),sequence=React.useRef(0),lookup=React.useRef(0);
 React.useEffect(()=>{const token=++lookup.current;const timer=setTimeout(async()=>{try{const v=await get(root+'/users',{baseURL:'/',params:{search:term}});if(token===lookup.current){setUsers(v.data||[]);setAvailable(v.available!==false)}}catch(e){if(token===lookup.current)setError(e?.response?.data?.message||'无法读取用户列表')}},200);return()=>{clearTimeout(timer);lookup.current++}},[term,get]);
 async function load(){const token=++sequence.current;const params=subscriptionLogParams(selected?.id,page,search);setBusy(true);setError('');try{const v=await get(root,{baseURL:'/',params});if(token!==sequence.current)return;setRows(v.data||[]);setPages(v.last_page||1);setTotal(v.total||0);setStats({today_pulls:Number(v.today_pulls||0),today_users:Number(v.today_users||0)})}catch(e){if(token===sequence.current)setError(e?.response?.data?.message||'无法读取日志')}finally{if(token===sequence.current)setBusy(false)}}
 React.useEffect(()=>{const timer=setTimeout(load,150);return()=>{clearTimeout(timer);sequence.current++}},[selected?.id,page,search,get]);
 const choices=selected&&!users.some(u=>u.id===selected.id)?[selected,...users]:users;
 const btn=(label,fn,disabled=false,extra='')=>h('button',{type:'button',className:'onenew-resource-button'+(extra?' '+extra:''),disabled:busy||disabled,onClick:fn},label);
 const pickUser=user=>{setSelected(user||null);setPage(1)};
 const showUserCol=!selected;
 return h('section',{className:'onenew-landing onenew-data-page onenew-log-page'},
  h('div',{className:'onenew-log-header'},
   h('div',{className:'onenew-log-title-wrap'},
    h('h2',null,'订阅拉取日志'),
    h('p',{className:'onenew-help'},selected?'当前筛选用户：'+selected.email:'默认展示全站近期订阅拉取记录，按用户、日期与 IP 合并当天最近一次。')),
   h('div',{className:'onenew-log-stats'},
    h('div',{className:'onenew-log-stat'},h('span',{className:'onenew-log-stat-label'},'今日拉取'),h('strong',{className:'onenew-log-stat-value'},stats?.today_pulls??0)),
    !selected&&h('div',{className:'onenew-log-stat'},h('span',{className:'onenew-log-stat-label'},'今日活跃用户'),h('strong',{className:'onenew-log-stat-value'},stats?.today_users??0)),
    h('div',{className:'onenew-log-stat'},h('span',{className:'onenew-log-stat-label'},'列表总条数'),h('strong',{className:'onenew-log-stat-value'},total)))),
  h('div',{className:'onenew-resource-actions onenew-log-toolbar'},
   h('input',{placeholder:'搜索用户邮箱',value:term,onChange:e=>setTerm(e.target.value),'aria-label':'搜索用户邮箱'}),
   h('select',{'aria-label':'选择用户',value:selected?.id||'',onChange:e=>pickUser(choices.find(u=>String(u.id)===e.target.value)||null)},
    h('option',{value:''},'全部用户（近期拉取）'),
    choices.map(u=>h('option',{key:u.id,value:u.id},u.email))),
   h('input',{placeholder:selected?'筛选 IP 或客户端':'筛选邮箱、IP 或客户端',value:search,onChange:e=>{setSearch(e.target.value);setPage(1)}}),
   selected&&btn('全部用户',()=>pickUser(null),false,'onenew-log-reset'),
   btn('刷新',load)),
  error&&h('p',{role:'alert',className:'onenew-error'},error),
  !available&&h('p',{className:'onenew-help'},'暂无订阅拉取记录，请检查插件是否已启用。'),
  h('p',{className:'onenew-help onenew-log-note'},'归属地及运营商来自本地 IP 库，使用代理拉取时显示代理出口信息。'),
  h('div',{className:'onenew-table-scroll'},
   h('table',{className:'onenew-resource-table onenew-log-table'},
    h('thead',null,h('tr',null,
     h('th',{key:'id',className:'onenew-log-col-id'},'ID'),
     showUserCol&&h('th',{key:'user',className:'onenew-log-col-user'},'用户'),
     h('th',{key:'ip',className:'onenew-log-col-ip'},'IP 地址'),
     h('th',{key:'region',className:'onenew-log-col-region'},'IP 归属地'),
     h('th',{key:'isp',className:'onenew-log-col-isp'},'运营商'),
     h('th',{key:'ua',className:'onenew-log-col-ua'},'客户端'),
     h('th',{key:'time',className:'onenew-log-col-time'},'拉取时间'))),
    h('tbody',null,rows.map(row=>{
     const badge=clientBadge(row.user_agent);
     return h('tr',{key:row.id},
      h('td',{className:'onenew-log-col-id'},'#'+row.id),
      showUserCol&&h('td',{className:'onenew-log-col-user'},
       row.user_email
        ?h('button',{type:'button',className:'onenew-log-user-link',title:'仅看该用户拉取记录',onClick:()=>pickUser({id:row.user_id,email:row.user_email})},row.user_email)
        :h('span',{className:'onenew-help'},'用户 #'+row.user_id)),
      h('td',{className:'onenew-log-ip'},
       h('div',{className:'onenew-log-ip-wrap'},
        h('code',{className:'onenew-log-ip-code'},row.ip),
        row.pull_count>1&&h('span',{className:'onenew-log-count-badge'},'当日 '+row.pull_count+' 次'))),
      h('td',{className:'onenew-log-region'},row.ip_region||'未知'),
      h('td',{className:'onenew-log-isp'},row.ip_isp||'未知'),
      h('td',{className:'onenew-log-ua',title:row.user_agent},
       badge&&h('span',{className:'onenew-log-client-badge'},badge),
       h('span',{className:'onenew-log-ua-text'},row.user_agent||'—')),
      h('td',{className:'onenew-log-col-time'},row.created_at));
    })))),
  !rows.length&&h('div',{className:'onenew-log-empty'},busy?'正在读取订阅拉取日志…':'暂无匹配的订阅拉取记录'),
  h('div',{className:'onenew-log-pagination'},
   h('span',{className:'onenew-help'},`共 ${total} 条 · 第 ${page} / ${pages} 页`),
   h('div',{className:'onenew-resource-actions'},
    btn('上一页',()=>setPage(p=>p-1),page<=1),
    btn('下一页',()=>setPage(p=>p+1),page>=pages))));
}
