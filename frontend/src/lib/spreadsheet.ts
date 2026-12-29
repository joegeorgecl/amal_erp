/** Reading and writing Excel files in the browser. The two libraries are loaded only when somebody needs them. */

/** Every row of the first sheet, as text. */
export async function readFile(file: File): Promise<string[][]> {
  if (/\.csv$/i.test(file.name)) return readCsv(await file.arrayBuffer())
  if (!/\.xlsx$/i.test(file.name)) throw new Error('Choose an Excel file (.xlsx) or a .csv file.')
  try {
    const { readSheet } = await import('read-excel-file/web-worker')
    return (await readSheet(file)).map((row) => row.map((v) => (v === null || v === undefined ? '' : v instanceof Date ? v.toISOString().slice(0, 10) : String(v))))
  } catch {
    throw new Error('This file could not be read. Open it in Excel, save it again as .xlsx, and try once more.')
  }
}

function readCsv(bytes: ArrayBuffer): string[][] {
  let text: string
  // Excel on an Arabic computer saves .csv files in an old format that is not UTF-8.
  try { text = new TextDecoder('utf-8', { fatal: true }).decode(bytes) } catch { text = new TextDecoder('windows-1256').decode(bytes) }
  const first = text.split('\n', 1)[0]
  const comma = [',', ';', '\t'].sort((a, b) => first.split(b).length - first.split(a).length)[0]
  const rows: string[][] = [[]]
  let cell = '', quoted = false
  const end = () => { rows[rows.length - 1].push(cell); cell = '' }
  for (let i = 0; i < text.length; i++) {
    const c = text[i]
    if (quoted) { if (c !== '"') cell += c; else if (text[i + 1] === '"') { cell += c; i++ } else quoted = false }
    else if (c === '"' && !cell) quoted = true
    else if (c === comma) end()
    else if (c === '\n') { end(); rows.push([]) }
    else if (c !== '\r') cell += c
  }
  end()
  return rows
}

export type Sheet = { name: string; widths: number[]; rows: (string | number | null)[][] }

export async function saveFile(name: string, sheets: Sheet[]) {
  const { default: write } = await import('write-excel-file/browser')
  // Text is marked as text, so Excel keeps long barcodes and never runs a name that begins like a formula.
  const cell = (v: string | number | null, head: boolean) => (v === null || v === '' ? null : typeof v === 'number' ? { value: v, type: Number } : { value: v, type: String, format: '@', ...(head && { fontWeight: 'bold' as const, backgroundColor: '#e2f3f0' }) })
  await write(sheets.map((s) => ({ sheet: s.name, stickyRowsCount: 1, columns: s.widths.map((width) => ({ width })), data: s.rows.map((r, i) => r.map((v) => cell(v, i === 0))) }))).toFile(`${name}.xlsx`)
}
