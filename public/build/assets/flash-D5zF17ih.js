import{c as o}from"./demo-banner-CIxZTkmn.js";import{K as u,u as m,r as i,j as t}from"./app-CyP1Rm1_.js";import{C as p}from"./circle-check-D44kkyLy.js";import{X as k}from"./preferences-CBwPVCMu.js";/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const y=[["circle",{cx:"12",cy:"12",r:"10",key:"1mglay"}],["line",{x1:"12",x2:"12",y1:"8",y2:"12",key:"1pkeuh"}],["line",{x1:"12",x2:"12.01",y1:"16",y2:"16",key:"4dfq90"}]],b=o("CircleAlert",y);/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const g=[["circle",{cx:"12",cy:"12",r:"10",key:"1mglay"}]],_=o("Circle",g);/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const h=[["path",{d:"M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4",key:"1uf3rs"}],["polyline",{points:"16 17 21 12 16 7",key:"1gabdz"}],["line",{x1:"21",x2:"9",y1:"12",y2:"12",key:"1uyos4"}]],v=o("LogOut",h);function L(){const{flash:e,errors:n}=u().props,d=m(),[l,a]=i.useState(null),x=Object.values(n??{});i.useEffect(()=>a(null),[e==null?void 0:e.success,e==null?void 0:e.error]);const s=[];e!=null&&e.error&&s.push({kind:"error",text:e.error}),x.forEach(r=>s.push({kind:"error",text:r})),e!=null&&e.success&&s.push({kind:"success",text:e.success});const c=s.filter(r=>r.text!==l);return c.length?t.jsx("div",{className:"space-y-2",children:c.map(r=>t.jsxs("div",{role:r.kind==="error"?"alert":"status",className:r.kind==="error"?"flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-900 dark:border-red-800 dark:bg-red-950 dark:text-red-100":"flex items-start gap-2 rounded-lg border border-teal-200 bg-teal-50 px-3 py-2 text-sm text-teal-900 dark:border-teal-800 dark:bg-teal-950 dark:text-teal-100",children:[r.kind==="error"?t.jsx(b,{className:"mt-0.5 size-4 shrink-0","aria-hidden":!0}):t.jsx(p,{className:"mt-0.5 size-4 shrink-0","aria-hidden":!0}),t.jsx("span",{className:"flex-1",children:r.text}),t.jsx("button",{type:"button",onClick:()=>a(r.text),className:"opacity-60 hover:opacity-100","aria-label":d("Dismiss message"),children:t.jsx(k,{className:"size-4"})})]},r.kind+r.text))}):null}export{_ as C,L as F,v as L,b as a};
