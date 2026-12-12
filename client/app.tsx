import { useEffect, useRef, useState, useSyncExternalStore, type MouseEvent } from 'react';
import { createRoot } from 'react-dom/client';
import {
  BrowserRouter, NavLink, Outlet, Route, Routes, useLocation, useMatch, useNavigate,
  useNavigationType, useOutletContext,
} from 'react-router';
import {
  AccountLinksProvider, ActivationJourney, LoginPage, captureActivation, createAccountSession,
  discardActivationFragment, takeActivation, useAccountSession, useAuthority,
  type AccountSession, type ApiConfiguration, type ResolveAccountLink,
} from '@fight-systems/react-foundation/account';
import { BrandLink, BrandProvider, Button, ContentState, usePageTitle } from '@fight-systems/react-foundation/controls';
import '@fight-systems/react-foundation/styles.css';
import './host.css';

const runtime: ApiConfiguration = { schemaVersion: 2, apiBasePath: '/api/v1' };
const brand = { name: 'Fight Yii Console' };
const startSession = () => createAccountSession(runtime, () => ({ clear() {}, dispose() {} }));
const secure = location.protocol === 'https:' && window.isSecureContext;
if (location.pathname === '/activate') captureActivation(window, location, history);
const invitation = takeActivation(window);
const resolveLink: ResolveAccountLink = destination => {
  if (destination === 'home' || destination === 'account') return { href: '/account', requirements: [] };
  if (destination === 'signIn') return { href: '/login', requirements: [] };
  return null;
};

function Account({ coordinator, email }: { coordinator: AccountSession['coordinator']; email: string }) {
  usePageTitle('Account');

  return <section aria-labelledby="account-title">
    <h1 id="account-title">Account</h1>
    <p>Signed in as {email}</p>
    <Button onClick={() => { void coordinator.logout(); }}>Sign out</Button>
  </section>;
}

function NotFound() {
  usePageTitle('Not Found');

  return <section aria-labelledby="not-found-title">
    <h1 id="not-found-title">Not Found</h1>
    <p>This page does not exist.</p>
  </section>;
}

type WorkspaceSession = Pick<AccountSession, 'coordinator' | 'schemas' | 'authority'>;

function Workspace({ session, signIn }: { session: WorkspaceSession; signIn: boolean }) {
  const navigate = useNavigate();
  const { coordinator, schemas, authority } = session;
  const progress = useSyncExternalStore(coordinator.subscribe, coordinator.getSnapshot);
  const principal = useAuthority(authority);
  useEffect(() => {
    if (progress.status === 'authenticated' && principal.status === 'authenticated' && signIn) {
      void navigate('/account', { replace: true });
    }
  }, [progress.status, principal.status, signIn, navigate]);

  if (progress.status === 'network-degraded' || progress.status === 'conflict' || principal.status === 'error') {
    return <ContentState kind="error" title="Connection interrupted" message="Your account could not be verified."
      onRetry={() => { void (progress.status === 'authenticated' ? authority.load() : coordinator.restore()); }} />;
  }
  if (progress.status === 'unknown' || progress.status === 'restoring' || progress.status === 'logout'
      || (progress.status === 'authenticated' && principal.status !== 'authenticated')) {
    return <ContentState kind="loading" title="Checking your session" message="Waiting for the server." />;
  }
  if (principal.status === 'authenticated' && progress.status === 'authenticated') {
    return <Account coordinator={coordinator} email={principal.principal.email} />;
  }
  return <>
    {progress.signOutUnconfirmed && <p role="status">Signed out here; the server did not confirm sign-out.</p>}
    {!signIn && <p>Sign in to open your account.</p>}
    <LoginPage service={coordinator} schemas={schemas} />
  </>;
}

function WorkspacePage({ signIn = false }: { signIn?: boolean }) {
  const { session, retired } = useOutletContext<{ session: WorkspaceSession | null; retired: boolean }>();
  const { pathname, search } = useLocation();
  if (retired) return <p><a href={pathname + search} data-reload-document>Reload this page</a> to resume securely.</p>;
  if (session) return <Workspace session={session} signIn={signIn} />;
  return <p role="status">Starting the console…</p>;
}

function SessionHost() {
  const account = useAccountSession(startSession);
  return <Outlet context={account} />;
}

function Pages() {
  const account = useMatch('/account');
  const signIn = useMatch('/login');
  const inWorkspace = account !== null || signIn !== null;
  // Start on the first workspace visit and keep that owner across all child routes.
  const [openedWorkspace, setOpenedWorkspace] = useState(inWorkspace);
  useEffect(() => {
    if (inWorkspace) setOpenedWorkspace(true);
  }, [inWorkspace]);
  return openedWorkspace || inWorkspace ? <SessionHost /> : <Outlet />;
}

function App() {
  const navigate = useNavigate();
  const { hash, key } = useLocation();
  const navigationType = useNavigationType();
  const isActivation = useMatch('/activate') !== null;
  const main = useRef<HTMLElement>(null);
  useEffect(() => {
    if (navigationType !== 'POP' && !hash) main.current?.focus();
  }, [hash, key, navigationType]);
  useEffect(() => {
    const discard = () => {
      if (discardActivationFragment(window, location, history)) {
        invitation.clear();
        window.dispatchEvent(new Event('fight:activation-retired'));
      }
    };
    window.addEventListener('hashchange', discard);
    return () => window.removeEventListener('hashchange', discard);
  }, []);

  // Shared account controls still render plain anchors. Leave document and fragment links to the browser.
  const follow = (event: MouseEvent<HTMLDivElement>) => {
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
    if (!(link instanceof HTMLAnchorElement) || link.target || link.relList.contains('external') ||
        link.hasAttribute('download') || link.hasAttribute('data-reload-document')) return;
    const url = new URL(link.href);
    if (url.protocol !== location.protocol || url.origin !== location.origin ||
        url.pathname.startsWith('//') || url.hash) return;
    event.preventDefault();
    if (url.href !== location.href) void navigate(url.pathname + url.search);
  };

  return <BrandProvider brand={brand}><AccountLinksProvider resolve={resolveLink}>
    <div className="ui-shell" onClick={follow}>
      <a className="skip-link" href="#main-content">Skip to content</a>
      <header className="shell-header border-bottom">
        <div className="container shell-width shell-header-row"><BrandLink brand={brand} href="/account" /></div>
      </header>
      <main id="main-content" className="yii-console container shell-width py-5" ref={main} tabIndex={-1}>
        {!isActivation && <nav aria-label="Console">
          <NavLink to="/account" end>Account</NavLink>
          <NavLink to="/login" end>Sign in</NavLink>
        </nav>}
        <Routes>
          <Route element={<Pages />}>
            <Route path="/account" element={<WorkspacePage />} />
            <Route path="/login" element={<WorkspacePage signIn />} />
            <Route path="/activate" element={<ActivationJourney runtime={runtime} credential={invitation} />} />
            <Route path="*" element={<NotFound />} />
          </Route>
        </Routes>
      </main>
    </div>
  </AccountLinksProvider></BrandProvider>;
}

const mount = document.getElementById('account-app');
if (mount) {
  if (!secure) invitation.clear();
  createRoot(mount).render(secure ? <BrowserRouter><App /></BrowserRouter>
    : <main><h1>HTTPS required</h1><p>Open the configured secure console address.</p></main>);
}
