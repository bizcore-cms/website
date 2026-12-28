<?php

declare(strict_types=1);

function bizcore_office_xml(string $value): string
{
    return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function bizcore_office_zip(array $files): string
{
    $local = '';
    $central = '';
    $offset = 0;
    $fileCount = 0;
    foreach ($files as $name => $contents) {
        $name = str_replace('\\', '/', (string) $name);
        $contents = (string) $contents;
        $compressed = gzdeflate($contents, 6);
        if ($compressed === false) {
            throw new RuntimeException('Could not package this export.');
        }
        $nameLength = strlen($name);
        $compressedLength = strlen($compressed);
        $contentsLength = strlen($contents);
        $checksum = crc32($contents);
        $localHeader = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 8, 0, 0, $checksum, $compressedLength, $contentsLength, $nameLength, 0);
        $local .= $localHeader . $name . $compressed;
        $central .= pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014b50,
            20,
            20,
            0,
            8,
            0,
            0,
            $checksum,
            $compressedLength,
            $contentsLength,
            $nameLength,
            0,
            0,
            0,
            0,
            0,
            $offset
        ) . $name;
        $offset += strlen($localHeader) + $nameLength + $compressedLength;
        $fileCount++;
    }
    return $local . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, $fileCount, $fileCount, strlen($central), strlen($local), 0);
}

function bizcore_office_docx_runs(DOMNode $node): string
{
    if ($node instanceof DOMText) {
        $text = $node->nodeValue ?? '';
        if ($text === '') {
            return '';
        }
        return '<w:r><w:t xml:space="preserve">' . bizcore_office_xml($text) . '</w:t></w:r>';
    }
    if (!$node instanceof DOMElement) {
        $runs = '';
        foreach ($node->childNodes as $child) {
            $runs .= bizcore_office_docx_runs($child);
        }
        return $runs;
    }
    if (strtolower($node->tagName) === 'br') {
        return '<w:r><w:br/></w:r>';
    }
    $runs = '';
    foreach ($node->childNodes as $child) {
        $runs .= bizcore_office_docx_runs($child);
    }
    $properties = match (strtolower($node->tagName)) {
        'b', 'strong' => '<w:b/>',
        'i', 'em' => '<w:i/>',
        'u' => '<w:u w:val="single"/>',
        default => '',
    };
    return $properties === '' || $runs === ''
        ? $runs
        : '<w:r><w:rPr>' . $properties . '</w:rPr><w:t xml:space="preserve">' . bizcore_office_xml(strip_tags($node->textContent)) . '</w:t></w:r>';
}

function bizcore_office_docx_block(DOMNode $node): string
{
    if (!$node instanceof DOMElement) {
        return '';
    }
    $tag = strtolower($node->tagName);
    if ($tag === 'table') {
        $rows = '';
        foreach ($node->getElementsByTagName('tr') as $row) {
            $cells = '';
            foreach ($row->childNodes as $cell) {
                if (!$cell instanceof DOMElement || !in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                    continue;
                }
                $cells .= '<w:tc><w:tcPr><w:tcW w:w="2400" w:type="dxa"/></w:tcPr><w:p>'
                    . bizcore_office_docx_runs($cell) . '</w:p></w:tc>';
            }
            if ($cells !== '') {
                $rows .= '<w:tr>' . $cells . '</w:tr>';
            }
        }
        return $rows === '' ? '' : '<w:tbl><w:tblPr><w:tblBorders>'
            . '<w:top w:val="single" w:sz="4" w:color="B8C0CC"/>'
            . '<w:left w:val="single" w:sz="4" w:color="B8C0CC"/>'
            . '<w:bottom w:val="single" w:sz="4" w:color="B8C0CC"/>'
            . '<w:right w:val="single" w:sz="4" w:color="B8C0CC"/>'
            . '<w:insideH w:val="single" w:sz="4" w:color="B8C0CC"/>'
            . '<w:insideV w:val="single" w:sz="4" w:color="B8C0CC"/>'
            . '</w:tblBorders></w:tblPr>' . $rows . '</w:tbl>';
    }
    if (in_array($tag, ['p', 'h1', 'h2', 'h3', 'li', 'blockquote'], true)) {
        $style = match ($tag) {
            'h1' => '<w:pStyle w:val="Heading1"/>',
            'h2' => '<w:pStyle w:val="Heading2"/>',
            'h3' => '<w:pStyle w:val="Heading3"/>',
            default => '',
        };
        $runs = $tag === 'li'
            ? '<w:r><w:t xml:space="preserve">• </w:t></w:r>' . bizcore_office_docx_runs($node)
            : bizcore_office_docx_runs($node);
        return '<w:p>' . ($style !== '' ? '<w:pPr>' . $style . '</w:pPr>' : '') . $runs . '</w:p>';
    }
    $blocks = '';
    foreach ($node->childNodes as $child) {
        $blocks .= bizcore_office_docx_block($child);
    }
    if ($blocks === '' && trim($node->textContent) !== '') {
        return '<w:p>' . bizcore_office_docx_runs($node) . '</w:p>';
    }
    return $blocks;
}

function bizcore_office_export_docx(string $title, string $html): string
{
    $document = new DOMDocument('1.0', 'UTF-8');
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $blocks = '';
    $root = $document->getElementsByTagName('div')->item(0);
    if ($root) {
        foreach ($root->childNodes as $node) {
            $blocks .= bizcore_office_docx_block($node);
        }
    }
    if ($blocks === '') {
        $blocks = '<w:p></w:p>';
    }
    $documentXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
        . '<w:body>' . $blocks
        . '<w:sectPr><w:pgSz w:w="12240" w:h="15840"/>'
        . '<w:pgMar w:top="1440" w:right="1440" w:bottom="1440" w:left="1440"/></w:sectPr>'
        . '</w:body></w:document>';
    return bizcore_office_zip([
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '</Types>',
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '</Relationships>',
        'word/document.xml' => $documentXml,
        'docProps/core.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" '
            . 'xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>' . bizcore_office_xml($title) . '</dc:title></cp:coreProperties>',
    ]);
}

function bizcore_office_column_index(string $letters): int
{
    $column = 0;
    foreach (str_split(strtoupper($letters)) as $letter) {
        $column = $column * 26 + ord($letter) - 64;
    }
    return $column;
}

function bizcore_office_export_xlsx(array $workbook): string
{
    $sheets = array_slice($workbook['sheets'] ?? [], 0, 20);
    if ($sheets === []) {
        throw new InvalidArgumentException('A workbook needs at least one sheet to export.');
    }
    $worksheetFiles = [];
    $workbookSheets = '';
    $relationships = '';
    $contentTypes = '';
    foreach ($sheets as $index => $sheet) {
        $sheetNumber = $index + 1;
        $sheetName = trim((string) ($sheet['name'] ?? 'Sheet ' . $sheetNumber));
        $sheetName = mb_substr($sheetName !== '' ? $sheetName : 'Sheet ' . $sheetNumber, 0, 31);
        $workbookSheets .= '<sheet name="' . bizcore_office_xml($sheetName) . '" sheetId="' . $sheetNumber . '" r:id="rId' . $sheetNumber . '"/>';
        $relationships .= '<Relationship Id="rId' . $sheetNumber . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $sheetNumber . '.xml"/>';
        $contentTypes .= '<Override PartName="/xl/worksheets/sheet' . $sheetNumber . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $cells = is_array($sheet['cells'] ?? null) ? $sheet['cells'] : [];
        $rows = [];
        foreach (array_slice($cells, 0, 5000, true) as $address => $rawCell) {
            if (!preg_match('/^([A-Z]{1,3})([1-9][0-9]{0,3})$/i', (string) $address, $match)) {
                continue;
            }
            $rowNumber = (int) $match[2];
            $columnIndex = bizcore_office_column_index($match[1]);
            if ($rowNumber > 1000 || $columnIndex > 128) {
                continue;
            }
            $cell = is_array($rawCell) ? $rawCell : ['value' => $rawCell];
            $value = (string) ($cell['value'] ?? '');
            if ($value === '') {
                continue;
            }
            $reference = strtoupper($match[1]) . $rowNumber;
            if (str_starts_with($value, '=')) {
                $formula = substr($value, 1);
                if (!preg_match('/^[A-Za-z0-9_!$():.,+\-*\/% ]{1,300}$/', $formula)) {
                    throw new InvalidArgumentException('A spreadsheet formula cannot be exported safely.');
                }
                $cached = $cell['result'] ?? '';
                $rows[$rowNumber][$columnIndex] = '<c r="' . $reference . '"><f>'
                    . bizcore_office_xml($formula) . '</f><v>' . bizcore_office_xml((string) $cached) . '</v></c>';
            } elseif (is_numeric($value)) {
                $rows[$rowNumber][$columnIndex] = '<c r="' . $reference . '"><v>' . bizcore_office_xml($value) . '</v></c>';
            } else {
                $rows[$rowNumber][$columnIndex] = '<c r="' . $reference . '" t="inlineStr"><is><t xml:space="preserve">'
                    . bizcore_office_xml($value) . '</t></is></c>';
            }
        }
        $sheetRows = '';
        ksort($rows);
        foreach ($rows as $rowNumber => $rowCells) {
            ksort($rowCells);
            $sheetRows .= '<row r="' . (int) $rowNumber . '">' . implode('', $rowCells) . '</row>';
        }
        $worksheetFiles['xl/worksheets/sheet' . $sheetNumber . '.xml'] =
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetData>' . $sheetRows . '</sheetData></worksheet>';
    }
    $files = [
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . $contentTypes . '</Types>',
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'
            . $workbookSheets . '</sheets><calcPr calcMode="auto" fullCalcOnLoad="1" forceFullCalc="1"/></workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $relationships . '</Relationships>',
    ];
    return bizcore_office_zip(array_merge($files, $worksheetFiles));
}
