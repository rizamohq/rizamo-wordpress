// Checks the editor's caption counts and X's cost against the lengths Rizamo's API counts (caption-lengths.json, which
// captions.php checks the plugin's PHP with): run with `node tests/captions.mjs`.
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";

const read = (path) => readFileSync(new URL(path, import.meta.url), "utf8");
const networks = {
  x: { unit: "weighted", limit: 280, limitImage: 280, limitVideo: 280 },
  bluesky: { unit: "graphemes", limit: 300, limitImage: 300, limitVideo: 300 },
  telegram: { unit: "utf16", limit: 4096, limitImage: 1024, limitVideo: 1024 },
};
const sprintf = (text, ...values) => values.reduce((out, value) => out.replace(/%s/, () => value), text);

function load(intl) {
  const window = { Intl: intl, rizamoEditor: { networks }, wp: { i18n: { __: (text) => text, sprintf } } };
  vm.runInNewContext(read("../rizamo/assets/js/shared.js"), { window });
  return window.rizamoCaptions;
}

const captions = load(Intl);
const cases = JSON.parse(read("./caption-lengths.json"));
const prices = { post: 0.018, link: 0.23 };
for (const one of cases) {
  for (const network of Object.keys(networks)) assert.equal(captions.count(network, one.text), one[network], `${network}: ${one.text}`);
  assert.equal(captions.xCost(one.text, prices).startsWith(one.xLink ? "$0.23 " : "$0.018 "), true, `cost: ${one.text}`);
}
assert.match(captions.xCost("https://example.com", null), /^X charges/);
assert.match(captions.xCost("Hi", prices, "image"), /Alt text/);
assert.doesNotMatch(captions.xCost("Hi", prices, "video"), /Alt text/);
assert.equal(captions.limit("telegram", ""), 4096);
assert.equal(captions.limit("telegram", "video"), 1024);

// A browser without Intl.Segmenter still counts, never below what the network counts.
const old = load(undefined);
for (const one of cases) assert.ok(old.count("bluesky", one.text) >= one.bluesky, one.text);

// The default caption is shortened until it fits, and keeps its link.
const values = { title: "A title", excerpt: "word ".repeat(55).trim(), link: "https://example.com/a-long-address/that-x-counts-as-23/" };
for (const network of ["x", "bluesky"]) {
  const text = captions.defaultCaption(network, "{title}\n\n{excerpt} {excerpt}\n\n{link}", values, "image");
  assert.ok(captions.count(network, text) <= networks[network].limit);
  assert.ok(text.endsWith(values.link));
}
console.log(`ok   ${cases.length} texts on ${Object.keys(networks).length} networks, X's cost, limits and default captions`);
