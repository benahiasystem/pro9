import Vue from 'vue'
import { coerceSize, defaultLayout, typeById, typesForSource } from './registry'

const LS_KEY = 'dashboard_widgets_layout_v1'

/**
 * Estado compartido del dashboard de widgets (Vue.observable, Vue 2.6).
 * Persistencia: localStorage como cache; el backend por usuario entra en
 * la fase de persistencia (GET/PUT /dashboard/widgets/layout).
 */
const state = Vue.observable({
  ready: false,
  catalog: { modules: [], sources: [] },
  layout: [],
  datasets: {},
  loading: {},
  editMode: false,
  modalOpen: false,
  filters: {},
})

function http() {
  return Vue.prototype.$http
}

export function dataKey(widget) {
  return widget.source + '|' + JSON.stringify(widget.options || {})
}

function sourceByKey(key) {
  return state.catalog.sources.find(s => s.key === key) || null
}

function sanitizeLayout(rawLayout) {
  if (!Array.isArray(rawLayout)) return []

  return rawLayout.filter(w => {
    if (!w || !w.id || !w.source || !w.type) return false
    const source = sourceByKey(w.source)
    if (!source) return false
    if (w.type === 'custom' && !source.custom_component) return false
    if (w.type !== 'custom' && !typeById(w.type)) return false
    return typesForSource(source).some(t => t.id === w.type)
  }).map(w => ({
    id: String(w.id),
    source: w.source,
    type: w.type,
    size: w.size || 'm',
    cols: w.cols || undefined,
    rows: w.rows || undefined,
    options: w.options || {},
  }))
}

// ######## INICIO CALCULOS EXACTOS SAB ########
let initVersion = 0
let filterVersion = 0
let requestVersion = 0
const latestByKey = Object.create(null)
let persistTimer = null

function persistLocal() {
  try {
    localStorage.setItem(LS_KEY, JSON.stringify(state.layout))
  } catch (e) { /* storage lleno o bloqueado: se ignora */ }
  persistRemoteDebounced()
}

/** Guarda en backend con debounce; el server re-valida contra el catálogo. */
function persistRemoteDebounced() {
  if (persistTimer) clearTimeout(persistTimer)
  persistTimer = setTimeout(() => {
    persistTimer = null
    http().put('/dashboard/widgets/layout', { layout: state.layout }).catch(() => {})
  }, 800)
}

function loadLocal() {
  try {
    const raw = localStorage.getItem(LS_KEY)
    if (raw) return sanitizeLayout(JSON.parse(raw))
  } catch (e) { /* json corrupto: se descarta */ }
  return []
}

// Una cobranza solo modifica la cartera, los medios de pago y los desgloses de ventas.
const collectionSources = new Set([
  'finanzas.por_cobrar', 'finanzas.deudores', 'finanzas.medios_pago', 'finanzas.balance',
  'ventas.comprobantes', 'ventas.notas_venta', 'ventas.totales',
])

function afterPaint() {
  // Las pestañas en segundo plano pueden suspender requestAnimationFrame.
  if (typeof requestAnimationFrame !== 'function' || document.hidden) {
    return new Promise(resolve => setTimeout(resolve, 0))
  }
  return new Promise(resolve => {
    const fallback = setTimeout(resolve, 100)
    requestAnimationFrame(() => {
      clearTimeout(fallback)
      setTimeout(resolve, 0)
    })
  })
}

async function fetchDatasets(widgets, ready) {
  const version = filterVersion
  const request = ++requestVersion
  const filters = JSON.parse(JSON.stringify(state.filters))
  const pending = []
  const seen = {}

  widgets.forEach(widget => {
    const key = dataKey(widget)
    if (seen[key]) return
    seen[key] = true
    pending.push({ key, source: widget.source, options: JSON.parse(JSON.stringify(widget.options || {})) })
    latestByKey[key] = request
    if (!ready) Vue.set(state.loading, key, true)
  })

  if (!pending.length) {
    if (ready) ready()
    return
  }

  try {
    const response = await http().post('/dashboard/widgets/data', {
      widgets: pending.map(p => ({ key: p.key, source: p.source, options: p.options })),
      filters,
    })

    if (version !== filterVersion) {
      if (ready) ready()
      return
    }
    const data = response.data.data || {}
    const balances = []
    const other = []
    for (const p of pending) {
      if (latestByKey[p.key] !== request) continue
      const next = data[p.key] || { error: 'empty' }
      // Comparar antes de avisar a las demás pestañas, sin redondear los valores.
      if (ready && JSON.stringify(state.datasets[p.key]) === JSON.stringify(next)) continue
      const target = !ready || p.source === 'finanzas.por_cobrar' || p.source === 'finanzas.deudores'
        ? balances : other
      target.push({ key: p.key, next })
    }
    if (ready && !await ready()) return
    const apply = ({ key, next }) => {
      if (version === filterVersion && latestByKey[key] === request) Vue.set(state.datasets, key, next)
    }
    balances.forEach(apply)
    // Dejar que el navegador pinte los saldos antes de actualizar ApexCharts.
    for (const chart of other) {
      await afterPaint()
      apply(chart)
    }
  } catch (e) {
    if (ready && !await ready()) return
    if (version === filterVersion) pending.forEach(p => {
      if (latestByKey[p.key] === request) Vue.set(state.datasets, p.key, { error: 'request_failed' })
    })
  } finally {
    if (version === filterVersion) pending.forEach(p => {
      if (latestByKey[p.key] === request) Vue.set(state.loading, p.key, false)
    })
  }
}

export const widgetStore = {
  state,

  async init(filters) {
    const version = ++initVersion
    filterVersion++
    state.ready = false
    state.datasets = {}
    state.loading = {}
    state.filters = Object.assign({}, filters)

    state.layout = []
    const [response, saved] = await Promise.all([
      http().get('/dashboard/widgets/catalog'),
      http().get('/dashboard/widgets/layout').catch(() => null),
    ])
    if (version !== initVersion) return
    state.catalog = response.data

    // Prioridad: layout del usuario (backend) > cache local > réplica por defecto.
    let layout = sanitizeLayout(saved && saved.data && saved.data.layout)
    if (!layout.length) layout = loadLocal()
    state.layout = layout.length ? layout : defaultLayout(state.catalog.sources)
    state.ready = true

    await this.refresh()
  },

  async setFilters(filters) {
    filterVersion++
    state.filters = Object.assign({}, filters)
    state.datasets = {}
    state.loading = {}
    await this.refresh()
  },

  async refresh(ready, collection = false) {
    const widgets = collection ? state.layout.filter(widget => collectionSources.has(widget.source)) : state.layout
    await fetchDatasets(widgets, ready)
  },

  source(key) {
    return sourceByKey(key)
  },

  dataset(widget) {
    return state.datasets[dataKey(widget)] || null
  },

  isLoading(widget) {
    return !!state.loading[dataKey(widget)]
  },

  toggleEdit() {
    const wasEditing = state.editMode
    state.editMode = !state.editMode
    if (wasEditing) persistLocal()
  },

  openModal() {
    state.modalOpen = true
  },

  closeModal() {
    state.modalOpen = false
  },

  moveWidget(fromIndex, toIndex) {
    if (fromIndex === null || toIndex === null || fromIndex === toIndex) return
    const layout = state.layout.slice()
    const [item] = layout.splice(fromIndex, 1)
    layout.splice(toIndex, 0, item)
    state.layout = layout
    persistLocal()
  },

  removeWidget(id) {
    state.layout = state.layout.filter(w => w.id !== id)
    persistLocal()
  },

  setType(id, typeId) {
    state.layout = state.layout.map(w => {
      if (w.id !== id) return w
      return Object.assign({}, w, {
        type: typeId,
        size: typeId === 'custom' ? w.size : coerceSize(typeId, w.size),
        cols: undefined,
        rows: undefined,
      })
    })
    persistLocal()
  },

  cycleSize(id) {
    state.layout = state.layout.map(w => {
      if (w.id !== id) return w
      const sizes = typeById(w.type).sizes
      const current = sizes.indexOf(w.size)
      return Object.assign({}, w, { size: sizes[(current + 1) % sizes.length], cols: undefined, rows: undefined })
    })
    persistLocal()
  },

  resizeWidget(id, cols, rows) {
    state.layout = state.layout.map(w => {
      return w.id === id ? Object.assign({}, w, { cols, rows }) : w
    })
  },

  persist() {
    persistLocal()
  },

  async addWidget(widget) {
    const id = 'w' + Date.now().toString(36) + Math.random().toString(36).slice(2, 6)
    const entry = Object.assign({ id, options: {} }, widget)
    state.layout = state.layout.concat([entry])
    persistLocal()
    await fetchDatasets([entry])
    return entry
  },

  async resetLayout() {
    state.layout = defaultLayout(state.catalog.sources)
    persistLocal()
    await this.refresh()
  },

  /** Dataset puntual para el preview del modal (no toca el layout). */
  async preview(source, options) {
    const widget = { source, options: options || {} }
    await fetchDatasets([widget])
    return this.dataset(widget)
  },
}

// ######## FIN CALCULOS EXACTOS SAB ########
