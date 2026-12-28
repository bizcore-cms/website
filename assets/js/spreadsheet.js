(() => {
    const root = document.querySelector('#spreadsheet-app');
    if (!root) return;

    const { columnName, evaluateFormula } = window.BizcoreSpreadsheetFormula;
    const stateNode = root.querySelector('#spreadsheet-data');
    const titleInput = root.querySelector('[name="title"]');
    const status = root.querySelector('[data-save-status]');
    const grid = root.querySelector('[data-sheet-grid]');
    const tabs = root.querySelector('[data-sheet-tabs]');
    const filterInput = root.querySelector('[data-sheet-filter]');
    const csrf = document.body.dataset.csrfToken;
    let workbook;
    try {
        workbook = JSON.parse(stateNode.textContent);
    } catch {
        workbook = { sheets: [{ name: 'Sheet1', cells: {}, styles: {} }] };
    }
    if (!Array.isArray(workbook.sheets) || workbook.sheets.length === 0) {
        workbook.sheets = [{ name: 'Sheet1', cells: {}, styles: {} }];
    }
    let activeSheet = 0;
    let selectedAddress = null;
    let saveTimer;

    const currentSheet = () => workbook.sheets[activeSheet];
    const cellValue = (cell) => (cell && typeof cell === 'object' ? String(cell.value ?? '') : String(cell ?? ''));
    const cellStyle = (cell) => (cell && typeof cell === 'object' && cell.style ? cell.style : {});
    const calculatedValue = (address) => {
        const value = cellValue(currentSheet().cells[address]);
        return value.startsWith('=') ? evaluateFormula(value, currentSheet().cells, address) : value;
    };

    const save = async () => {
        clearTimeout(saveTimer);
        status.textContent = 'Saving…';
        try {
            const body = new URLSearchParams({
                action: 'app-document-save',
                csrf_token: csrf,
                document_id: root.dataset.documentId,
                title: titleInput.value,
                content: JSON.stringify(workbook),
                format: 'json'
            });
            const response = await fetch('api.php', { method: 'POST', body });
            const result = await response.json();
            if (!response.ok) throw new Error(result.error || 'Could not save this spreadsheet.');
            status.textContent = 'Saved';
        } catch (error) {
            status.textContent = 'Save failed';
            root.dataset.saveError = error.message;
        }
    };
    const scheduleSave = () => {
        status.textContent = 'Unsaved changes';
        clearTimeout(saveTimer);
        saveTimer = setTimeout(save, 700);
    };

    const renderTabs = () => {
        tabs.replaceChildren();
        workbook.sheets.forEach((sheet, index) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = sheet.name;
            button.classList.toggle('is-active', index === activeSheet);
            button.addEventListener('click', () => {
                activeSheet = index;
                renderTabs();
                renderGrid();
            });
            tabs.append(button);
        });
    };
    const renderGrid = () => {
        const sheet = currentSheet();
        sheet.cells ||= {};
        sheet.styles ||= {};
        grid.replaceChildren();
        const header = document.createElement('tr');
        const corner = document.createElement('th');
        corner.textContent = '';
        header.append(corner);
        for (let column = 1; column <= 12; column += 1) {
            const th = document.createElement('th');
            th.textContent = columnName(column);
            header.append(th);
        }
        const thead = document.createElement('thead');
        thead.append(header);
        const tbody = document.createElement('tbody');
        for (let row = 1; row <= 30; row += 1) {
            const tr = document.createElement('tr');
            const rowHeading = document.createElement('th');
            rowHeading.textContent = String(row);
            tr.append(rowHeading);
            for (let column = 1; column <= 12; column += 1) {
                const address = `${columnName(column)}${row}`;
                const td = document.createElement('td');
                td.contentEditable = 'true';
                td.spellcheck = false;
                td.dataset.cell = address;
                td.textContent = calculatedValue(address);
                const style = sheet.styles[address] || cellStyle(sheet.cells[address]);
                td.style.fontWeight = style.bold ? '700' : '';
                td.style.fontStyle = style.italic ? 'italic' : '';
                td.style.textAlign = style.align || '';
                if (style.color) td.style.color = style.color;
                if (style.background) td.style.backgroundColor = style.background;
                td.addEventListener('focus', () => {
                    selectedAddress = address;
                    const raw = cellValue(currentSheet().cells[address]);
                    if (raw.startsWith('=')) td.textContent = raw;
                });
                td.addEventListener('blur', () => {
                    td.textContent = calculatedValue(address);
                });
                tr.append(td);
            }
            tbody.append(tr);
        }
        grid.append(thead, tbody);
        renderFilter();
    };
    const renderFilter = () => {
        const query = filterInput.value.trim().toLowerCase();
        grid.querySelectorAll('tbody tr').forEach((row) => {
            const rowIndex = Number(row.firstElementChild.textContent);
            const rowText = [...row.querySelectorAll('td')].map((cell) => cell.textContent.toLowerCase()).join(' ');
            row.hidden = rowIndex > 1 && query !== '' && !rowText.includes(query);
        });
    };
    const exportCsv = () => {
        const rows = [];
        for (let row = 1; row <= 30; row += 1) {
            const values = [];
            for (let column = 1; column <= 12; column += 1) {
                const raw = cellValue(currentSheet().cells[`${columnName(column)}${row}`]);
                const value = raw.startsWith('=') ? calculatedValue(`${columnName(column)}${row}`) : raw;
                values.push(`"${value.replaceAll('"', '""')}"`);
            }
            rows.push(values.join(','));
        }
        const blob = new Blob([rows.join('\r\n')], { type: 'text/csv;charset=utf-8' });
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = `${titleInput.value || 'spreadsheet'}.csv`;
        link.click();
        URL.revokeObjectURL(link.href);
    };

    grid.addEventListener('input', (event) => {
        const cell = event.target.closest('[data-cell]');
        if (!cell) return;
        const address = cell.dataset.cell;
        const previous = currentSheet().cells[address];
        currentSheet().cells[address] = {
            value: cell.textContent.trim(),
            result: '',
            style: cellStyle(previous)
        };
        grid.querySelectorAll('td[data-cell]').forEach((formulaCell) => {
            if (formulaCell === cell) return;
            const value = cellValue(currentSheet().cells[formulaCell.dataset.cell]);
            if (value.startsWith('=')) formulaCell.textContent = calculatedValue(formulaCell.dataset.cell);
        });
        scheduleSave();
    });
    titleInput.addEventListener('input', scheduleSave);
    filterInput.addEventListener('input', renderFilter);
    root.querySelector('[data-sheet-add]').addEventListener('click', () => {
        if (workbook.sheets.length >= 20) return;
        const name = `Sheet${workbook.sheets.length + 1}`;
        workbook.sheets.push({ name, cells: {}, styles: {} });
        activeSheet = workbook.sheets.length - 1;
        renderTabs();
        renderGrid();
        scheduleSave();
    });
    root.querySelector('[data-sheet-bold]').addEventListener('click', () => setSelectedStyle('bold'));
    root.querySelector('[data-sheet-italic]').addEventListener('click', () => setSelectedStyle('italic'));
    root.querySelector('[data-sheet-sort]').addEventListener('click', () => {
        const column = window.prompt('Sort by column (A–L):', 'A');
        if (!column || !/^[A-L]$/i.test(column)) return;
        const rows = [];
        for (let row = 2; row <= 30; row += 1) {
            const values = {};
            for (let columnIndex = 1; columnIndex <= 12; columnIndex += 1) {
                const oldAddress = `${columnName(columnIndex)}${row}`;
                const value = currentSheet().cells[oldAddress];
                if (value !== undefined) values[columnName(columnIndex)] = value;
            }
            rows.push(values);
        }
        rows.sort((a, b) => String(cellValue(a[column.toUpperCase()])).localeCompare(String(cellValue(b[column.toUpperCase()])), undefined, { numeric: true }));
        rows.forEach((rowValues, index) => {
            const rowNumber = index + 2;
            for (let columnIndex = 1; columnIndex <= 12; columnIndex += 1) {
                const address = `${columnName(columnIndex)}${rowNumber}`;
                const item = rowValues[columnName(columnIndex)];
                if (item === undefined) delete currentSheet().cells[address];
                else currentSheet().cells[address] = item;
            }
        });
        renderGrid();
        scheduleSave();
    });
    root.querySelector('[data-sheet-csv]').addEventListener('click', exportCsv);
    root.querySelector('[data-sheet-xlsx]').addEventListener('click', () => {
        window.location.href = `api.php?action=document-export&id=${encodeURIComponent(root.dataset.documentId)}&format=xlsx`;
    });

    function setSelectedStyle(styleKey) {
        const address = selectedAddress;
        if (!address) return;
        const sheet = currentSheet();
        const cell = sheet.cells[address] ?? { value: '' };
        const style = { ...cellStyle(cell), [styleKey]: !cellStyle(cell)[styleKey] };
        sheet.styles[address] = style;
        sheet.cells[address] = { ...cell, style };
        renderGrid();
        scheduleSave();
    }

    renderTabs();
    renderGrid();
})();
