import { useCallback, useEffect, useRef, useState, useSyncExternalStore, type MouseEvent } from 'react';
import { createRoot } from 'react-dom/client';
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
const activationPage = location.pathname === '/activate';
if (activationPage) captureActivation(window, location, history);
const invitation = takeActivation(window);
const pages = new Set(['/account', '/login', '/activate']);
const resolveLink: ResolveAccountLink = destination => {
  if (destination === 'home' || destination === 'account') return { href: '/account', requirements: [] };
  if (destination === 'signIn') return { href: '/login', requirements: [] };
  return null;
};

function Account({ session, email }: { session: AccountSession; email: string }) {
  usePageTitle('Account');

  return <section aria-labelledby="account-title">
    <h1 id="account-title">Account</h1>
    <p>Signed in as {email}</p>
    <Button onClick={() => { void session.coordinator.logout(); }}>Sign out</Button>
  </section>;
}

function NotFound() {
  usePageTitle('Not Found');

  return <section aria-labelledby="not-found-title">
    <h1 id="not-found-title">Not Found</h1>
    <p>This page does not exist.</p>
  </section>;
}

type LocationProps = { path: string; navigate: (path: string, replace?: boolean) => void };

function Workspace({ session, path, navigate }: LocationProps & { session: AccountSession }) {
  const { coordinator, schemas, authority } = session;
  const progress = useSyncExternalStore(coordinator.subscribe, coordinator.getSnapshot);
  const principal = useAuthority(authority);
  useEffect(() => {
    if (progress.status === 'authenticated' && principal.status === 'authenticated' && path === '/login') {
      navigate('/account', true);
    }
  }, [progress.status, principal.status, path, navigate]);

  if (progress.status === 'network-degraded' || progress.status === 'conflict' || principal.status === 'error') {
    return <ContentState kind="error" title="Connection interrupted" message="Your account could not be verified."
      onRetry={() => { void (progress.status === 'authenticated' ? authority.load() : coordinator.restore()); }} />;
  }
  if (progress.status === 'unknown' || progress.status === 'restoring' || progress.status === 'logout'
      || (progress.status === 'authenticated' && principal.status !== 'authenticated')) {
    return <ContentState kind="loading" title="Checking your session" message="Waiting for the server." />;
  }
  if (principal.status === 'authenticated' && progress.status === 'authenticated') {
    return <Account session={session} email={principal.principal.email} />;
  }
  return <>
    {progress.signOutUnconfirmed && <p role="status">Signed out here; the server did not confirm sign-out.</p>}
    {path === '/account' && <p>Sign in to open your account.</p>}
    <LoginPage service={coordinator} schemas={schemas} />
  </>;
}

function SessionHost({ path, navigate }: LocationProps) {
  const { session, retired } = useAccountSession(startSession);
  if (path === '/activate' || !pages.has(path)) return null;
  if (retired) return <p><a href={location.pathname + location.search}>Reload this page</a> to resume securely.</p>;
  if (session) return <Workspace session={session} path={path} navigate={navigate} />;
  return <p role="status">Starting the console…</p>;
}

function App() {
  const [path, setPath] = useState(location.pathname);
  const [openedWorkspace, setOpenedWorkspace] = useState(!activationPage && pages.has(location.pathname));
  const main = useRef<HTMLElement>(null);
  const update = useCallback(() => {
    setPath(location.pathname);
    if (location.pathname !== '/activate' && pages.has(location.pathname)) setOpenedWorkspace(true);
  }, []);
  useEffect(() => {
    const discard = () => {
      if (discardActivationFragment(window, location, history)) {
        invitation.clear();
        window.dispatchEvent(new Event('fight:activation-retired'));
      }
    };
    window.addEventListener('popstate', update);
    window.addEventListener('hashchange', discard);
    return () => {
      window.removeEventListener('popstate', update);
      window.removeEventListener('hashchange', discard);
    };
  }, [update]);

  const navigate = useCallback((url: string, replace = false) => {
    if (replace) history.replaceState(null, '', url);
    else history.pushState(null, '', url);
    update();
    main.current?.focus();
  }, [update]);
  const follow = (event: MouseEvent<HTMLDivElement>) => {
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
    if (!(link instanceof HTMLAnchorElement) || link.target || link.hasAttribute('download')) return;
    const url = new URL(link.href);
    if (url.origin !== location.origin || !pages.has(url.pathname) || url.hash) return;
    event.preventDefault();
    if (url.href !== location.href) navigate(url.pathname + url.search);
  };

  return <BrandProvider brand={brand}><AccountLinksProvider resolve={resolveLink}>
    <div className="ui-shell" onClick={follow}>
      <a className="skip-link" href="#main-content">Skip to content</a>
      <header className="shell-header border-bottom">
        <div className="container shell-width shell-header-row"><BrandLink brand={brand} href="/account" /></div>
      </header>
      <main id="main-content" className="yii-console container shell-width py-5" ref={main} tabIndex={-1}>
        {path === '/activate' ? <ActivationJourney runtime={runtime} credential={invitation} /> : <nav aria-label="Console">
          <a href="/account" aria-current={path === '/account' ? 'page' : undefined}>Account</a>
          <a href="/login" aria-current={path === '/login' ? 'page' : undefined}>Sign in</a>
        </nav>}
        {!pages.has(path) && <NotFound />}
        {openedWorkspace && <SessionHost path={path} navigate={navigate} />}
      </main>
    </div>
  </AccountLinksProvider></BrandProvider>;
}

const mount = document.getElementById('account-app');
if (mount) {
  if (!secure) invitation.clear();
  createRoot(mount).render(secure ? <App /> : <main><h1>HTTPS required</h1><p>Open the configured secure console address.</p></main>);
}
