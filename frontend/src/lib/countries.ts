export const countries = [['SA', 'Saudi Arabia'], ['AE', 'United Arab Emirates'], ['BH', 'Bahrain'], ['KW', 'Kuwait'], ['OM', 'Oman'], ['QA', 'Qatar'], ['IN', 'India']].map(([value, label]) => ({ value, label }))
export const currencies = ['SAR', 'AED', 'BHD', 'KWD', 'OMR', 'QAR', 'INR'].map((c) => ({ value: c, label: c }))

export function money(currency: string, value: string | number | null | undefined) {
  const decimals = decimalsOf(currency)
  return value === null || value === undefined ? '–' : `${currency} ${Number(value).toLocaleString('en', { minimumFractionDigits: decimals, maximumFractionDigits: decimals })}`
}

export const decimalsOf = (currency: string) => (['BHD', 'KWD', 'OMR'].includes(currency) ? 3 : 2)

/** The figure without the currency, for tills and receipts. */
export function amount(currency: string, value: string | number) {
  const decimals = decimalsOf(currency)
  return Number(value).toLocaleString('en', { minimumFractionDigits: decimals, maximumFractionDigits: decimals })
}

/** "2.000" becomes "2". */
export const plain = (value: string | number) => String(value).replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '')
