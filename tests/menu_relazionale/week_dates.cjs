const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const localStorage = new Map();
const sandbox = {
  window: {},
  localStorage: {getItem: key => localStorage.get(key), setItem: (key,value) => localStorage.set(key,value)}
};
vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../../js/menu_week_shared.js'),'utf8'),sandbox);
const w = sandbox.window.GestioneMenuWeek;
for (const [iso,date] of [
  ['2026-W53','2026-12-28'], ['2027-W01','2027-01-04'],
  ['2027-W02','2027-01-11'], ['2020-W53','2020-12-28'],
  ['2021-W01','2021-01-04'], ['2027-W13','2027-03-29'],
  ['2027-W43','2027-10-25'], ['2024-W01','2024-01-01'],
  ['2019-W01','2018-12-31']
]) {
  assert.equal(w.weekToDate(iso),date);
  assert.equal(w.dateToWeek(date),iso);
}
assert.equal(w.dateToWeek('2027-01-01'),'2026-W53');
assert.equal(w.weekToDate('2027-W53'),null);
assert.equal(w.weekToDate('2027-W00'),null);
assert.equal(w.dateToWeek('2027-02-30'),null);
assert.equal(w.shift('2026-12-28',1),'2027-01-04');
assert.equal(w.shift('2027-01-04',-1),'2026-12-28');
assert.equal(w.shift('2027-03-22',1),'2027-03-29');
assert.equal(w.shift('2027-10-18',1),'2027-10-25');
w.set('2027-01-06');
assert.equal(w.get(),'2027-01-04');
console.log('OK: date ISO condivise, cambio anno, settimane 53, date non valide, ora legale e persistenza ('+process.env.TZ+')');
