/**
 * Totals for the bill on screen. The server calculates again and refuses a sale whose total differs,
 * so this must round exactly like SaleCalculator.php. Whole numbers only: floats cannot hold money.
 */
export type CalcLine = { price: string; quantity: string; discount: string; rate: string; includesTax: boolean }
export type Totals = { lines: { gross: bigint; discount: bigint; net: bigint; tax: bigint; total: bigint }[]; discount: bigint; net: bigint; tax: bigint; total: bigint; discountable: bigint; valid: boolean }

/** "12.5" with 3 places becomes 12500n. Anything that is not a plain number counts as zero. */
export function scale(value: string, places: number): bigint {
  const match = /^(\d*)(?:\.(\d*))?$/.exec(value.trim())
  if (!match) return 0n
  const decimals = (match[2] ?? '').padEnd(places + 1, '0')
  const whole = BigInt((match[1] || '0') + decimals.slice(0, places))
  return decimals[places] >= '5' ? whole + 1n : whole
}

const mulDiv = (a: bigint, b: bigint, c: bigint) => (a * b * 2n + c) / (c * 2n)

function tax(amount: bigint, rate: bigint, included: boolean): [bigint, bigint] {
  if (included) {
    const net = mulDiv(amount, 100000n, 100000n + rate)
    return [net, amount - net]
  }
  return [amount, mulDiv(amount, rate, 100000n)]
}

export function calculate(lines: CalcLine[], billDiscount: string, places: number): Totals {
  const bill = scale(billDiscount, places)
  const unit = 10n ** BigInt(places)
  const start = lines.map((l) => {
    const gross = mulDiv(scale(l.price, 3) * scale(l.quantity, 3), unit, 1000000n)
    return { gross, own: scale(l.discount, places) }
  })
  const discountable = start.reduce((s, l) => s + l.gross - l.own, 0n)
  const valid = start.every((l) => l.own <= l.gross) && bill <= discountable
  const out: Totals = { lines: [], discount: 0n, net: 0n, tax: 0n, total: 0n, discountable, valid }
  let before = 0n
  start.forEach(({ gross, own }, i) => {
    const after = before + gross - own
    const discount = own + (valid && discountable > 0n ? mulDiv(bill, after, discountable) - mulDiv(bill, before, discountable) : 0n)
    before = after
    const [net, vat] = tax(valid ? gross - discount : gross, scale(lines[i].rate, 3), lines[i].includesTax)
    out.lines.push({ gross, discount, net, tax: vat, total: net + vat })
    out.discount += discount
    out.net += net
    out.tax += vat
    out.total += net + vat
  })
  return out
}

/** Today's special price, when it is lower than what this customer usually pays. The same rule as SaleService::unitPrice(). */
export const lowest = (usual: string, special: string | null | undefined) => (special && scale(special, 3) < scale(usual, 3) ? special : usual)

/** What is added to a total to reach an amount that can be paid in coins. The same rule as SaleCalculator::rounding(). */
export type RoundOff = { round_to?: string; round_mode?: string }
export function rounding(total: bigint, { round_to = '0', round_mode }: RoundOff, places: number): bigint {
  const step = scale(round_to, places)
  if (step <= 0n) return 0n
  const rounded = (round_mode === 'down' ? total / step : mulDiv(total, 1n, step)) * step
  return rounded === 0n ? 0n : rounded - total
}

/** The lowest price of a line whose discounts went too far, or null. The same rule as SaleService::checkMinimum(). */
export function belowMinimum(line: Totals['lines'][number] | undefined, quantity: string, usual: string, minimum: string | null | undefined, places: number): string | null {
  if (!line || minimum === null || minimum === undefined) return null
  const lowest = scale(usual, 3) < scale(minimum, 3) ? usual : minimum
  return line.gross - line.discount < mulDiv(scale(lowest, 3) * scale(quantity, 3), 10n ** BigInt(places), 1000000n) ? lowest : null
}

export function unscale(value: bigint, places: number): string {
  if (value < 0n) return `-${unscale(-value, places)}`
  const digits = value.toString().padStart(places + 1, '0')
  return `${digits.slice(0, -places)}.${digits.slice(-places)}`
}

/** "5" is an amount, "10%" a share of the base. */
export function discountAmount(input: string, base: bigint, places: number): string {
  const text = input.trim()
  return text.endsWith('%') ? unscale(mulDiv(base, scale(text.slice(0, -1), 3), 100000n), places) : text || '0'
}
