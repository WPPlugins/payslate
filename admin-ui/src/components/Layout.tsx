import { useEffect, useRef } from 'react';
import { NavLink, Outlet, useLocation } from 'react-router-dom';
import styles from './Layout.module.css';

export function Layout() {
  const location = useLocation();
  const focusOrigin = useRef<'pointer' | 'keyboard'>('pointer');

  useEffect(() => {
    const handleKeyDown = (event: KeyboardEvent) => {
      if (event.key === 'Tab' || event.key === 'Enter' || event.key === ' ') focusOrigin.current = 'keyboard';
    };
    const handlePointerDown = () => { focusOrigin.current = 'pointer'; };
    document.addEventListener('keydown', handleKeyDown, true);
    document.addEventListener('pointerdown', handlePointerDown, true);
    return () => {
      document.removeEventListener('keydown', handleKeyDown, true);
      document.removeEventListener('pointerdown', handlePointerDown, true);
    };
  }, []);

  useEffect(() => {
    let observer: MutationObserver | undefined;
    let focusTimer: number | undefined;
    const focusHeading = () => {
      const heading = document.querySelector<HTMLElement>('#payslate-app main [data-page-heading]');
      if (!heading) return false;
      heading.dataset.focusOrigin = focusOrigin.current;
      heading.focus({ preventScroll: true });
      return true;
    };

    focusTimer = window.setTimeout(() => {
      if (focusHeading()) return;
      observer = new MutationObserver(() => {
        if (focusHeading()) observer?.disconnect();
      });
      const page = document.querySelector('#payslate-app main');
      if (page) observer.observe(page, { childList: true, subtree: true });
    }, 50);

    return () => {
      if (focusTimer !== undefined) window.clearTimeout(focusTimer);
      observer?.disconnect();
    };
  }, [location.pathname]);

  return (
    <div className={styles.layout}>
      <nav className={styles.topnav} aria-label="PaySlate">
        <div className={styles.left}>
          <div className={styles.logo}>
            <span className={styles.logoIcon} aria-hidden="true">$</span>
            PaySlate
          </div>
          <span className={styles.sep}>/</span>
          <div className={styles.tabs}>
            <NavLink to="/invoices" end className={({ isActive }) => `${styles.tab} ${isActive ? styles.active : ''}`}>
              Invoices
            </NavLink>
            <NavLink to="/invoices/new" className={({ isActive }) => `${styles.tab} ${isActive ? styles.active : ''}`}>
              Create
            </NavLink>
            <NavLink to="/clients" end className={({ isActive }) => `${styles.tab} ${isActive ? styles.active : ''}`}>
              Clients
            </NavLink>
            <NavLink to="/subscriptions" className={({ isActive }) => `${styles.tab} ${isActive ? styles.active : ''}`}>
              Subscriptions
            </NavLink>
            <NavLink to="/settings" className={({ isActive }) => `${styles.tab} ${isActive ? styles.active : ''}`}>
              Settings
            </NavLink>
            <NavLink to="/license" className={({ isActive }) => `${styles.tab} ${isActive ? styles.active : ''}`}>
              License
            </NavLink>
          </div>
        </div>
      </nav>
      <main className={styles.page}>
        <Outlet />
      </main>
    </div>
  );
}
