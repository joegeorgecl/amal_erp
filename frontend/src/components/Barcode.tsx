// Code 128: each symbol as the widths of its bars and spaces. 103-105 start, 106 stops.
const patterns = ('212222,222122,222221,121223,121322,131222,122213,122312,132212,221213,221312,231212,112232,122132,122231,113222,123122,123221,223211,221132,221231,213212,223112,312131,311222,321122,321221,312212,322112,322211,' +
  '212123,212321,232121,111323,131123,131321,112313,132113,132311,211313,231113,231311,112133,112331,132131,113123,113321,133121,313121,211331,231131,213113,213311,213131,311123,311321,331121,312113,312311,332111,' +
  '314111,221411,431111,111224,111422,121124,121421,141122,141221,112214,112412,122114,122411,142112,142211,241211,221114,413111,241112,134111,111242,121142,121241,114212,124112,124211,411212,421112,421211,212141,' +
  '214121,412121,111143,111341,131141,114113,114311,411113,411311,113141,114131,311141,411131,211412,211214,211232,2331112').split(',')

/** The symbols of a text, or null when it has characters a barcode cannot hold. Pairs of digits take half the space. */
export function code128(text: string): string[] | null {
  if (!/^[ -~]+$/.test(text)) return null
  const codes: number[] = []
  const pairs = /^\d{4,}$/.test(text) ? text.length - (text.length % 2) : 0
  if (pairs) {
    codes.push(105)
    for (let i = 0; i < pairs; i += 2) codes.push(Number(text.slice(i, i + 2)))
    if (pairs < text.length) codes.push(100) // continue in letters and digits
  } else codes.push(104)
  for (const c of text.slice(pairs)) codes.push(c.charCodeAt(0) - 32)
  codes.push(codes.reduce((sum, c, i) => sum + c * Math.max(i, 1), 0) % 103, 106)
  return codes.map((c) => patterns[c])
}

/** Bars as wide as the space they get, with the empty margin that scanners need on both sides. */
export function Barcode({ text, className }: { text: string; className?: string }) {
  const symbols = code128(text)
  if (!symbols) return null
  let x = 10
  const bars: string[] = []
  symbols.join('').split('').forEach((w, i) => { if (i % 2 === 0) bars.push(`M${x} 0h${w}v1h-${w}z`); x += Number(w) })
  return <svg role="img" aria-label={text} viewBox={`0 0 ${x + 10} 1`} preserveAspectRatio="none" shapeRendering="crispEdges" className={className}><path d={bars.join('')} fill="black" /></svg>
}
