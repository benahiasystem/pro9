// Las pestañas vuelven a consultar al servidor. El aviso no incluye importes ni datos comerciales.
const paymentPath = /^\/(document_payments|sale_note_payments|purchase-payments|expense-payments|loan-payments)(?:\/(\d+))?$/

export function isPaymentChange(response) {
    if (response.data?.success !== true) return false
    const {url, method} = response.config || {}
    const match = paymentPath.exec(url)
    return !!match && method === (match[2] ? 'delete' : 'post')
}

// Una edición o una nota de crédito también puede cambiar una deuda anterior.
// La condición de pago y el saldo definitivo los determina el servidor.
export function isDocumentChange(response) {
    if (response.data?.success !== true) return false
    const {url, method} = response.config || {}
    if (method === 'get') return /^\/purchases\/(anular|delete)\/\d+$/.test(url)
    if (method === 'delete') return /^\/documents\/delete_document\/\d+$/.test(url)
    if (method !== 'post') return false
    if (/^\/documents\/\d+\/(annul|query-annulment-hka|complete-annulment)$/.test(url)) {
        return response.data.fiscal_emission?.annulment?.status === 'completed'
    }
    return /^\/(documents|documents\/\d+\/update|sale-notes|sale-notes\/anulate\/\d+|purchases|purchases\/update)$/.test(url)
}

export function syncOutstanding(http, hub, userId) {
    if (!userId) return
    const key = 'sab.outstanding.' + userId
    const tab = Math.random().toString(36).slice(2)
    let sequence = 0
    let lastPublished
    let current
    let channel

    function send(message) {
        try {
            if (channel) channel.postMessage(message)
            else {
                localStorage.setItem(key, JSON.stringify(message))
                localStorage.removeItem(key)
            }
        } catch (error) {
            console.warn('No se pudo sincronizar el saldo entre pestañas', error)
        }
    }

    // Cada vista prepara su respuesta y conserva los valores visibles hasta la publicación.
    function prepare(id, origin, collection) {
        if (current) current.finish(false)
        let release
        const published = new Promise(resolve => { release = resolve })
        const waiting = new Set()
        let collecting = true
        let pending = 0
        let timer
        const round = current = {
            id, waiting, origin,
            finish(apply) {
                clearTimeout(timer)
                if (current === round) current = null
                release(apply)
            },
            publish() {
                if (current !== round || collecting || pending || waiting.size) return
                lastPublished = id
                send({type:'publish', id})
                round.finish(true)
            }
        }
        // Una pestaña suspendida, cerrada o que navega no debe bloquear al resto.
        timer = setTimeout(() => round.finish(true), 30000)
        function register() {
            pending++
            let done = false
            return () => {
                if (done) return published
                done = true
                pending--
                if (current === round && !pending && !collecting) {
                    if (origin) round.publish()
                    else send({type:'ready', id, tab})
                }
                return published
            }
        }
        hub.$emit('outstandingChanged', register, collection)
        if (!origin && pending) send({type:'join', id, tab})
        if (origin) {
            send({type:'prepare', id, collection})
            // Dar tiempo a que se anuncien las vistas abiertas, incluso con respuestas en caché.
            setTimeout(() => {
                collecting = false
                round.publish()
            }, 180)
        } else {
            collecting = false
            if (!pending) round.finish(true)
        }
    }

    function receive(message) {
        if (message?.type === 'prepare') return prepare(message.id, false, message.collection)
        // Una pestaña ocupada puede anunciarse después de la primera publicación.
        if (message?.type === 'join' && message.id === lastPublished) {
            send({type:'publish', id:message.id})
            return
        }
        if (!current || current.id !== message?.id) return
        if (message.type === 'publish') current.finish(true)
        else if (message.type === 'join') current.waiting.add(message.tab)
        else if (message.type === 'ready') {
            current.waiting.delete(message.tab)
            current.publish()
        }
    }

    if (typeof BroadcastChannel === 'function') {
        channel = new BroadcastChannel(key)
        channel.onmessage = event => receive(event.data)
    } else {
        window.addEventListener('storage', event => {
            if (event.key === key && event.newValue) receive(JSON.parse(event.newValue))
        })
    }

    window.addEventListener('pagehide', () => {
        if (!current) return
        // Al salir de un formulario, liberar las consultas de las pestañas restantes.
        if (current.origin) send({type:'publish', id:current.id})
        else send({type:'ready', id:current.id, tab})
        current.finish(false)
    })

    http.interceptors.response.use(response => {
        if (isPaymentChange(response) || isDocumentChange(response)) {
            const collection = /^\/(document_payments|sale_note_payments)(?:\/|$)/.test(response.config.url)
            prepare(tab + '.' + (++sequence), true, collection)
        }
        return response
    })
}
