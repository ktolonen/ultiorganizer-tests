"use strict";

/*
 * Transfer-time matrix packing test.
 *
 * Exercises the SUT's `script/movetimes.js`: on submit of #movetimesform it
 * packs the N x N matrix of `#move<i>_<j>` inputs into the single hidden
 * `#movetimes` field (rows joined by ";", cells by ","), because PHP drops
 * everything past max_input_vars. Cells are parsed like the server's (int)
 * cast, a cell that is not a number packs as 0, and the unpacked inputs lose
 * their name so they are not posted a second time.
 *
 * Pure client logic only: no DB, no browser, no network. Run with host Node:
 *   node tests/Js/movetimes.test.js [SUT_PATH]
 */

var path = require("path");
var fs = require("fs");

var sutPath = process.argv[2] || process.env.SUT_PATH ||
  path.resolve(__dirname, "..", "..", "..", "ultiorganizer");
var scriptPath = path.join(sutPath, "script", "movetimes.js");
if (!fs.existsSync(scriptPath)) {
  console.error("Transfer-time script not found at " + scriptPath +
    "\nPass the Ultiorganizer SUT path as the first argument or via $SUT_PATH.");
  process.exit(2);
}

var failures = 0;
function check(label, actual, expected) {
  var ok = actual === expected;
  if (!ok) { failures++; }
  console.log((ok ? "PASS " : "FAIL ") + label +
    "  got=" + JSON.stringify(actual) + " want=" + JSON.stringify(expected));
}

function run(cells, withForm) {
  var byId = {};
  var submit = null;
  cells.forEach(function (row, i) {
    row.forEach(function (value, j) {
      byId["move" + i + "_" + j] = {
        value: value,
        attrs: { name: "move[" + i + "][" + j + "]" },
        removeAttribute: function (a) { delete this.attrs[a]; }
      };
    });
  });
  byId.movetimes = { value: "" };
  if (withForm) {
    byId.movetimesform = {
      addEventListener: function (type, fn) { if (type === "submit") { submit = fn; } }
    };
  }
  var sandbox = {
    document: { getElementById: function (id) { return byId[id] || null; } }
  };
  new Function("document", fs.readFileSync(scriptPath, "utf8"))(sandbox.document);
  return { byId: byId, submit: submit };
}

var page = run([["0", "7", "12"], ["3", "0", "5"], ["9", "4", "0"]], true);
check("a submit handler is registered", typeof page.submit, "function");
page.submit();
check("matrix packs row by row", page.byId.movetimes.value, "0,7,12;3,0,5;9,4,0");
check("unpacked inputs lose their name", page.byId.move1_2.attrs.name, undefined);
check("every input loses its name", Object.keys(page.byId).filter(function (id) {
  return /^move\d+_\d+$/.test(id) && page.byId[id].attrs.name !== undefined;
}).length, 0);

page = run([["0", " 8 "], ["2.9", "abc"]], true);
page.submit();
check("cells parse like an integer cast, junk becomes 0", page.byId.movetimes.value, "0,8;2,0");

page = run([[""]], true);
page.submit();
check("an empty cell packs as 0", page.byId.movetimes.value, "0");

page = run([["1"]], false);
check("a page without the form registers nothing", page.submit, null);
check("and leaves the packed field empty", page.byId.movetimes.value, "");

if (failures === 0) {
  console.log("\nTransfer times: ALL checks passed");
  process.exit(0);
}
console.log("\nTransfer times: " + failures + " FAILURE(S)");
process.exit(1);
