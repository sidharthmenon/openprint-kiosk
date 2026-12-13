import './app.css'
import Alpine from '@alpinejs/csp'
import { invoke } from '@tauri-apps/api/core'
import { listen } from '@tauri-apps/api/event'

const READINESS_TEXT = {
    printer: 'Add a printer: open Printers and press Rescan.',
    pricing: 'Prices are not set yet. Ask the platform admin to set them.',
    payments: 'Online payments are not set up yet. Ask the platform admin.',
}

const PAYMENT_LABELS = { online: 'Online', counter: 'Counter', free: 'Free' }

const STATE_BADGE = {
    awaiting_payment: 'bg-amber-100 text-amber-800',
    ready: 'bg-sky-100 text-sky-800',
    started: 'bg-indigo-100 text-indigo-800',
    printing: 'bg-indigo-100 text-indigo-800',
    printed: 'bg-emerald-100 text-emerald-800',
    failed: 'bg-red-100 text-red-800',
    missing: 'bg-red-100 text-red-800',
    cancelled: 'bg-zinc-100 text-zinc-600',
    paid: 'bg-sky-100 text-sky-800',
    completed: 'bg-emerald-100 text-emerald-800',
}

const api = (method, path, body = null) => invoke('api', { method, path, body })

Alpine.data('agent', () => ({
    info: { paired: false, online: true, liveProgress: true, shop: null, version: '' },
    view: 'dashboard',
    code: '',
    pairing: false,
    pairError: '',
    notice: '',
    error: '',
    orders: [],
    totals: { orders: 0, amountPaise: 0, pages: 0 },
    readiness: { ready: true, missing: [] },
    ledger: {},
    progress: {},
    printers: [],
    osPrinters: [],
    scanning: false,
    confirmSignOut: false,
    confirmCancel: null,
    busy: false,

    async init() {
        this.info = await invoke('get_app_info')
        listen('agent-event', (e) => this.onAgentEvent(e.payload))
        listen('signed-out', (e) => this.onSignedOut(e.payload))
        listen('status', (e) => { this.info.online = e.payload.online })
        listen('refresh', () => this.refresh())
        if (this.info.paired) this.refresh()
    },

    async run(task) {
        this.error = ''
        try {
            return await task()
        } catch (message) {
            this.error = String(message)
        }
    },

    async refresh() {
        if (!this.info.paired) return
        await this.run(async () => {
            const [orders, readiness, shop, ledger] = await Promise.all([
                api('GET', 'agent/orders'),
                api('GET', 'agent/readiness'),
                api('GET', 'agent/shop'),
                invoke('get_ledger'),
            ])
            this.orders = orders.orders
            this.totals = orders.totals
            this.readiness = readiness
            this.info.shop = shop
            this.ledger = ledger
            this.info = { ...this.info, ...(await invoke('get_app_info')) }
        })
    },

    onAgentEvent(event) {
        if (event.type === 'progress') {
            this.progress[event.docId] = { pagesPrinted: event.pagesPrinted, totalPages: event.totalPages }
            return
        }
        this.refresh()
    },

    onSignedOut(payload) {
        this.info = { ...this.info, paired: false, shop: null }
        this.notice = payload.reason || ''
        this.orders = []
        this.confirmSignOut = false
    },

    // Pairing
    async pair() {
        this.pairing = true
        this.pairError = ''
        try {
            this.info.shop = await invoke('pair', { code: this.code })
            this.info.paired = true
            this.code = ''
            this.notice = ''
            this.view = 'dashboard'
            this.refresh()
        } catch (message) {
            this.pairError = String(message)
        } finally {
            this.pairing = false
        }
    },

    async signOut() {
        this.busy = true
        await this.run(() => invoke('sign_out'))
        this.busy = false
    },

    // Dashboard
    async setOpen(open) {
        await this.run(async () => {
            await api('POST', 'agent/open', { open })
            this.info.shop.open = open
        })
    },

    async markPaid(order) {
        await this.run(() => api('POST', `agent/orders/${order.orderId}/paid`))
        this.refresh()
    },

    async cancelOrder(order) {
        if (this.confirmCancel !== order.orderId) {
            this.confirmCancel = order.orderId
            return
        }
        this.confirmCancel = null
        await this.run(() => api('POST', `agent/orders/${order.orderId}/cancel`))
        this.refresh()
    },

    async retry(doc) {
        await this.run(() => invoke('retry_document', { docId: doc.docId }))
        this.refresh()
    },

    // Printers
    async showPrinters() {
        this.view = 'printers'
        await this.loadPrinters()
    },

    async loadPrinters() {
        await this.run(async () => { this.printers = await api('GET', 'agent/printers') })
    },

    async rescan() {
        this.scanning = true
        await this.run(async () => {
            this.osPrinters = await invoke('rescan_printers')
            await this.loadPrinters()
            this.readiness = await api('GET', 'agent/readiness')
        })
        this.scanning = false
    },

    async toggle(printer, field) {
        await this.run(async () => {
            const updated = await api('PATCH', `agent/printers/${printer.printerId}`, { [field]: !printer[field] })
            Object.assign(printer, updated)
        })
    },

    printerStatus(printer) {
        if (!printer.seen) return 'Not found on this PC'
        const os = this.osPrinters.find((p) => p.name === printer.name)
        return os ? os.statusText : 'Press Rescan for live status'
    },

    // Shop & QR
    open(url) {
        this.run(() => invoke('open_external', { url }))
    },

    openLogs() {
        this.run(() => invoke('open_logs_folder'))
    },

    // The pairing screen has no error bar, so a failure shows under the code box.
    openSettings() {
        invoke('open_settings_folder').catch((message) => (this.pairError = String(message)))
    },

    // Formatting helpers for the template
    money(paise) {
        return '₹' + ((paise || 0) / 100).toFixed(2)
    },

    badge(state) {
        return STATE_BADGE[state] || 'bg-zinc-100 text-zinc-600'
    },

    label(state) {
        return (state || '').replace('_', ' ')
    },

    readinessText(key) {
        return READINESS_TEXT[key] || key
    },

    paymentLabel(order) {
        return PAYMENT_LABELS[order.paymentMethod] || ''
    },

    docProgress(doc) {
        const live = this.progress[doc.docId]
        const printed = live ? live.pagesPrinted : doc.pagesPrinted
        const total = live ? live.totalPages : doc.totalPages
        if (doc.state === 'printed') return `${doc.printedPages ?? total ?? ''} pages`
        return total ? `${printed || 0} of ${total}` : ''
    },

    docSettings(doc) {
        const parts = [doc.color === 'bw' ? 'B&W' : 'Colour', doc.sides === 'double' ? 'double-sided' : 'single-sided', `${doc.copies} ×`]
        if (doc.pageRange) parts.push(`pages ${doc.pageRange}`)
        return parts.join(' · ')
    },

    canRetry(doc) {
        const entry = this.ledger[doc.docId]
        return doc.state === 'failed' || (entry && entry.state === 'failed')
    },

    isOpenOrder(order) {
        return order.status === 'awaiting_payment' || order.status === 'paid'
    },

    time(iso) {
        return iso ? new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : ''
    },
}))

Alpine.start()
