import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue2';
import laravel from 'laravel-vite-plugin';
import path from 'path';
import fs from 'node:fs';
import { createHash } from 'node:crypto';


export default defineConfig({
  server: {
    host: '127.0.0.1',
    port: 5173,
    cors: true,
    origin: process.env.APP_URL,
    strictPort: true,
  },
  plugins: [
    {
      name: 'sab-module-css-order',
      apply: 'build',
      async generateBundle(_, bundle) {
        // Follow the same dependency-first cascade as Vite's lazy importer. Reuse the Vue registry.
        const registry = path.resolve(__dirname, 'resources/js/tenant-components.js');
        const source = fs.readFileSync(registry, 'utf8');
        const entries = Object.values(bundle).filter(entry => entry.type === 'chunk');
        const bySource = new Map(entries.map(chunk => [chunk.facadeModuleId, chunk]));
        const styles = {};
        for (const [, tag, specifier] of source.matchAll(/Vue\.component\(['"]([\w-]+)['"],\s*\(\)\s*=>\s*import\(['"]([^'"]+)['"]\)/g)) {
          const target = await this.resolve(specifier, registry, { skipSelf: true });
          const chunk = bySource.get(target?.id);
          if (!chunk) continue;
          const files = new Set();
          const seen = new Set();
          function collect(entry) {
            if (!entry || seen.has(entry.fileName)) return;
            seen.add(entry.fileName);
            entry.imports.forEach(name => collect(bundle[name]));
            for (const css of entry.viteMetadata.importedCss) files.add('/build/' + css);
          }
          collect(chunk);
          if (files.size) styles[tag] = [...files];
        }
        this.emitFile({type: 'asset', fileName:'sab-module-styles.json', source:JSON.stringify(styles)});
      },
    },
    {
      name: 'sab-frontend-source-manifest',
      apply: 'build',
      generateBundle() {
        const sources = new Set(['vite.config.js', 'package.json', 'package-lock.json']);
        for (const id of this.getModuleIds()) {
          const filename = id.split('?')[0];
          if (!path.isAbsolute(filename) || filename.includes('/node_modules/')) continue;
          const relative = path.relative(__dirname, filename);
          if (!relative.startsWith('..') && fs.existsSync(filename) && fs.statSync(filename).isFile()) sources.add(relative);
        }
        const files = Object.fromEntries([...sources].sort().map(filename => [filename,
          createHash('sha256').update(fs.readFileSync(path.resolve(__dirname, filename))).digest('hex')]));
        this.emitFile({type: 'asset', fileName: 'frontend-sources.json',
          source: JSON.stringify({version: 1, files}, null, 2) + '\n'});
      },
    },
    {
      // These classic scripts must run before the account pages initialise window.Vue.
      name: 'sab-storefront-element-ui',
      apply: 'build',
      buildStart() {
        const files = ['index.js', 'umd/locale/es.js', 'theme-chalk/index.css',
          'theme-chalk/fonts/element-icons.woff', 'theme-chalk/fonts/element-icons.ttf'];
        for (const file of files) {
          this.emitFile({ type: 'asset', fileName: 'vendor/element-ui/' + file,
            source: fs.readFileSync(path.resolve(__dirname, 'node_modules/element-ui/lib', file)) });
        }
      },
    },
    laravel({
      input: [
        'resources/js/system.js',
        'resources/js/app.js',
        'resources/js/storefront-amounts.js',
        'modules/ClaimsBook/Resources/assets/js/app.js',
        'modules/Ecommerce/Resources/assets/js/frontend/cart-app.js',
        'modules/Ecommerce/Resources/assets/js/frontend/product-social-app.js',
        // Bundle público del Marketplace: standalone, sin Element UI ni Bootstrap.
        'modules/Marketplace/Resources/assets/js/marketplace.js',
        // 'resources/sass/style.scss',
        // 'resources/sass/auth.scss'
      ],
      refresh: true,
    }),
    vue({
      template: {
        // No reescribir URLs absolutas (/logo/...) a imports
        transformAssetUrls: {
          base: null,
          includeAbsolute: false,
        },
      },
    }),
  ],
  resolve: {
    alias: {
      '@components': path.resolve(__dirname, 'resources/js/components'),
      '@views': path.resolve(__dirname, 'resources/js/views/tenant'),
      '@helpers': path.resolve(__dirname, 'resources/js/helpers'),
      '@mixins': path.resolve(__dirname, 'resources/js/mixins'),

      '@viewsModuleSale': path.resolve(__dirname, 'modules/Sale/Resources/assets/js/views'),
      '@viewsModuleFinance': path.resolve(__dirname, 'modules/Finance/Resources/assets/js/views'),
      '@viewsModulePurchase': path.resolve(__dirname, 'modules/Purchase/Resources/assets/js/views'),
      '@viewsModuleExpense': path.resolve(__dirname, 'modules/Expense/Resources/assets/js/views'),
      '@viewsModuleOrder': path.resolve(__dirname, 'modules/Order/Resources/assets/js/views'),
      '@viewsModuleAccount': path.resolve(__dirname, 'modules/Account/Resources/assets/js/views'),
      '@viewsModuleItem': path.resolve(__dirname, 'modules/Item/Resources/assets/js/views'),
      '@viewsModuleHotel': path.resolve(__dirname, 'modules/Hotel/Resources/assets/js/views'),
      '@viewsModuleDocumentary': path.resolve(__dirname, 'modules/DocumentaryProcedure/Resources/assets/js/views'),
      '@viewsModulePayment': path.resolve(__dirname, 'modules/Payment/Resources/assets/js/views'),
      '@viewsModuleMercadoPago': path.resolve(__dirname, 'modules/MercadoPago/Resources/assets/js/views'),
      '@viewsModuleSuscription': path.resolve(__dirname, 'modules/Suscription/Resources/assets/js/views'),
      '@viewsModuleMobileApp': path.resolve(__dirname, 'modules/MobileApp/Resources/assets/js/views'),
      '@viewsModuleLevelAccess': path.resolve(__dirname, 'modules/LevelAccess/Resources/assets/js/views'),
      '@viewsModuleReport': path.resolve(__dirname, 'modules/Report/Resources/assets/js/views'),
      '@componentsModuleReport': path.resolve(__dirname, 'modules/Report/Resources/assets/js/components'),
      '@viewsModuleInventory': path.resolve(__dirname, 'modules/Inventory/Resources/assets/js'),
      '@viewsModuleMultiUser': path.resolve(__dirname, 'modules/MultiUser/Resources/assets/js/views'),
      '@viewsModuleQrChatBuho': path.resolve(__dirname, 'modules/QrChatBuho/Resources/assets/js/views'),
      '@viewsModuleQrApi' : path.resolve(__dirname, 'modules/QrApi/Resources/assets/js/views'),
      '@viewsModuleCustomField' : path.resolve(__dirname, 'modules/CustomField/Resources/assets/js'),
      '@viewsModuleClaimsBook' : path.resolve(__dirname, 'modules/ClaimsBook/Resources/assets/js'),
      '@viewsModuleWebhook' : path.resolve(__dirname, 'modules/Webhook/Resources/assets/js'),
      '@viewsModuleMarketplace' : path.resolve(__dirname, 'modules/Marketplace/Resources/assets/js'),
      'vue': path.resolve(__dirname, 'node_modules/vue/dist/vue.esm.js'),
      '@ckeditor/ckeditor5-build-classic': path.resolve(__dirname, 'resources/js/ckeditor-shim.js'),
      '@viewsModuleRestaurant' : path.resolve(__dirname, 'modules/Restaurant/Resources/assets/js/views'),
      '@viewsModuleExtraServices' : path.resolve(__dirname, 'modules/ExtraServices/Resources/assets/js/views'),
    },
  },
});
