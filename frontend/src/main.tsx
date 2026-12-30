import './lib/http'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import { BrowserRouter } from 'react-router'
import './index.css'
import { isPlatform, session } from './lib/api'
import { I18nProvider } from './lib/i18n'
import { Activate, SignIn } from './modules/auth/SignIn'
import { BusinessApp } from './modules/business/BusinessApp'
import { PlatformApp } from './modules/platform/PlatformApp'

const NAME = 'POS ERP'

/** One address serves everybody: Super Admin works under /admin, and shops sign in with their Shop ID. */
function App() {
  if (isPlatform) return session.active ? <PlatformApp /> : <SignIn name={`${NAME} · Super Admin`} />
  if (window.location.pathname === '/activate') return <Activate name={NAME} />
  return session.active ? <BusinessApp /> : <SignIn name={NAME} />
}

// 'always': the till has its own answer to a lost connection, so requests must not be held back.
const client = new QueryClient({ defaultOptions: { queries: { retry: 1, staleTime: 15_000, networkMode: 'always' }, mutations: { networkMode: 'always' } } })

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <QueryClientProvider client={client}>
      <I18nProvider>
        <BrowserRouter basename={isPlatform ? '/admin' : undefined}><App /></BrowserRouter>
      </I18nProvider>
    </QueryClientProvider>
  </StrictMode>,
)
