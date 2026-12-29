import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue2'
import { createHash } from 'node:crypto'
import { readFileSync, writeFileSync } from 'node:fs'
import { resolve } from 'node:path'

const root = resolve(__dirname, 'resources/js/sab-pwa')
const hash = data => createHash('sha256').update(data).digest('base64')

export default defineConfig({
    root,
    resolve: { alias: { '@mixins': resolve(__dirname, 'resources/js/mixins') } },
    base: '/sab-pwa/',
    publicDir: 'static',
    build: { outDir: resolve(__dirname, 'public/sab-pwa'), emptyOutDir: true },
    plugins: [
        vue({ template: { transformAssetUrls: { includeAbsolute: false } } }),
        {
            name: 'sab-pwa-public-assets',
            writeBundle({ dir }, bundle) {
                const paths = ['index.html', 'frame.html', 'manifest.webmanifest', 'icon-192.png', 'icon-512.png',
                    ...Object.keys(bundle).filter(file => /^assets\/[\w.-]+\.(js|css|woff|ttf)$/.test(file))]
                const assets = Object.fromEntries(paths.map(file => [
                    '/sab-pwa/' + file, 'sha256-' + hash(readFileSync(resolve(dir, file))),
                ]))
                // The web build owns the original Vue chunks. Download them on first use only.
                const web = resolve(process.env.SAB_TEST_WEB_BUILD || resolve(__dirname, 'public/build'))
                const manifest = JSON.parse(readFileSync(resolve(web, 'manifest.json'), 'utf8'))
                const files = new Set(Object.values(manifest).flatMap(entry => [entry.file, ...(entry.css || []), ...(entry.assets || [])]))
                const modules = Object.fromEntries([...files].filter(file =>
                    /^assets\/[a-zA-Z0-9_.-]+-[a-f0-9]{8,}\.(js|css|woff2?|ttf)$/.test(file)
                ).map(file => ['/build/' + file, 'sha256-' + hash(readFileSync(resolve(web, file)))]))
                // Explicit public dependencies of the original standalone screens, never tenant URLs.
                for (const file of [
                    'css/pos.css', 'liveapp/assets/styles.css', 'liveapp/assets/cd174bd79d34f661ab10.main.js',
                    'porto-ecommerce/assets/css/bootstrap.min.css', 'porto-ecommerce/assets/css/style.min.css',
                    'porto-ecommerce/assets/css/custom.css', 'porto-ecommerce/assets/css/rating.css',
                    'porto-ecommerce/assets/font-awesome/css/fontawesome-all.min.css', 'porto-light/css/styles_orders.css',
                ]) {
                    modules['/' + file] = 'sha256-' + hash(readFileSync(resolve(__dirname, 'public', file)))
                }
                const worker = readFileSync(resolve(root, 'worker.js'), 'utf8')
                writeFileSync(resolve(dir, 'sw.js'), worker
                    .replace('__VERSION__', hash(worker + JSON.stringify(assets) + JSON.stringify(modules)))
                    .replace('__ASSETS__', JSON.stringify(assets))
                    .replace('__MODULES__', JSON.stringify(modules)))
            },
        },
    ],
})
