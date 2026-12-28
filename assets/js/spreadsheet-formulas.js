(() => {
    const columnName = (column) => {
        let name = '';
        while (column > 0) {
            column -= 1;
            name = String.fromCharCode(65 + (column % 26)) + name;
            column = Math.floor(column / 26);
        }
        return name;
    };
    const cellValue = (cell) => (cell && typeof cell === 'object' ? String(cell.value ?? '') : String(cell ?? ''));
    const tokenize = (formula) => {
        const tokens = [];
        const pattern = /\s*(?:(\d+(?:\.\d+)?)|([A-Za-z]{1,3}[1-9]\d{0,3})|([A-Za-z_][A-Za-z0-9_]*)|([()+\-*/%,:]))/gy;
        let offset = 0;
        while (offset < formula.length) {
            pattern.lastIndex = offset;
            const match = pattern.exec(formula);
            if (!match) throw new Error('Unsupported formula syntax');
            tokens.push(match[1] ?? match[2]?.toUpperCase() ?? match[3]?.toUpperCase() ?? match[4]);
            offset = pattern.lastIndex;
        }
        return tokens;
    };
    const evaluateFormula = (expression, cells, address, stack = new Set()) => {
        const key = address.toUpperCase();
        if (stack.has(key)) return '#CYCLE!';
        stack.add(key);
        let tokens;
        let position = 0;
        const current = () => tokens[position];
        const readCell = (reference) => {
            const raw = cellValue(cells[reference]);
            if (raw.startsWith('=')) return evaluateFormula(raw, cells, reference, stack);
            const number = Number(raw);
            return raw === '' ? 0 : (Number.isFinite(number) ? number : raw);
        };
        const range = (first, last) => {
            const parseAddress = (value) => {
                const match = /^([A-Z]+)(\d+)$/.exec(value);
                if (!match) throw new Error('Invalid cell reference');
                let column = 0;
                for (const letter of match[1]) column = column * 26 + letter.charCodeAt(0) - 64;
                return { column, row: Number(match[2]) };
            };
            const start = parseAddress(first);
            const end = parseAddress(last);
            if ((end.row - start.row + 1) * (end.column - start.column + 1) > 5000) throw new Error('Range too large');
            const values = [];
            for (let row = Math.min(start.row, end.row); row <= Math.max(start.row, end.row); row += 1) {
                for (let column = Math.min(start.column, end.column); column <= Math.max(start.column, end.column); column += 1) {
                    values.push(readCell(`${columnName(column)}${row}`));
                }
            }
            return values;
        };
        const parsePrimary = () => {
            const token = current();
            if (token === undefined) throw new Error('Incomplete formula');
            if (token === '+') {
                position += 1;
                return Number(parsePrimary()) || 0;
            }
            if (token === '-') {
                position += 1;
                return -(Number(parsePrimary()) || 0);
            }
            if (token === '(') {
                position += 1;
                const value = parseExpression(0);
                if (current() !== ')') throw new Error('Unclosed formula group');
                position += 1;
                return value;
            }
            if (/^\d/.test(token)) {
                position += 1;
                return Number(token);
            }
            if (/^[A-Z]+\d+$/.test(token)) {
                position += 1;
                if (current() === ':') {
                    position += 1;
                    const last = current();
                    if (!last || !/^[A-Z]+\d+$/.test(last)) throw new Error('Invalid range');
                    position += 1;
                    return range(token, last);
                }
                return readCell(token);
            }
            if (/^[A-Z_]/.test(token)) {
                const name = token;
                position += 1;
                if (current() !== '(') throw new Error('Unknown formula name');
                position += 1;
                const args = [];
                while (current() !== ')' && current() !== undefined) {
                    args.push(parseExpression(0));
                    if (current() === ',') position += 1;
                    else if (current() !== ')') throw new Error('Invalid function arguments');
                }
                if (current() !== ')') throw new Error('Unclosed function');
                position += 1;
                const flattened = args.flat(Infinity);
                const error = flattened.find((value) => typeof value === 'string' && value.startsWith('#'));
                if (error) return error;
                const numbers = flattened.map(Number).filter(Number.isFinite);
                switch (name) {
                    case 'SUM': return numbers.reduce((sum, value) => sum + value, 0);
                    case 'AVERAGE': return numbers.length ? numbers.reduce((sum, value) => sum + value, 0) / numbers.length : '#DIV/0!';
                    case 'COUNT': return numbers.length;
                    case 'MIN': return numbers.length ? Math.min(...numbers) : 0;
                    case 'MAX': return numbers.length ? Math.max(...numbers) : 0;
                    default: throw new Error('Unsupported function');
                }
            }
            throw new Error('Unsupported formula value');
        };
        const precedence = { '+': 1, '-': 1, '*': 2, '/': 2, '%': 2 };
        const parseExpression = (minimumPrecedence) => {
            let left = parsePrimary();
            while (precedence[current()] >= minimumPrecedence) {
                if (typeof left === 'string' && left.startsWith('#')) return left;
                const operator = current();
                const nextPrecedence = precedence[operator] + 1;
                position += 1;
                const right = parseExpression(nextPrecedence);
                if (typeof right === 'string' && right.startsWith('#')) {
                    left = right;
                    continue;
                }
                const first = Number(left);
                const second = Number(right);
                if (!Number.isFinite(first) || !Number.isFinite(second)) throw new Error('Formula values must be numeric');
                if (operator === '+') left = first + second;
                if (operator === '-') left = first - second;
                if (operator === '*') left = first * second;
                if (operator === '/') left = second === 0 ? '#DIV/0!' : first / second;
                if (operator === '%') left = second === 0 ? '#DIV/0!' : first % second;
            }
            return left;
        };
        try {
            tokens = tokenize(expression.replace(/^=/, ''));
            const result = parseExpression(0);
            if (position !== tokens.length) throw new Error('Unexpected formula token');
            return typeof result === 'number' && Number.isFinite(result) ? String(Number(result.toFixed(8))) : String(result);
        } catch {
            return '#ERROR!';
        } finally {
            stack.delete(key);
        }
    };

    const formulas = { columnName, evaluateFormula };
    if (typeof module === 'object' && module.exports) module.exports = formulas;
    if (typeof window !== 'undefined') window.BizcoreSpreadsheetFormula = formulas;
})();
