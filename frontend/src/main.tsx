import './lib/http'
import { QueryClient, QueryClientProvider, useQuery } from '@tanstack/react-query'
import axios from 'axios'
import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import { BrowserRouter } from 'react-router'
import './index.css'
import { api, session } from './lib/api'
import { I18nProvider } from './lib/i18n'
import { Activate, SignIn } from './modules/auth/SignIn'
import { BusinessApp } from './modules/business/BusinessApp'
import { PlatformApp } from './modules/platform/PlatformApp'

type Context = { mode: 'platform' | 'tenant' | 'unknown'; name: string | null; status?: string }

const Message = ({ title, text }: { title: string; text: string }) => (
  <div className="grid min-h-screen place-items-center p-6 text-center"><div><h1 className="text-2xl font-bold">{title}</h1><p className="mt-2 text-slate-600">{text}</p></div></div>
)

/** One application serves everybody: the domain decides whether this is the platform or a customer's business. */
function App() {
  const { data, error } = useQuery({
    queryKey: ['context'],
    staleTime: Infinity,
    queryFn: async () => (await api.get<Context>('context', { validateStatus: (s) => s === 200 || s === 404 })).data,
  })
  if (error) return <Message title="Cannot connect" text={axios.isAxiosError(error) ? 'The server is not responding. Please try again.' : 'Something went wrong.'} />
  if (!data) return null
  if (data.mode === 'platform') return session.get() ? <PlatformApp name={data.name!} /> : <SignIn name={`${data.name} · Super Admin`} path="platform/login" emailOnly />
  if (data.mode !== 'tenant') return <Message title="Business not found" text="Check the web address, or contact support." />
  if (data.status === 'suspended' || data.status === 'deactivated') return <Message title={data.name!} text="This account is suspended. Please contact support." />
  if (data.status !== 'active') return <Message title={data.name!} text="This business is still being set up. Please try again soon." />
  if (window.location.pathname === '/activate') return <Activate name={data.name!} />
  return session.get() ? <BusinessApp name={data.name!} /> : <SignIn name={data.name!} path="login" />
}

const client = new QueryClient({ defaultOptions: { queries: { retry: 1, staleTime: 15_000 } } })

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <QueryClientProvider client={client}>
      <I18nProvider>
        <BrowserRouter><App /></BrowserRouter>
      </I18nProvider>
    </QueryClientProvider>
  </StrictMode>,
)
