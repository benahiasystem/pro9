function l(t){const n=t==null?"":String(t);return/^[0-9]+$/.test(n)?n.padStart(8,"0"):n}function o(t,n){const u=l(n);return t==null||t===""?u:`${t}-${u}`}export{o as d};
