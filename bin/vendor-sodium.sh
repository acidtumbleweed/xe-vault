#!/bin/sh
# Fetches libsodium.js (the sumo ES module build) from npm into public/vendor/. See public/vendor/README.md.
set -e
cd "$(dirname "$0")/../public/vendor"
tmp=$(mktemp -d)
(cd "$tmp" && npm pack --silent libsodium-wrappers-sumo libsodium-sumo >/dev/null)
tar xf "$tmp"/libsodium-wrappers-sumo-*.tgz -C "$tmp" package/dist/modules-sumo-esm/libsodium-wrappers.mjs
cp "$tmp"/package/dist/modules-sumo-esm/libsodium-wrappers.mjs sodium.js
rm -rf "$tmp/package"
tar xf "$tmp"/libsodium-sumo-*.tgz -C "$tmp" package/dist/modules-sumo-esm/libsodium-sumo.mjs
cp "$tmp"/package/dist/modules-sumo-esm/libsodium-sumo.mjs libsodium-sumo.js
sed -i 's#from *"libsodium-sumo"#from "./libsodium-sumo.js"#' sodium.js
rm -rf "$tmp"
grep -o 'from "[^"]*"' sodium.js | head -1
echo "libsodium-wrappers-sumo $(npm view libsodium-wrappers-sumo version), libsodium $(grep -o '1\.0\.[0-9]*' libsodium-sumo.js | head -1): update the versions in README.md"
