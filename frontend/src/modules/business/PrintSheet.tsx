import type { ReactNode } from 'react'
import { ar } from '../../lib/i18n'
import type { BankDetails } from '../pos/types'
import { useBranches, useCompany } from './data'

export type PrintColumn<T> = { header: string; cell: (row: T, index: number) => ReactNode; number?: boolean }
type Letterhead = { name: string; name_ar: string | null; vat_number?: string | null; registration_number?: string | null; country_code?: string }

/** The branch's paper. Without a branch: that of the first one. The sizes are in index.css. */
function usePaper(branch: string | null | undefined) {
  const { company } = useCompany()
  const mine = useBranches().data?.filter((b) => b.company_id === company.id) ?? []
  return { a4: 'print-a4', a5: 'print-a5', dot: 'print-dot', 'dot-half': 'print-dot print-dot-half' }[(mine.find((b) => b.name === branch) ?? mine[0])?.document_paper ?? 'a4']
}

/** A page with the company's heading, on the paper of the branch. Labels are in English and Arabic, whatever language the screen uses. */
export function PrintSheet<T extends { id: number }>({ title, branch, remark, number, company, address, party, facts, columns, rows, totals = [], note, terms, bank, sign }: {
  title: string; branch: string | null | undefined; remark?: string; number: string; company?: Letterhead; address?: (string | null | undefined)[]
  party?: { label: string; name: string; lines?: (string | null | undefined)[] }
  facts: [string, ReactNode][]; columns: PrintColumn<T>[]; rows: T[]; totals?: [string, ReactNode][]; note?: string | null; terms?: string | null; bank?: BankDetails; sign?: string[]
}) {
  const here = useCompany().company
  const paper = usePaper(branch)
  const head = company ?? here
  const arabic = head.country_code !== 'IN'
  const both = (text: string) => <>{text}{arabic && ar[text] && <> <bdi className="font-normal">{ar[text]}</bdi></>}</>
  const pay = bank && (bank.bank_iban || bank.bank_account_number) ? ([
    ['Bank name', bank.bank_name], ['Account holder', bank.bank_account_name || head.name], ['Account number', bank.bank_account_number], ['IBAN', bank.bank_iban?.replace(/(.{4})(?=.)/g, '$1 ')], ['SWIFT or IFSC code', bank.bank_swift],
  ] as [string, string | null | undefined][]).filter(([, v]) => v) : []
  const side = address ?? [here.address, here.city, here.phone]
  return (
    <div dir="ltr" className={`${paper} bg-white text-[12px] leading-normal text-black`}>
      <header className="flex items-start justify-between gap-6 border-b-2 border-black pb-4">
        <div>
          <p className="text-xl font-bold">{head.name}</p>
          {arabic && head.name_ar && <p className="text-lg font-bold"><bdi>{head.name_ar}</bdi></p>}
          <p>{side.filter(Boolean).join(', ')}</p>
          {head.vat_number && <p>{both('VAT number')}: {head.vat_number}</p>}
          {head.registration_number && <p>{both('Registration number')}: {head.registration_number}</p>}
        </div>
        <div className="text-end">
          <p className="text-xl font-bold">{title}</p>
          {arabic && ar[title] && <p className="text-lg font-bold"><bdi>{ar[title]}</bdi></p>}
          <p className="mt-1 font-mono text-sm">{number}</p>
          {remark && <p>{both(remark)}</p>}
        </div>
      </header>
      <section className="my-5 grid grid-cols-2 gap-6">
        <div>{party && <><p className="text-slate-600">{both(party.label)}</p><p className="text-sm font-bold">{party.name}</p>{party.lines?.filter(Boolean).map((l) => <p key={l}>{l}</p>)}</>}</div>
        <table className="ms-auto h-min"><tbody>{facts.filter(([, v]) => v).map(([k, v]) => <tr key={k}><td className="pe-4 text-slate-600">{both(k)}</td><td className="text-end font-semibold">{v}</td></tr>)}</tbody></table>
      </section>
      {rows.length > 0 && <table className="w-full border-collapse">
        <thead><tr className="border-y border-black bg-slate-100">
          <th className="p-2 text-start">#</th>
          {columns.map((c) => <th key={c.header} className={`p-2 align-bottom ${c.number ? 'text-end' : 'text-start'}`}>{c.header}{arabic && ar[c.header] && <span className="block font-normal"><bdi>{ar[c.header]}</bdi></span>}</th>)}
        </tr></thead>
        <tbody>{rows.map((r, i) => (
          <tr key={r.id} className="break-inside-avoid border-b border-slate-300 align-top">
            <td className="p-2">{i + 1}</td>
            {columns.map((c) => <td key={c.header} className={`p-2 ${c.number ? 'text-end whitespace-nowrap tabular-nums' : ''}`}>{c.cell(r, i)}</td>)}
          </tr>
        ))}</tbody>
      </table>}
      {totals.length > 0 && (
        <table className="print-totals ms-auto mt-4 min-w-72 break-inside-avoid"><tbody>
          {totals.map(([k, v]) => <tr key={k} className={k === 'Total' ? 'border-y-2 border-black text-sm font-bold' : ''}><td className="py-1 pe-6">{both(k)}</td><td className="py-1 text-end tabular-nums">{v}</td></tr>)}
        </tbody></table>
      )}
      {note && <p className="mt-6 whitespace-pre-line"><b>{both('Note')}:</b> {note}</p>}
      {terms && <div className="mt-6 break-inside-avoid"><p className="font-bold">{both('Terms and conditions')}</p><p dir="auto" className="whitespace-pre-line">{terms}</p></div>}
      {pay.length > 0 && <div className="mt-6 break-inside-avoid"><p className="font-bold">{both('Bank details')}</p><table><tbody>{pay.map(([k, v]) => <tr key={k}><td className="pe-4 text-slate-600">{both(k)}</td><td className="font-semibold">{v}</td></tr>)}</tbody></table></div>}
      {sign && <div className="print-sign mt-16 flex justify-between gap-10 break-inside-avoid">{sign.map((s) => <p key={s} className="flex-1 border-t border-black pt-1 text-center">{both(s)}</p>)}</div>}
    </div>
  )
}

/** A product with its Arabic name below. */
export const Both = ({ line }: { line: { name: string; name_ar?: string | null; serials?: string[] } }) => <>{line.name}{line.name_ar && <span className="block text-slate-600"><bdi>{line.name_ar}</bdi></span>}{!!line.serials?.length && <span className="block text-[10px] break-words text-slate-600">S/N: <bdi>{line.serials.join(', ')}</bdi></span>}</>
