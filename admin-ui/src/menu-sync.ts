/**
 * A screen's menu slug is its route with the plugin prefix, so a page added by
 * an add-on highlights correctly without being listed here. Invoices is the
 * parent menu itself and so carries no suffix.
 */
function menuSlugFor(hash: string): string {
  const section = hash.replace(/^\//, '').split('/')[0];
  if (section === '' || section === 'invoices') return '';
  return /^[a-z][a-z0-9-]{0,31}$/.test(section) ? `payslate-${section}` : '';
}

function syncAdminMenu(): void {
  const hash = window.location.hash.replace('#', '');
  const slug = menuSlugFor(hash);

  document.querySelectorAll<HTMLAnchorElement>('#adminmenu a[href*="page=payslate"]').forEach(link => {
    const item = link.closest('li');
    item?.classList.remove('current');
    link.classList.remove('current');
    link.removeAttribute('aria-current');
  });

  const selector = slug
    ? `#adminmenu a[href*="page=${slug}"]`
    : '#adminmenu a[href$="page=payslate"]';
  const active = document.querySelector<HTMLAnchorElement>(selector);
  if (active) {
    active.closest('li')?.classList.add('current');
    active.classList.add('current');
    active.setAttribute('aria-current', 'page');
  }
}

window.addEventListener('hashchange', syncAdminMenu);
syncAdminMenu();
