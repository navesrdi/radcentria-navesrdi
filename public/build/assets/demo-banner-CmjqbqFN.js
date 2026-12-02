import{j as e,r as c,K as p,u as y}from"./app-yNG5sHV8.js";function b(r){return e.jsxs("svg",{viewBox:"0 0 40 40",xmlns:"http://www.w3.org/2000/svg","aria-hidden":"true",...r,children:[e.jsxs("g",{stroke:"currentColor",strokeWidth:"2.2",strokeLinecap:"round",fill:"none",opacity:"0.55",children:[e.jsx("line",{x1:"20",y1:"20",x2:"20",y2:"5.5"}),e.jsx("line",{x1:"20",y1:"20",x2:"34.5",y2:"20"}),e.jsx("line",{x1:"20",y1:"20",x2:"20",y2:"34.5"}),e.jsx("line",{x1:"20",y1:"20",x2:"5.5",y2:"20"})]}),e.jsx("circle",{cx:"20",cy:"20",r:"14.5",stroke:"currentColor",strokeWidth:"1.6",fill:"none",opacity:"0.3"}),e.jsxs("g",{fill:"currentColor",stroke:"none",children:[e.jsx("circle",{cx:"20",cy:"5.5",r:"3.4"}),e.jsx("circle",{cx:"34.5",cy:"20",r:"3.4"}),e.jsx("circle",{cx:"20",cy:"34.5",r:"3.4"}),e.jsx("circle",{cx:"5.5",cy:"20",r:"3.4"}),e.jsx("circle",{cx:"20",cy:"20",r:"6"})]})]})}/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const h=r=>r.replace(/([a-z0-9])([A-Z])/g,"$1-$2").toLowerCase(),a=(...r)=>r.filter((t,s,n)=>!!t&&t.trim()!==""&&n.indexOf(t)===s).join(" ").trim();/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */var j={xmlns:"http://www.w3.org/2000/svg",width:24,height:24,viewBox:"0 0 24 24",fill:"none",stroke:"currentColor",strokeWidth:2,strokeLinecap:"round",strokeLinejoin:"round"};/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const k=c.forwardRef(({color:r="currentColor",size:t=24,strokeWidth:s=2,absoluteStrokeWidth:n,className:i="",children:o,iconNode:l,...x},d)=>c.createElement("svg",{ref:d,...j,width:t,height:t,stroke:r,strokeWidth:n?Number(s)*24/Number(t):s,className:a("lucide",i),...x},[...l.map(([u,m])=>c.createElement(u,m)),...Array.isArray(o)?o:[o]]));/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const w=(r,t)=>{const s=c.forwardRef(({className:n,...i},o)=>c.createElement(k,{ref:o,iconNode:t,className:a(`lucide-${h(r)}`,n),...i}));return s.displayName=`${r}`,s};/**
 * @license lucide-react v0.475.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const f=[["path",{d:"M14 2v6a2 2 0 0 0 .245.96l5.51 10.08A2 2 0 0 1 18 22H6a2 2 0 0 1-1.755-2.96l5.51-10.08A2 2 0 0 0 10 8V2",key:"18mbvz"}],["path",{d:"M6.453 15h11.094",key:"3shlmq"}],["path",{d:"M8.5 2h7",key:"csnxdl"}]],g=w("FlaskConical",f);function C(){const{banner:r}=p().props,t=y();return e.jsxs("div",{role:"note","aria-label":t("Prototype disclaimer"),className:"bg-brand-navy relative z-50 flex w-full items-center justify-center gap-2 px-3 py-1.5 text-center text-xs font-medium text-white sm:sticky sm:top-0",children:[e.jsx(g,{className:"size-3.5 shrink-0 text-teal-300","aria-hidden":"true"}),e.jsx("span",{className:"min-w-0 break-words",children:r})]})}export{b as A,C as D,g as F,w as c};
