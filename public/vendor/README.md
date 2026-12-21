# libsodium.js (vendored)

`sodium.js` is libsodium-wrappers-sumo's ES module build (the sumo build: the standard one leaves out Argon2id) and
`libsodium-sumo.js` the WebAssembly core it imports, both from npm, unchanged but for one line: the wrappers' bare
`import e from "libsodium-sumo"` is made `./libsodium-sumo.js`, because a page has no package resolution.

To update (bin/vendor-sodium.sh does this):

    npm pack libsodium-wrappers-sumo libsodium-sumo
    tar xf libsodium-wrappers-sumo-*.tgz package/dist/modules-sumo-esm/libsodium-wrappers.mjs
    tar xf libsodium-sumo-*.tgz package/dist/modules-sumo-esm/libsodium-sumo.mjs
    cp package/dist/modules-sumo-esm/libsodium-wrappers.mjs sodium.js
    cp package/dist/modules-sumo-esm/libsodium-sumo.mjs libsodium-sumo.js
    sed -i 's#from *"libsodium-sumo"#from "./libsodium-sumo.js"#' sodium.js

Versions here: libsodium-wrappers-sumo 0.8.4, libsodium 1.0.22. The page's CSP allows `'wasm-unsafe-eval'` for it.
