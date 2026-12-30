/**
 * Copyright 2018 Google Inc. All Rights Reserved.
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *     http://www.apache.org/licenses/LICENSE-2.0
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 */

// If the loader is already loaded, just stop.
if (!self.define) {
  let registry = {};

  // Used for `eval` and `importScripts` where we can't get script URL by other means.
  // In both cases, it's safe to use a global var because those functions are synchronous.
  let nextDefineUri;

  const singleRequire = (uri, parentUri) => {
    uri = new URL(uri + ".js", parentUri).href;
    return registry[uri] || (
      
        new Promise(resolve => {
          if ("document" in self) {
            const script = document.createElement("script");
            script.src = uri;
            script.onload = resolve;
            document.head.appendChild(script);
          } else {
            nextDefineUri = uri;
            importScripts(uri);
            resolve();
          }
        })
      
      .then(() => {
        let promise = registry[uri];
        if (!promise) {
          throw new Error(`Module ${uri} didn’t register its module`);
        }
        return promise;
      })
    );
  };

  self.define = (depsNames, factory) => {
    const uri = nextDefineUri || ("document" in self ? document.currentScript.src : "") || location.href;
    if (registry[uri]) {
      // Module is already loading or loaded.
      return;
    }
    let exports = {};
    const require = depUri => singleRequire(depUri, uri);
    const specialDeps = {
      module: { uri },
      exports,
      require
    };
    registry[uri] = Promise.all(depsNames.map(
      depName => specialDeps[depName] || require(depName)
    )).then(deps => {
      factory(...deps);
      return exports;
    });
  };
}
define(['./workbox-55348331'], (function (workbox) { 'use strict';

  self.addEventListener('message', event => {
    if (event.data && event.data.type === 'SKIP_WAITING') {
      self.skipWaiting();
    }
  });
  workbox.clientsClaim();

  /**
   * The precacheAndRoute() method efficiently caches and responds to
   * requests for URLs in the manifest.
   * See https://goo.gl/S9QRab
   */
  workbox.precacheAndRoute([{
    "url": "/benahiapos/apple-touch-icon.png",
    "revision": "7cfd07eb47b2dd7d3dfe6a4f7b55df38"
  }, {
    "url": "/benahiapos/assets/_...all_.fadeb723.607deb93.js",
    "revision": "f97442c9e2c3d09f614b2efcfd201788"
  }, {
    "url": "/benahiapos/assets/_commonjsHelpers.0592d25c.js",
    "revision": "0313abed0a0504ca51674736d1a6f240"
  }, {
    "url": "/benahiapos/assets/_export_sfc.fd7d7fed.js",
    "revision": "151085151d4cd40cd5be5a0fa21beb0f"
  }, {
    "url": "/benahiapos/assets/[...all].cd05e41e.css",
    "revision": "33b2411a95bf7ebe212a66b7124dd397"
  }, {
    "url": "/benahiapos/assets/app.f2a637db.a2bf384c.js",
    "revision": "b7404b44d19da5a893adee5b71d8abd7"
  }, {
    "url": "/benahiapos/assets/AppLayout.4190a24a.css",
    "revision": "4e95e13039d7446597b3b6aeae2cee5f"
  }, {
    "url": "/benahiapos/assets/AppLayout.5dbeb306.67f26b50.js",
    "revision": "44c4876327ae048f4658edacdedcc2ff"
  }, {
    "url": "/benahiapos/assets/AppLayout.8f5ee939.css",
    "revision": "3b9f849510359e15552698c8d6e0ce1c"
  }, {
    "url": "/benahiapos/assets/AppLayout.c7249fd8.js",
    "revision": "f762d026461c5371a1c56d9417906099"
  }, {
    "url": "/benahiapos/assets/auth.735db506.758069d7.js",
    "revision": "3e3a494ffbf3eb820c4f03be0c44594d"
  }, {
    "url": "/benahiapos/assets/auth.7dbfcfa4.css",
    "revision": "49e3dad0d2f436723b49030e40acf48f"
  }, {
    "url": "/benahiapos/assets/background.5bd78b71.53cb4fb1.js",
    "revision": "6111024fb5803571f920ccab68180084"
  }, {
    "url": "/benahiapos/assets/cart-placeholder.f1c5932f.svg",
    "revision": "fb5e791b354e52ad96924031d2dc90ee"
  }, {
    "url": "/benahiapos/assets/company1.0bfbc22c.svg",
    "revision": "187b0cef6f20c7ea367ecfcd78eb9d0a"
  }, {
    "url": "/benahiapos/assets/company2.ec0938c8.svg",
    "revision": "0a3cf8030c449a0ed5cf65a96cf6b774"
  }, {
    "url": "/benahiapos/assets/company3.8bd044da.svg",
    "revision": "32ca8d76eafd1a0d1c53e965120af149"
  }, {
    "url": "/benahiapos/assets/effect-8918.6f31b964.js",
    "revision": "d122f8d410661a352645a21eb712d2fd"
  }, {
    "url": "/benahiapos/assets/effect-955.9c56cd49.js",
    "revision": "b20df2d8815cb9ecbf22113fd8191927"
  }, {
    "url": "/benahiapos/assets/entry.b8fd4152.js",
    "revision": "bfd7ab886f02ac1861b0b2ff04d53def"
  }, {
    "url": "/benahiapos/assets/findService.17928649.js",
    "revision": "f186e2239fd3d25c81f136db146ac0a8"
  }, {
    "url": "/benahiapos/assets/has-nested-router-link.4fe8dab1.5bd0e1e0.js",
    "revision": "c4afff138d86cb27aa941b4b494e8f0d"
  }, {
    "url": "/benahiapos/assets/html2canvas.esm.0eae2bf4.js",
    "revision": "726d3e291fae4ed657cb6dd8f4fbd4c8"
  }, {
    "url": "/benahiapos/assets/index.0d1fe543.css",
    "revision": "c2355fe3694f170362298a44099f7a8a"
  }, {
    "url": "/benahiapos/assets/index.107fba77.css",
    "revision": "2afa2f36259fff8c060ffbe0fdeca212"
  }, {
    "url": "/benahiapos/assets/index.1de3b495.js",
    "revision": "ee8e390e358d38ea4a95ac7d74ff2620"
  }, {
    "url": "/benahiapos/assets/index.1f531e39.665453bd.js",
    "revision": "ce898ab934d2a6348e3447aa95823c10"
  }, {
    "url": "/benahiapos/assets/index.21fb6a7e.c4ca09ea.js",
    "revision": "76e40096d736c56b3a86011453fbed4c"
  }, {
    "url": "/benahiapos/assets/index.21fb6a7e.d55f4433.css",
    "revision": "a2df44e0bfa647ed36feea92fb1c3126"
  }, {
    "url": "/benahiapos/assets/index.34e397f1.d448869f.js",
    "revision": "fa75509b330290bcd4ddd3a91425ee91"
  }, {
    "url": "/benahiapos/assets/index.d58a05f9.css",
    "revision": "222b88a17e2ada6c17697ec0a6f8300c"
  }, {
    "url": "/benahiapos/assets/index.es.2f980d91.js",
    "revision": "0d1ca3caedf65303810add3a4a51f3ae"
  }, {
    "url": "/benahiapos/assets/IsotipoMozoOficial.a97af8de.css",
    "revision": "69caed11b99350c69368155c85c4f30c"
  }, {
    "url": "/benahiapos/assets/login.848618dd.css",
    "revision": "4b88615b8bfe25e2806b4553298e1fe4"
  }, {
    "url": "/benahiapos/assets/login.e8eab9bc.5ee03cc3.css",
    "revision": "44a1a3834ebb6f17b9561556f78b9fa7"
  }, {
    "url": "/benahiapos/assets/login.e8eab9bc.9954ba8a.js",
    "revision": "e14ba6c0d9b5d8bbfa6778919d78bda5"
  }, {
    "url": "/benahiapos/assets/LogoMozoOficial.a446dab9.css",
    "revision": "9861c15366e90415164b4a6b7b678b6d"
  }, {
    "url": "/benahiapos/assets/MasterService.73098f28.js",
    "revision": "c66bd637569c40d03c351253d56d217e"
  }, {
    "url": "/benahiapos/assets/masterService.9853fa55.a55a7033.js",
    "revision": "84371ac81ccd77c039ee7609679f5f69"
  }, {
    "url": "/benahiapos/assets/mesas.b408c98a.04838bda.js",
    "revision": "c8f35ee81e8fd61f7d06eb66d6fa3187"
  }, {
    "url": "/benahiapos/assets/multiselect.ec027862.64dc5b9d.js",
    "revision": "9b66f589964bf11cef66b8d533547597"
  }, {
    "url": "/benahiapos/assets/pageTitle.f79eb993.js",
    "revision": "1ea607305edfd0e183439145e2e40cd5"
  }, {
    "url": "/benahiapos/assets/pos.a287a48d.b2d049e4.js",
    "revision": "ebc41b58c3ee9a1dd4c6669792790190"
  }, {
    "url": "/benahiapos/assets/pos.d22f1545.a0c7bf78.js",
    "revision": "5484da2f38b5f728133caf395ec04be3"
  }, {
    "url": "/benahiapos/assets/prices.454d4dd8.css",
    "revision": "4f2de68d03c3ed2e18e1f8c073e04466"
  }, {
    "url": "/benahiapos/assets/prices.f212ba50.2e53009e.js",
    "revision": "0918df0080a70e22d424130dea7a3cf1"
  }, {
    "url": "/benahiapos/assets/provideApi.633c10fd.js",
    "revision": "7f2b5280b38fb3f182d663e0a8ff6172"
  }, {
    "url": "/benahiapos/assets/purify.es.00e19637.js",
    "revision": "72a7d7133fdcac4792883718e98fcc65"
  }, {
    "url": "/benahiapos/assets/qz-tray.1ef7bfbc.js",
    "revision": "e9e083cebfcaefd86c7eb843ba3491ba"
  }, {
    "url": "/benahiapos/assets/signup.229bbbf2.4dc21766.js",
    "revision": "3a3c9266bdcb4806d05bcc70ca7ac2b7"
  }, {
    "url": "/benahiapos/assets/signup.4b6fdd91.css",
    "revision": "96ba9f520b5b0952c7a6d45758e09d0f"
  }, {
    "url": "/benahiapos/assets/slider.0f43551d.82e84cf5.js",
    "revision": "9197f0c26ad4bb108d3ac436345e051f"
  }, {
    "url": "/benahiapos/assets/ticket-width.02a2257d.js",
    "revision": "e7fdc3864c791f40232fbdfccf4cf785"
  }, {
    "url": "/benahiapos/assets/toggleDarkModeHandler.7e204dc2.js",
    "revision": "32d26cf22ede0b38d11b4803ba9fb9b8"
  }, {
    "url": "/benahiapos/assets/tooltip.24128ff9.6c38e48e.js",
    "revision": "1d58c739f4b600dd9bb96bcde65e4189"
  }, {
    "url": "/benahiapos/assets/travel-dark.68836002.svg",
    "revision": "db2b00e999d9e81511c1e281bcd275ff"
  }, {
    "url": "/benahiapos/assets/travel.96d1475d.svg",
    "revision": "4112c217b8e67d588483287fd48c087c"
  }, {
    "url": "/benahiapos/assets/useBagStore.b306f257.js",
    "revision": "74f3eb152032e6f7dcd42205cf91cd16"
  }, {
    "url": "/benahiapos/assets/useCompanySession.7ce45a92.js",
    "revision": "cfbaf695c6ec34e7dc7aecd61855ec1b"
  }, {
    "url": "/benahiapos/assets/useNotyf.51b49586.js",
    "revision": "67741a1532f903a44a39d5e245d1fcc6"
  }, {
    "url": "/benahiapos/assets/useProductSession.5dd07c82.js",
    "revision": "8ab3e29f3a365a6aedeefebab0874965"
  }, {
    "url": "/benahiapos/assets/useStorage.9d62dadb.js",
    "revision": "c1e704eeba307fc4088ee5c9479aff2e"
  }, {
    "url": "/benahiapos/assets/useUserSession.070861e9.js",
    "revision": "eb521c5a1aad08fb7b874d588b4b412d"
  }, {
    "url": "/benahiapos/assets/VButton.cbc40913.js",
    "revision": "527d737fb140c71ab94346ac773fe5c1"
  }, {
    "url": "/benahiapos/assets/VButton.e28c104e.css",
    "revision": "4443802dd30dd2d21590955e2958b165"
  }, {
    "url": "/benahiapos/assets/VControl.243637c8.css",
    "revision": "1ac57c116b32a82f128440f28fe90518"
  }, {
    "url": "/benahiapos/assets/VControl.2b15aac5.js",
    "revision": "8c5705007b8f2ea30a54950b9bfff3f8"
  }, {
    "url": "/benahiapos/assets/VDropdown.79a9bddc.css",
    "revision": "3e50a812f655461339a81c9afd7516da"
  }, {
    "url": "/benahiapos/assets/VDropdown.7f61b534.js",
    "revision": "acf7187e5586e91e39b8501bb7e1c543"
  }, {
    "url": "/benahiapos/assets/VModal.d8de09e0.css",
    "revision": "2efa864dca2c26bfcaa1a4826eb9504f"
  }, {
    "url": "/benahiapos/assets/vue-tippy.esm-bundler.8cc1a8fa.01feaa33.js",
    "revision": "acd4788d654094fabe7ab1dbdf6011c1"
  }, {
    "url": "/benahiapos/compat/legacy-worker.js",
    "revision": "0ea445e244d2b02af206f34a29cd7df6"
  }, {
    "url": "/benahiapos/favicon.ico",
    "revision": "59cda8086018501811e8cf53aaf2b153"
  }, {
    "url": "/benahiapos/favicon.svg",
    "revision": "d2656667c78027fc1128aa0d88e08e00"
  }, {
    "url": "/benahiapos/fonts/fa-brands-400.eot",
    "revision": "0fabb6606be4c45acfeedd115d0caca4"
  }, {
    "url": "/benahiapos/fonts/fa-brands-400.svg",
    "revision": "62a832dd2c950e0045d4c7cf8e685b8a"
  }, {
    "url": "/benahiapos/fonts/fa-brands-400.ttf",
    "revision": "085b1dd8427dbeff10bd55410915a3f6"
  }, {
    "url": "/benahiapos/fonts/fa-brands-400.woff",
    "revision": "dc0bd022735ed218df547742a1b2f172"
  }, {
    "url": "/benahiapos/fonts/fa-brands-400.woff2",
    "revision": "cac68c831145804808381a7032fdc7c2"
  }, {
    "url": "/benahiapos/fonts/fa-regular-400.eot",
    "revision": "ad3a7c0d77e09602f4ab73db3660ffd8"
  }, {
    "url": "/benahiapos/fonts/fa-regular-400.svg",
    "revision": "1134ae8c6da35fb06aa480db3b61d396"
  }, {
    "url": "/benahiapos/fonts/fa-regular-400.ttf",
    "revision": "1a78af4105d4d56e6c34f76dc70bf1bc"
  }, {
    "url": "/benahiapos/fonts/fa-regular-400.woff",
    "revision": "05b53beb21e3ef13d28244545977152d"
  }, {
    "url": "/benahiapos/fonts/fa-regular-400.woff2",
    "revision": "3a3398a6ef60fc64eacf45665958342e"
  }, {
    "url": "/benahiapos/fonts/fa-solid-900.eot",
    "revision": "89bd2e38475e441a5cd70f663f921d61"
  }, {
    "url": "/benahiapos/fonts/fa-solid-900.svg",
    "revision": "47f35d2eae5fa4acff9df62d2cb65905"
  }, {
    "url": "/benahiapos/fonts/fa-solid-900.ttf",
    "revision": "781e85bb50c8e8301c30de56b31b1f04"
  }, {
    "url": "/benahiapos/fonts/fa-solid-900.woff",
    "revision": "ee09ad7553b8ad3d81150d609d5341a0"
  }, {
    "url": "/benahiapos/fonts/fa-solid-900.woff2",
    "revision": "c500da19d776384ba69573ae6fe274e7"
  }, {
    "url": "/benahiapos/fonts/figtree-latin.woff2",
    "revision": "202cfb54d4e66d1702404ade49339ceb"
  }, {
    "url": "/benahiapos/fonts/garage/DejaVuSansCondensed-Bold.woff2",
    "revision": "fe842f5f52a7d76424d2553149f80eb5"
  }, {
    "url": "/benahiapos/fonts/garage/DejaVuSansCondensed.woff2",
    "revision": "ec9d4d4eace925ac4b725deb2e54d040"
  }, {
    "url": "/benahiapos/fonts/garage/DejaVuSansMono-Bold.woff2",
    "revision": "d3f3790abc2c6b90a95966356965a95c"
  }, {
    "url": "/benahiapos/fonts/garage/DejaVuSansMono.woff2",
    "revision": "d3d38ad7a264094a757bf627cca2b8f0"
  }, {
    "url": "/benahiapos/fonts/google/0647b32d8910497efe5e.ttf",
    "revision": "7e93e2cb826cd421d89a42ac9670beee"
  }, {
    "url": "/benahiapos/fonts/google/06b16db7a969135d48d3.woff2",
    "revision": "311d352d93230ece04b34eaa8ad10d08"
  }, {
    "url": "/benahiapos/fonts/google/1404ca348bd75ef836f4.woff2",
    "revision": "665db5e157d2138835c4037c971ff3a4"
  }, {
    "url": "/benahiapos/fonts/google/27147c0353ecafbb8e69.ttf",
    "revision": "fbc3a040af8393119618d343cba1f730"
  }, {
    "url": "/benahiapos/fonts/google/3100e775e8616cd2611b.woff2",
    "revision": "260c81a4759baf163c025001c4f27872"
  }, {
    "url": "/benahiapos/fonts/google/33717e4797d38639bb59.ttf",
    "revision": "c6524c8398659b1f7ac634ecd59871ad"
  }, {
    "url": "/benahiapos/fonts/google/49dcdf653a004a2575b3.ttf",
    "revision": "4fa2a7180a009d0a93eaa11d736aed50"
  }, {
    "url": "/benahiapos/fonts/google/643f64e9bfc140a9352e.ttf",
    "revision": "b98b774b6f585d8a6b66a057393b42c2"
  }, {
    "url": "/benahiapos/fonts/google/691c8ec268ebe0f79a67.ttf",
    "revision": "26b133bb5e0bdcce5a7bbcc20f301ee9"
  }, {
    "url": "/benahiapos/fonts/google/6a8c9be856a6b9e09c66.ttf",
    "revision": "55d5785290b1b79416f2d979bb627738"
  }, {
    "url": "/benahiapos/fonts/google/771bf4b79a97fc005d12.woff2",
    "revision": "24b4e480e340cba98b197905f60fccea"
  }, {
    "url": "/benahiapos/fonts/google/8900df5726b5a6f23e72.ttf",
    "revision": "5d10e86057713398adb241ac22568b12"
  }, {
    "url": "/benahiapos/fonts/google/9a9f465776e653cd6175.ttf",
    "revision": "9c99161d82f75444c9ce0928e94b539f"
  }, {
    "url": "/benahiapos/fonts/google/fonts.css",
    "revision": "78e98cb43bfef8ac172b02ae3fa18a8f"
  }, {
    "url": "/benahiapos/fonts/lg.eot",
    "revision": "ecff11700aad0000cf3503f537d1df17"
  }, {
    "url": "/benahiapos/fonts/lg.svg",
    "revision": "f72232d5f199f8b2fbcb9f52afb42e2f"
  }, {
    "url": "/benahiapos/fonts/lg.ttf",
    "revision": "4fe6f9caff8b287170d51d3d71d5e5c6"
  }, {
    "url": "/benahiapos/fonts/lg.woff",
    "revision": "5fd4c338c1a1b1eeeb2c7b0a0967773d"
  }, {
    "url": "/benahiapos/fonts/LineIconsProLight.eot",
    "revision": "3828f503df8f5fb2451b73645edf8bf9"
  }, {
    "url": "/benahiapos/fonts/LineIconsProLight.svg",
    "revision": "33b80b5ac089abad012c450b58c5bf84"
  }, {
    "url": "/benahiapos/fonts/LineIconsProLight.ttf",
    "revision": "13bcf4c502a0abd828c979df3aafd9c1"
  }, {
    "url": "/benahiapos/fonts/LineIconsProLight.woff",
    "revision": "e9a7605b9ac811a949fc86bf8eb9f767"
  }, {
    "url": "/benahiapos/fonts/LineIconsProLight.woff2",
    "revision": "4c2ec7c5a169d4557f1e75b48d15f71c"
  }, {
    "url": "/benahiapos/fonts/LineIconsProRegular.eot",
    "revision": "0af7699de0455d129b5bb14c4c9d396a"
  }, {
    "url": "/benahiapos/fonts/LineIconsProRegular.svg",
    "revision": "37564c0768c763adcfdce9bca281b8bf"
  }, {
    "url": "/benahiapos/fonts/LineIconsProRegular.ttf",
    "revision": "d3ed54775d7f2d4693a84a0668761894"
  }, {
    "url": "/benahiapos/fonts/LineIconsProRegular.woff",
    "revision": "74bcd99f5582ba01a8ecbc9900c1c348"
  }, {
    "url": "/benahiapos/fonts/LineIconsProRegular.woff2",
    "revision": "6d14e369b385e8e9935fa356e010d3f0"
  }, {
    "url": "/benahiapos/fonts/slick.eot",
    "revision": "ced611daf7709cc778da928fec876475"
  }, {
    "url": "/benahiapos/fonts/slick.svg",
    "revision": "449f1c5fa7fefd4c5d16be7037ea20e7"
  }, {
    "url": "/benahiapos/fonts/slick.ttf",
    "revision": "d41f55a78e6f49a5512878df1737e58a"
  }, {
    "url": "/benahiapos/fonts/slick.woff",
    "revision": "b7c9e1e479de3b53f1e4e30ebac2403a"
  }, {
    "url": "/benahiapos/fonts/summernote.eot",
    "revision": "f4a47ce92c02ef70fc848508f4cec94a"
  }, {
    "url": "/benahiapos/fonts/summernote.ttf",
    "revision": "82fa597f29de41cd41a7c402bcf09ba5"
  }, {
    "url": "/benahiapos/fonts/summernote.woff",
    "revision": "c1a96d26d30d9e0b2fd33c080d88c72e"
  }, {
    "url": "/benahiapos/fonts/summernote.woff2",
    "revision": "f694db69cded200e4edd999fddef81b7"
  }, {
    "url": "/benahiapos/images/avatars/svg/vuero-1.svg",
    "revision": "fa7a59194d1bd8ffe80c968cc8b98fd9"
  }, {
    "url": "/benahiapos/images/bpos-isotipo.svg",
    "revision": "e705fc5617d77ca7d71d94d9ecf8a599"
  }, {
    "url": "/benahiapos/images/bpos-login.png",
    "revision": "3cc10e31da134763eb6454bbd8e44b39"
  }, {
    "url": "/benahiapos/images/bpos-logo.svg",
    "revision": "79c19406ca74f6c43f1b694d27bebf02"
  }, {
    "url": "/benahiapos/images/icons/flags/china.svg",
    "revision": "01305c9148bc388ca8809f78cf667924"
  }, {
    "url": "/benahiapos/images/icons/flags/france.svg",
    "revision": "793286f64c8d4a5b0358e33aa3cffc89"
  }, {
    "url": "/benahiapos/images/icons/flags/germany.svg",
    "revision": "3c594926d772e12179b7564eac930281"
  }, {
    "url": "/benahiapos/images/icons/flags/mexico.svg",
    "revision": "6ebfaa8bfa79fbdc46271c81dacd2ed2"
  }, {
    "url": "/benahiapos/images/icons/flags/spain.svg",
    "revision": "5c1795b8bcae4733ce34749465a92297"
  }, {
    "url": "/benahiapos/images/icons/flags/united-states-of-america.svg",
    "revision": "b6e7db76e96b5e919bb75740e55ab724"
  }, {
    "url": "/benahiapos/images/icons/food/icon-1.svg",
    "revision": "92edf9ea5d6d0de96c5661de86ae1d81"
  }, {
    "url": "/benahiapos/images/icons/food/icon-2.svg",
    "revision": "e564dad0fdf45e2d33525ac590fe0bb9"
  }, {
    "url": "/benahiapos/images/icons/food/icon-3.svg",
    "revision": "facfc1233ccacdbbd9867745348098bb"
  }, {
    "url": "/benahiapos/images/icons/food/icon-4.svg",
    "revision": "76d6e2cbfc6b5821eeec1dcce297d34a"
  }, {
    "url": "/benahiapos/images/icons/food/icon-5.svg",
    "revision": "a605e7fff8108f74790226dde11b4dcd"
  }, {
    "url": "/benahiapos/images/icons/food/icon-6.svg",
    "revision": "8a5da66e2e00748c1d6b496026a69957"
  }, {
    "url": "/benahiapos/images/icons/food/icon-7.svg",
    "revision": "d07a58012c2a73c3fd192e7a8363e81f"
  }, {
    "url": "/benahiapos/images/icons/food/icon-8.svg",
    "revision": "e1fa8fa9e23898c99c6f404be9117803"
  }, {
    "url": "/benahiapos/images/logos/logo-horizontal-light.svg",
    "revision": "79c19406ca74f6c43f1b694d27bebf02"
  }, {
    "url": "/benahiapos/images/logos/logo-iso-light.svg",
    "revision": "e705fc5617d77ca7d71d94d9ecf8a599"
  }, {
    "url": "/benahiapos/images/logos/logo-oficial-horizontal.svg",
    "revision": "79c19406ca74f6c43f1b694d27bebf02"
  }, {
    "url": "/benahiapos/images/logos/logo-oficial-iso.svg",
    "revision": "e705fc5617d77ca7d71d94d9ecf8a599"
  }, {
    "url": "/benahiapos/images/logos/logo-oficial-vertical.svg",
    "revision": "79c19406ca74f6c43f1b694d27bebf02"
  }, {
    "url": "/benahiapos/images/logos/logo-vertical-light.svg",
    "revision": "79c19406ca74f6c43f1b694d27bebf02"
  }, {
    "url": "/benahiapos/images/svg/logo/isotipo-light.svg",
    "revision": "e705fc5617d77ca7d71d94d9ecf8a599"
  }, {
    "url": "/benahiapos/images/svg/logo/isotipo-oficial.svg",
    "revision": "e705fc5617d77ca7d71d94d9ecf8a599"
  }, {
    "url": "/benahiapos/index.html",
    "revision": "24499018bfaa86c69d5834e70baac5b1"
  }, {
    "url": "/benahiapos/isotipo-oficial.png",
    "revision": "d751ef9620fa91a51bd9a527013eea44"
  }, {
    "url": "/benahiapos/login-illustration.css",
    "revision": "90ea5887c574de5739a8dcac19263852"
  }, {
    "url": "/benahiapos/manifest.webmanifest",
    "revision": "477bf5303c68b6fbc5a6d276c0d17736"
  }, {
    "url": "/benahiapos/pwa-192x192.png",
    "revision": "248d2290e98b81cc8eb1447bc96692c3"
  }, {
    "url": "/benahiapos/pwa-512x512.png",
    "revision": "fab2ccd47996649fe34d6fbaffa4108b"
  }, {
    "url": "/benahiapos/vendors/font-awesome-v5.css",
    "revision": "e788a25f172c4036214a97307f345467"
  }, {
    "url": "/benahiapos/vendors/line-icons-pro.css",
    "revision": "34456dd18ef9706bc869325da23a28de"
  }, {
    "url": "/benahiapos/vendors/loader.js",
    "revision": "84dcb5fdcc61a1daadf6607b40bd09ed"
  }, {
    "url": "/benahiapos/vendors/prism-coldark-cold.css",
    "revision": "238822f024eb9bd172d4d6494cacd69c"
  }], {});
  workbox.cleanupOutdatedCaches();
  workbox.registerRoute(new workbox.NavigationRoute(workbox.createHandlerBoundToURL("/benahiapos/index.html"), {
    denylist: [/^\/api\//, /^\/benahiapos\/runtime-config/, /^\/realtime\//]
  }));

}));
