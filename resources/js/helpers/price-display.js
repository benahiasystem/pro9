import { exactAmount } from './exchange-rate-math'

export function priceDisplayDecimals() {
    const value = typeof document === 'undefined'
        ? undefined
        : document.querySelector('meta[name="sab-price-display-decimals"]')?.content

    return /^(?:[2-9]|10)$/.test(value) ? Number(value) : 2
}

export function formatDisplayPrice(record, field, options = {}) {
    const value = field ? record?.[field] : record
    const amount = field ? record?.calculation_snapshot?.values?.[field] ?? value : value
    if (amount == null || amount === '') return value ?? ''

    // Some legacy list resources include the currency symbol in the price string.
    const decorated = typeof amount === 'string'
        ? /^([^\d-]+)(-?[\d,]+(?:\.\d+)?)$/.exec(amount)
        : null

    try {
        const exact = exactAmount(decorated ? decorated[2].replace(/,/g, '') : amount)
        const [integer, fraction] = exact.final(options.decimals ?? priceDisplayDecimals()).split('.')
        const grouped = options.group
            ? integer.replace(/\B(?=(\d{3})+(?!\d))/g, options.group)
            : integer
        return (decorated?.[1] ?? '') + grouped + (options.separator ?? '.') + fraction
    } catch (_) {
        return value
    }
}
