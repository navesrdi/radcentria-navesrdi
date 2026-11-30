import{c as s}from"./demo-banner-6M7rYFs3.js";import{K as x,r as i,j as t}from"./app-z8fgcpIT.js";/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const k=[["circle",{cx:"12",cy:"12",r:"10",key:"1mglay"}],["line",{x1:"12",x2:"12",y1:"8",y2:"12",key:"1pkeuh"}],["line",{x1:"12",x2:"12.01",y1:"16",y2:"16",key:"4dfq90"}]],y=s("CircleAlert",k);/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const u=[["circle",{cx:"12",cy:"12",r:"10",key:"1mglay"}],["path",{d:"m9 12 2 2 4-4",key:"dzmm74"}]],m=s("CircleCheck",u);/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const p=[["circle",{cx:"12",cy:"12",r:"10",key:"1mglay"}]],C=s("Circle",p);/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const b=[["path",{d:"M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4",key:"1uf3rs"}],["polyline",{points:"16 17 21 12 16 7",key:"1gabdz"}],["line",{x1:"21",x2:"9",y1:"12",y2:"12",key:"1uyos4"}]],_=s("LogOut",b);/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const g=[["path",{d:"M18 6 6 18",key:"1bl5f8"}],["path",{d:"m6 6 12 12",key:"d8bk6v"}]],h=s("X",g);function f(){const{flash:e,errors:n}=x().props,[d,o]=i.useState(null),l=Object.values(n??{});i.useEffect(()=>o(null),[e==null?void 0:e.success,e==null?void 0:e.error]);const c=[];e!=null&&e.error&&c.push({kind:"error",text:e.error}),l.forEach(r=>c.push({kind:"error",text:r})),e!=null&&e.success&&c.push({kind:"success",text:e.success});const a=c.filter(r=>r.text!==d);return a.length?t.jsx("div",{className:"space-y-2",children:a.map(r=>t.jsxs("div",{role:r.kind==="error"?"alert":"status",className:r.kind==="error"?"flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-900 dark:border-red-800 dark:bg-red-950 dark:text-red-100":"flex items-start gap-2 rounded-lg border border-teal-200 bg-teal-50 px-3 py-2 text-sm text-teal-900 dark:border-teal-800 dark:bg-teal-950 dark:text-teal-100",children:[r.kind==="error"?t.jsx(y,{className:"mt-0.5 size-4 shrink-0","aria-hidden":!0}):t.jsx(m,{className:"mt-0.5 size-4 shrink-0","aria-hidden":!0}),t.jsx("span",{className:"flex-1",children:r.text}),t.jsx("button",{type:"button",onClick:()=>o(r.text),className:"opacity-60 hover:opacity-100","aria-label":"Dismiss message",children:t.jsx(h,{className:"size-4"})})]},r.kind+r.text))}):null}export{m as C,f as F,_ as L,h as X,y as a,C as b};
