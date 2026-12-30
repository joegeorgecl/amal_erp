import { useQueryClient } from '@tanstack/react-query'
import { CloudUpload, WifiOff } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { Button, ErrorNote, Sheet } from '../../components/ui'
import { money } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import { prepareOffline, sendBills, useOffline } from '../../lib/offline'

/** Runs on every page: sends saved bills, and notices when the internet is back. */
export function useSendBills() {
  const client = useQueryClient()
  const { offline } = useOffline()
  const was = useRef(offline)
  useEffect(() => {
    const run = () => void sendBills().then((any) => { if (any) void client.invalidateQueries() })
    prepareOffline()
    run()
    const timer = setInterval(run, 10_000)
    window.addEventListener('online', run)
    return () => { clearInterval(timer); window.removeEventListener('online', run) }
  }, [client])
  useEffect(() => { if (was.current && !offline) void client.invalidateQueries(); was.current = offline }, [offline, client])
}

/** On the till: is there internet, and what is still to be sent. Hidden while all is well. */
export function OfflineStatus() {
  const { t } = useI18n()
  const { offline, sending, bills } = useOffline()
  const [open, setOpen] = useState(false)
  if (!offline && !bills.length) return null
  const stuck = bills.some((b) => b.problem)
  return (
    <>
      <button type="button" role="status" onClick={() => setOpen(true)} className={`flex items-center gap-1.5 rounded-full px-3 py-1.5 font-semibold ${stuck ? 'bg-red-100 text-red-800' : 'bg-amber-100 text-amber-900'}`}>
        {offline ? <WifiOff size={16} /> : <CloudUpload size={16} />} {offline ? t('No internet') : t('Sending bills')}{bills.length > 0 && <span className="rounded-full bg-white/70 px-2 text-xs">{bills.length}</span>}
      </button>
      {open && <Sheet open onClose={() => setOpen(false)} title="Saved bills" footer={<Button variant="primary" disabled={sending || !bills.length} onClick={() => void sendBills()}>{sending ? '…' : t('Send bills now')}</Button>}>
        <p className="text-sm text-slate-600">{t(offline ? 'You can keep selling. Bills are saved on this computer and sent by themselves when the internet is back.' : 'The internet is back. These bills are being sent.')}</p>
        {offline && <p className="text-sm text-slate-600">{t('Not possible without internet: credit sales, products with serial numbers, held bills and closing the shift.')}</p>}
        {bills.length > 0 && <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800">{t('Do not clear the data of this browser before all bills are sent.')}</p>}
        <ul className="divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm">
          {bills.map((b) => <li key={b.uuid} className="px-4 py-3"><p className="flex justify-between gap-3"><span className="font-mono">{b.number}</span><span dir="ltr" className="font-medium">{money(b.currency, b.total)}</span></p><p className="text-xs text-slate-500">{new Date(b.sold_at).toLocaleString('en-GB', { dateStyle: 'short', timeStyle: 'short' })}</p><ErrorNote message={b.problem} /></li>)}
          {!bills.length && <li className="p-6 text-center text-slate-500">{t('No bills are waiting.')}</li>}
        </ul>
      </Sheet>}
    </>
  )
}
