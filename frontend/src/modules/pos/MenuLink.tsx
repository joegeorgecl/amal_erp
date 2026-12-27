import { ArrowLeft } from 'lucide-react'
import { Link } from 'react-router'
import { useI18n } from '../../lib/i18n'

/** The way out of the till. The bill being made is kept, so nothing is lost. */
export function MenuLink({ to }: { to: string }) {
  const { t } = useI18n()
  return <Link to={to} className="flex h-10 shrink-0 items-center gap-2 rounded-md border border-slate-200 bg-white px-4 text-sm font-semibold hover:bg-brand-soft"><ArrowLeft size={18} className="text-brand rtl:rotate-180" /> {t('Back to menu')}</Link>
}
