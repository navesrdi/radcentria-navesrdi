import{c as s}from"./demo-banner-DlhLRpLs.js";import{j as r}from"./app-DMJX1wxY.js";import{a as l,C as c}from"./flash-5gJeqN-K.js";import{S as p}from"./shield-check-C_BD6VPZ.js";/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const u=[["path",{d:"M12 8V4H8",key:"hb8ula"}],["rect",{width:"16",height:"12",x:"4",y:"8",rx:"2",key:"enze0r"}],["path",{d:"M2 14h2",key:"vft8re"}],["path",{d:"M20 14h2",key:"4cs60a"}],["path",{d:"M15 13v2",key:"1xurst"}],["path",{d:"M9 13v2",key:"rq6x2g"}]],i=s("Bot",u);/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const h=[["path",{d:"M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8",key:"v9h5vc"}],["path",{d:"M21 3v5h-5",key:"1q7to0"}],["path",{d:"M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16",key:"3uifl3"}],["path",{d:"M8 16H3v5",key:"1cv678"}]],M=s("RefreshCw",h);/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const m=[["path",{d:"M14.536 21.686a.5.5 0 0 0 .937-.024l6.5-19a.496.496 0 0 0-.635-.635l-19 6.5a.5.5 0 0 0-.024.937l7.93 3.18a2 2 0 0 1 1.112 1.11z",key:"1ffxy3"}],["path",{d:"m21.854 2.147-10.94 10.939",key:"12cjpa"}]],v=s("Send",m);/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const x=[["path",{d:"M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z",key:"cbrjhi"}]],f=s("Wrench",x),g={model:i,tool:f,guard:p,final:c,error:l};function w({steps:t,running:n}){return!t.length&&!n?null:r.jsxs("ol",{className:"space-y-1 rounded-md border border-dashed bg-neutral-50 p-2 text-xs dark:bg-neutral-800/50","aria-label":"Assistant steps","aria-live":"polite",children:[t.map(e=>{const a=g[e.type]??i;return r.jsxs("li",{className:"flex items-start gap-1.5",children:[r.jsx(a,{className:`mt-0.5 size-3.5 shrink-0 ${e.type==="error"?"text-red-600":e.type==="guard"?"text-amber-600":"text-teal-700"}`,"aria-hidden":!0}),r.jsxs("span",{children:[r.jsx("span",{className:"font-medium",children:e.label}),e.detail&&r.jsxs("span",{className:"text-muted-foreground",children:[" — ",e.detail]})]})]},e.seq)}),n&&r.jsxs("li",{className:"text-muted-foreground flex items-center gap-1.5",children:[r.jsx("span",{className:"size-2 animate-pulse rounded-full bg-teal-600","aria-hidden":!0})," Working…"]})]})}function C({mode:t}){return t==="offline"?r.jsx("span",{className:"inline-flex items-center rounded border border-amber-400 bg-amber-50 px-1.5 py-0.5 text-[11px] font-semibold text-amber-900 dark:bg-amber-950 dark:text-amber-200",children:"Offline demo mode — scripted, not live AI"}):t==="live"?r.jsx("span",{className:"inline-flex items-center rounded border border-teal-300 bg-teal-50 px-1.5 py-0.5 text-[11px] font-semibold text-teal-900 dark:bg-teal-950 dark:text-teal-200",children:"Live AI (Claude) · tool-grounded"}):null}function b(){const t=document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);return t?decodeURIComponent(t[1]):""}async function o(t,n){const e=await fetch(t,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json",Accept:"application/json","X-XSRF-TOKEN":b(),"X-Requested-With":"XMLHttpRequest"},body:JSON.stringify(n)}),a=await e.json().catch(()=>({}));if(!e.ok)throw new Error(a.message||`Request failed (${e.status})`);return a}async function R(t,n,e){let a=await o(route("agent.start",t),n);e(a);let d=0;for(;a.status==="running"&&d++<8;)a=await o(route("agent.step",a.id),{}),e(a);return a}export{w as A,i as B,C as M,M as R,v as S,R as r};
