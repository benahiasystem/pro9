export function company(value) {
    const label = value.trim().toLowerCase()
    if (['www', 'admin', 'api', 'mail'].includes(label)) return ''
    return /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/.test(label) ? label : ''
}

export function companySuffix(host) {
    if (host === 'sab19.localhost' || host.endsWith('.sab19.localhost')) return '.sab19.localhost'
    return host.endsWith('.localhost') || host === 'localhost' ? '.localhost' : '.benahia.com'
}

export function currentCompany(host) {
    const suffix = companySuffix(host)
    return host.endsWith(suffix) ? company(host.slice(0, -suffix.length)) : ''
}
