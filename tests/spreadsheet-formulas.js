const assert = require('node:assert/strict');
const { evaluateFormula } = require('../assets/js/spreadsheet-formulas.js');

const cells = {
    A1: '12',
    A2: '8',
    A3: '=SUM(A1:A2)',
    B1: '=AVERAGE(A1:A2)',
    B2: '=COUNT(A1:B1)',
    B3: '=MIN(A1:A2)',
    B4: '=MAX(A1:A2)',
    C1: '=1+2*3',
    C2: '=SUM(A1,A2)/2',
    D1: '=E1',
    E1: '=D1',
    F1: '=1/0',
    G1: '=process.exit()',
};

assert.equal(evaluateFormula(cells.A3, cells, 'A3'), '20');
assert.equal(evaluateFormula(cells.B1, cells, 'B1'), '10');
assert.equal(evaluateFormula(cells.B2, cells, 'B2'), '2');
assert.equal(evaluateFormula(cells.B3, cells, 'B3'), '8');
assert.equal(evaluateFormula(cells.B4, cells, 'B4'), '12');
assert.equal(evaluateFormula(cells.C1, cells, 'C1'), '7');
assert.equal(evaluateFormula(cells.C2, cells, 'C2'), '10');
assert.equal(evaluateFormula(cells.D1, cells, 'D1'), '#CYCLE!');
assert.equal(evaluateFormula(cells.F1, cells, 'F1'), '#DIV/0!');
assert.equal(evaluateFormula(cells.G1, cells, 'G1'), '#ERROR!');
console.log('10 spreadsheet formula checks passed.');
