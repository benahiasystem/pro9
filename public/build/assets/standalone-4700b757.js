import{_ as a}from"./app-fbee3d97.js";import"./vue-clipboard-3b907117.js";import"./vue.esm-340a2d96.js";import"./index-e849b4f5.js";import"./index-3744837a.js";import"./_plugin-vue2_normalizer-2bbd088e.js";import"./price-display-09d77234.js";import"./exchange-rate-math-a124663b.js";const c=`
        .body-web {
            height: 100vh;
        }
        #main-wrapper {
            height: 100%;
        }
        .row {
            height: 100%;
            justify-content: center;
            align-items: center;
        }
        .card {
            margin: 0;
        }
    `,p=`
        html{
            background-color: #fff;
        }

        .body-web {
            height: 100%;
            background-color: #fff;
        }
        #main-wrapper {
            height: 100%;
        }
        /* Las pestañas recortan los márgenes negativos de la cuadrícula. */
        .invoice .el-tab-pane > .row {
            margin-inline: 0;
        }
    `,m=`
  /* Copia directa de tus estilos base, solo añadí alguna clase pequeña para unidades */
  * {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
  }
  body {
    font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
    background: hsl(0 0% 98%);
    min-height: 100vh;
  }
  .container {
    max-width: 100%;
    height: 100vh;
    display: flex;
    flex-direction: column;
  }
  .header {
    background: hsl(0 0% 100%);
    border-bottom: 1px solid hsl(0 0% 89.8%);
    padding: 1rem 1.5rem;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 2rem;
  }
  .header-tag-editor{
    position: relative;
    left: 0;
    height: 60px;
  }
  .header h1 {
    font-size: 1.5rem;
    font-weight: 600;
    color: hsl(0 0% 3.9%);
  }
  .header-center {
    display: flex;
    align-items: center;
    gap: 1rem;
  }
  .dimensions-controls {
    display: flex;
    align-items: center;
    gap: 0.75rem;
    padding: 0.5rem 1rem;
    background: hsl(0 0% 98%);
    border: 1px solid hsl(0 0% 89.8%);
    border-radius: 0.5rem;
  }
  .dimensions-controls label {
    font-size: 0.875rem;
    font-weight: 500;
    color: hsl(0 0% 45%);
    margin-right: 0.25rem;
  }
  .dimensions-controls input {
    width: 50px;
    padding: 0.25rem 0.5rem;
    border: 1px solid hsl(0 0% 89.8%);
    border-radius: 0.25rem;
    font-size: 0.875rem;
    text-align: center;
  }
  .unit-label {
    font-size: 0.75rem;
    color: hsl(0 0% 45%);
  }
  .zoom-controls {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    padding: 0.5rem;
    background: hsl(0 0% 98%);
    border: 1px solid hsl(0 0% 89.8%);
    border-radius: 0.5rem;
  }
  .zoom-btn {
    width: 28px;
    height: 28px;
    border: 1px solid hsl(0 0% 89.8%);
    background: hsl(0 0% 100%);
    border-radius: 0.25rem;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    transition: all 0.2s;
    font-size: 0.875rem;
    font-weight: 600;
  }
  .zoom-btn:hover {
    background: hsl(221.2 83.2% 53.3%);
    color: white;
    border-color: hsl(221.2 83.2% 53.3%);
  }
  .zoom-level {
    font-size: 0.75rem;
    font-weight: 500;
    color: hsl(0 0% 45%);
    min-width: 40px;
    text-align: center;
  }
  .header-actions {
    display: flex;
    gap: 0.5rem;
  }
  .main-content {
    display: flex;
    flex: 1;
    overflow: hidden;
  }
  .sidebar,
  .right-sidebar {
    background: hsl(0 0% 100%);
    border-right: 1px solid hsl(0 0% 89.8%);
    padding: 1.2rem;
    overflow-y: auto;
    min-width: 215px;
  }
  .right-sidebar {
    border-right: none;
    border-left: 1px solid hsl(0 0% 89.8%);
  }
  .sidebar h3,
  .field-properties-section h3 {
    font-size: 0.875rem;
    font-weight: 600;
    color: hsl(0 0% 3.9%);
    margin-bottom: 1rem;
    text-transform: uppercase;
    letter-spacing: 0.05em;
  }
  .tool-section {
    margin-bottom: 2rem;
  }
  .btn::before {
    content: '';
    position: absolute;
    top: 50%;
    left: 50%;
    width: 0;
    height: 0;
    border-radius: 50%;
    background: rgba(255, 255, 255, 0.3);
    transform: translate(-50%, -50%);
    transition: width 0.6s, height 0.6s;
  }
  .btn:active::before {
    width: 300px;
    height: 300px;
  }
  .btn-primary {
    background: hsl(222.2 47.4% 11.2%);
    color: hsl(210 40% 98%);
    box-shadow: 0 1px 2px 0 rgb(0 0 0 / 0.05);
  }
  .btn-secondary {
    background: hsl(0 0% 100%);
    color: hsl(222.2 47.4% 11.2%);
    border: 1px solid hsl(0 0% 89.8%);
    box-shadow: 0 1px 2px 0 rgb(0 0 0 / 0.05);
  }
  .btn-outline {
    background: transparent;
    color: hsl(222.2 47.4% 11.2%);
    border: 1px solid hsl(0 0% 89.8%);
  }
  .btn-destructive {
    background: hsl(0 84.2% 60.2%);
    color: hsl(0 0% 98%);
  }
  .btn-full {
    width: 100%;
    margin-bottom: 0.5rem;
  }
  .input-group {
    margin-bottom: 1rem;
  }
  .input-group label {
    display: block;
    margin-bottom: 0.375rem;
    color: hsl(0 0% 3.9%);
    font-size: 0.875rem;
    font-weight: 500;
  }
  .canvas-container {
    flex: 1;
    display: flex;
    flex-direction: column;
    justify-content: center;
    align-items: center;
    padding: 3rem;
    background: linear-gradient(135deg, hsl(0 0% 97%) 0%, hsl(0 0% 95%) 100%);
    position: relative;
    overflow: auto;
  }
  .canvas-container::before {
    content: '';
    position: absolute;
    inset: 0;
    background-image:
      linear-gradient(hsl(0 0% 90% / 0.3) 1px, transparent 1px),
      linear-gradient(90deg, hsl(0 0% 90% / 0.3) 1px, transparent 1px);
    background-size: 20px 20px;
    pointer-events: none;
  }
  #labelCanvas {
    background: hsl(0 0% 100%);
    box-shadow: 0 1px 3px 0 rgb(0 0 0 / 0.1), 0 1px 2px -1px rgb(0 0 0 / 0.1);
    position: relative;
    border: 1px solid hsl(0 0% 89.8%);
    margin: auto;
  }
  .field {
    position: absolute;
    border: 1px solid transparent;
    cursor: move;
    padding: 0.25rem;
    background: transparent;
    user-select: none;
    transition: all 0.2s;
    outline: none;
  }
  .field:hover {
    background: hsl(210 40% 96.1% / 0.5);
  }
  .field.selected {
    border: 2px solid hsl(221.2 83.2% 53.3%);
    background: hsl(221.2 83.2% 53.3% / 0.08);
    box-shadow: 0 0 0 1px hsl(221.2 83.2% 53.3% / 0.2),
      0 4px 6px -1px rgb(0 0 0 / 0.1);
  }
  .field .resize-handle {
    position: absolute;
    width: 10px;
    height: 10px;
    background: hsl(0 0% 100%);
    border: 2px solid hsl(221.2 83.2% 53.3%);
    border-radius: 50%;
    right: -5px;
    bottom: -5px;
    cursor: nwse-resize;
    opacity: 0;
    transform: scale(0.8);
    transition: all 0.2s;
  }
  .field.selected .resize-handle {
    opacity: 1;
    transform: scale(1);
  }
  .field .delete-btn {
    position: absolute;
    top: -10px;
    right: -10px;
    width: 22px;
    height: 22px;
    background: hsl(0 84.2% 60.2%);
    color: hsl(0 0% 100%);
    border: 2px solid hsl(0 0% 100%);
    border-radius: 50%;
    cursor: pointer;
    font-size: 14px;
    font-weight: bold;
    display: none;
    align-items: center;
    justify-content: center;
    box-shadow: 0 2px 4px 0 rgb(0 0 0 / 0.15);
    opacity: 0;
    transform: scale(0.8);
    transition: all 0.2s;
  }
  .field .delete-btn:hover {
    background: hsl(0 84.2% 50.2%);
    transform: scale(1.1);
  }
  .field.selected .delete-btn {
    display: flex;
    opacity: 1;
    transform: scale(1);
  }
  .field .field-badge {
    position: absolute;
    top: -8px;
    left: -8px;
    background: hsl(221.2 83.2% 53.3%);
    color: hsl(0 0% 100%);
    font-size: 10px;
    font-weight: 600;
    padding: 2px 6px;
    border-radius: 4px;
    opacity: 0;
    transform: translateY(-2px);
    transition: all 0.2s;
    pointer-events: none;
    box-shadow: 0 2px 4px 0 rgb(0 0 0 / 0.15);
  }
  .field.selected .field-badge {
    opacity: 1;
    transform: translateY(0);
  }
  .field-content {
    pointer-events: none;
    overflow: hidden;
    width: 100%;
    height: 100%;
  }
  .field-content img {
    width: 100%;
    height: 100%;
    object-fit: contain;
  }
  .field-content svg {
    width: 100%;
    height: 100%;
  }
  .file-upload { display: none; }
  
  /* Tags */
  .tag-selector {
    border: 1px solid hsl(0 0% 89.8%);
    border-radius: 0.375rem;
    background: hsl(0 0% 100%);
    min-height: 40px;
    padding: 0.25rem;
    position: relative;
  }
  .selected-tags {
    display: flex;
    flex-wrap: wrap;
    gap: 0.25rem;
    margin-bottom: 0.25rem;
  }
  .selected-tag {
    display: inline-flex;
    align-items: center;
    background: hsl(221.2 83.2% 53.3%);
    color: white;
    font-size: 0.75rem;
    font-weight: 500;
    padding: 0.25rem 0.5rem;
    border-radius: 9999px;
    gap: 0.25rem;
  }
  .remove-tag {
    background: none;
    border: none;
    color: white;
    cursor: pointer;
    font-size: 0.875rem;
    font-weight: bold;
    padding: 0;
    width: 16px;
    height: 16px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
  }
  .tag-input-container {
    position: relative;
  }
  .tag-dropdown {
    position: absolute;
    top: 100%;
    left: 0;
    right: 0;
    background: white;
    border: 1px solid hsl(0 0% 89.8%);
    border-radius: 0.375rem;
    box-shadow: 0 4px 6px -1px rgb(0 0 0 / 0.1);
    max-height: 200px;
    overflow-y: auto;
    z-index: 1000;
    display: none;
  }
  .tag-dropdown.show {
    display: block;
  }
  .tag-option {
    padding: 0.5rem 0.75rem;
    cursor: pointer;
    border-bottom: 1px solid hsl(0 0% 95%);
  }
  .tag-option:last-child {
    border-bottom: none;
  }
  .tag-option.selected {
    background: hsl(221.2 83.2% 53.3% / 0.1);
    color: hsl(221.2 83.2% 53.3%);
  }
  .tag-option-name {
    font-weight: 500;
  }
  .tag-option-value {
    font-size: 0.75rem;
    color: hsl(0 0% 45%);
    margin-top: 0.125rem;
  }
  
  /* Botones alineación / toggle */
  .btn-align,
  .btn-toggle {
    flex: 1;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 0.5rem;
    border: 1px solid hsl(0 0% 89.8%);
    background: hsl(0 0% 100%);
    cursor: pointer;
    border-radius: 0.375rem;
    transition: all 0.2s;
  }
  .btn-align:hover,
  .btn-toggle:hover {
    background: hsl(0 0% 96.1%);
    border-color: hsl(221.2 83.2% 53.3%);
  }
  .btn-align.active,
  .btn-toggle.active {
    background: hsl(221.2 83.2% 53.3%);
    border-color: hsl(221.2 83.2% 53.3%);
    color: white;
  }
  
  /* Plantillas */
  .template-card {
    border: 1px solid hsl(0 0% 89.8%);
    border-radius: 0.375rem;
    padding: 0.75rem;
    margin-bottom: 0.5rem;
    background: hsl(0 0% 100%);
    display: flex;
    justify-content: space-between;
    align-items: center;
    cursor: pointer;
    position: relative;
  }
  .template-card.default {
    background: hsl(142.1 76.2% 36.3% / 0.05);
  }
  .template-name {
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      width: calc(100% - 86px);
  }

  .template-text {
      min-width: 0;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
      max-width: 140px;
  }

  .default-badge {
      flex: 0 0 auto;
      white-space: nowrap;
  }

  .template-actions {
    display: flex;
    gap: 0.25rem;
    width: 86px;
    flex-shrink: 0;
  }
  .btn-icon {
    border-radius: 0.375rem;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    font-size: 14px;
  }
  .btn-icon.default {
    color: hsl(142.1 76.2% 36.3%);
  }
  .btn-icon.default.default {
    color: hsl(142.1 76.2% 36.3%);
  }
  
  /* Propiedades campo */
  .field-properties-section .input-group {
    margin-bottom: 0.75rem;
  }
  .field-properties-section .input-group label {
    margin-bottom: 0.25rem;
    font-weight: 500;
    color: #555;
    font-size: 0.9rem;
  }
  
  /* Print */
  @media print {
    .sidebar,
    .right-sidebar,
    .header {
      display: none !important;
    }
    .canvas-container {
      padding: 0;
      background: white;
    }
    #labelCanvas {
      box-shadow: none;
      border: none;
    }
    .field {
      border: none !important;
      background: transparent !important;
    }
    .resize-handle,
    .delete-btn {
      display: none !important;
    }
  }
  `,g=`
    body {
        background-color: #000;
        color: #fff;
        font-family: Arial, sans-serif;
    }

    h1 {
        font-size: 2.5rem;
        margin-bottom: 1rem;
    }

    p {
        font-size: 1rem;
        color: #bbb;
    }
    .content-logo {
        display: flex;
        justify-content: center;
        align-items: center;
        margin-bottom: 1rem;
    }

    .category-grid {
        display: grid;
        grid-template-columns: repeat(2, 1fr); 
        gap: 2rem;
    }

    .category-section {
        background-color: #fff;
        padding: 1.5rem;
        border-radius: 8px;
    }

    .category-title-list {
        font-size: 1.8rem;
        margin-bottom: 1rem;
        text-transform: uppercase;
        font-weight: bold;
        text-align: center;
        color: #15616D;
        position: relative;
        font-family: 'Poppins', sans-serif;
    }


    .menu-list {
        display: flex;
        flex-direction: column;
        gap: 0.5rem;
    }

    .item {
        display: flex;
        align-items: center;
        justify-content: space-between;
        position: relative;
    }

    .nombre {
        flex-grow: 1;
        position: relative;
        z-index: 1;
        padding-right: 5px;
        background-color: #fff;
        color: #001524;
    }

    .relleno::after {
        content: "";
        position: absolute;
        top: 50%;
        left: 0;
        width: 100%;
        height: 1px;
        background-image: linear-gradient(to right, #000 0%, #ddd 50%, transparent 50%);
        background-size: 4px 1px;
        background-repeat: repeat-x;
        transform: translateY(-50%); 
        z-index: 0;
    }

    .precio {
        white-space: nowrap;
        z-index: 1;
        padding-left: 5px;
        background-color: #fff;
        color:#001524;
    }


    .title {
        display: inline-grid;
        color: #15616D;
    }

    .title::before,
    .title::after {
        content: '';
        height: 2px;
        background-color: white;
        margin: 10px;
    }

    .sub-title {
        font-size: 1.5rem;
        color: #15616D;
    }

    /* Versión responsive para móviles */
    @media (max-width: 768px) {
        .category-grid {
            grid-template-columns: 1fr; /* Una sola columna en pantallas pequeñas */
        }

        .menu-item .product-name,
        .menu-item .price {
            font-size: 1rem; /* Reducir tamaño de texto en móviles */
        }

        .category-title-list {
            font-size: 1.5rem; /* Reducir tamaño del título de categoría */
        }
    }
`,h=["/porto-ecommerce/assets/css/bootstrap.min.css","/porto-ecommerce/assets/css/style.min.css","/porto-ecommerce/assets/css/custom.css","/porto-ecommerce/assets/css/rating.css","/porto-ecommerce/assets/font-awesome/css/fontawesome-all.min.css","/porto-light/css/styles_orders.css"];async function d(e){var t;const n=await window.parent.fetch(e,{credentials:"omit",redirect:"error"});if(!n.ok||(t=n.headers.get("Content-Type"))!=null&&t.includes("text/html"))throw Error("Recurso público no disponible");return n.text()}async function l(e){const n=await d(e),t=new URL(e,location.origin);return n.replace(/@import\s+url\([^)]+\)\s*;/gi,"").replace(/url\((['"]?)([^)'"]+)\1\)/gi,(o,r,i)=>{if(i.startsWith("data:")||i.startsWith("#"))return o;const s=new URL(i,t);return s.origin===location.origin?'url("'+s.href+'")':"none"})}async function z(e){if(e==="menu"){const n=await Promise.all(h.map(l));return{styles:[g,...n].join(`
`)}}if(e==="editor"){const[n,t,o]=await Promise.all([a(()=>import("./html2canvas.esm-e0a7d97b.js"),[]),a(()=>import("./jspdf.es.min-ea5387a5.js").then(r=>r.j),["assets/jspdf.es.min-ea5387a5.js","assets/app-fbee3d97.js","assets/vue-clipboard-3b907117.js","assets/vue.esm-340a2d96.js","assets/index-e849b4f5.js","assets/index-3744837a.js","assets/index-fd3e0cf7.css","assets/vue-clipboard-4f578f38.css","assets/_plugin-vue2_normalizer-2bbd088e.js","assets/price-display-09d77234.js","assets/exchange-rate-math-a124663b.js","assets/app-0e12b9f2.css"]),a(()=>import("./JsBarcode-4ab49a24.js").then(r=>r.J),["assets/JsBarcode-4ab49a24.js","assets/index-e849b4f5.js"])]);window.html2canvas=n.default,window.jspdf=t,window.JsBarcode=o.default}if(e==="mobile"){const n=location.origin,[t,o]=await Promise.all([d("/liveapp/assets/cd174bd79d34f661ab10.main.js"),l("/liveapp/assets/styles.css")]);return{html:`<!doctype html><meta charset="utf-8">
            <meta http-equiv="Content-Security-Policy" content="default-src 'none'; script-src ${n} 'unsafe-inline' 'unsafe-eval'; style-src ${n} 'unsafe-inline'; connect-src ${n}; img-src ${n} data:; font-src ${n} data:; form-action 'none'; base-uri 'none'">
            <style>${o.replace(/<\/style/gi,"<\\/style")}</style>
            <div id="app"></div>
            <script>
                for (const key of ['localStorage','sessionStorage']) {
                    const store = Object.create(null)
                    Object.defineProperties(store, {
                        getItem: {value: name => store[name] ?? null},
                        setItem: {value: (name, value) => { store[name] = String(value) }},
                        removeItem: {value: name => { delete store[name] }},
                        clear: {value: () => Object.keys(store).forEach(name => delete store[name])}
                    })
                    Object.defineProperty(window, key, { value: store })
                }
                // Framework7 tests for API presence, but a sandboxed frame cannot register a worker.
                delete Navigator.prototype.serviceWorker
                // The original Vue 2 application assumes HTTPS and includes a demo host.
                // Its login stays a separate login, limited to the current local company.
                const tenant = new URL('${n}')
                localStorage.api_url = tenant.host
                const bindCompany = () => {
                    let el = document.querySelector('#demo-form')
                    while (el && typeof el.__vue__?.setStorageApiUrl !== 'function') el = el.parentElement
                    const form = el?.__vue__
                    if (!form || form.sabCompany) return
                    form.sabCompany = true
                    form.internet_protocol = tenant.protocol + '//'
                    form.url = tenant.host
                    form.email = ''
                    form.password = ''
                    form.$nextTick(() => {
                        for (const input of el.querySelectorAll('input')) {
                            if (input.value === tenant.host) input.readOnly = true
                        }
                    })
                }
                new MutationObserver(bindCompany).observe(document.body, { childList: true, subtree: true })
            <\/script>
            <script>${t.replace(/<\/script/gi,"<\\/script")}<\/script>`,styles:""}}return{styles:{web:c,detail:p,editor:m}[e]}}export{z as prepareLayout};
