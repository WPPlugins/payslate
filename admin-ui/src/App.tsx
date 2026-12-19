import { HashRouter, Routes, Route, Navigate, useLocation, useParams } from 'react-router-dom';
import { Layout } from './components/Layout';
import { InvoiceList } from './pages/InvoiceList';
import { SubscriptionsPage } from './pages/SubscriptionsPage';
import { InvoiceEditor } from './pages/InvoiceEditor';
import { ClientList } from './pages/ClientList';
import { ClientEditor } from './pages/ClientEditor';
import { SettingsPage } from './pages/SettingsPage';
import { ExportsPage } from './pages/ExportsPage';
import { LicensePage } from './pages/LicensePage';

function InvoiceRoute() {
  const { id } = useParams();
  return id && /^[1-9]\d*$/.test(id) ? <InvoiceEditor /> : <Navigate to="/invoices" replace />;
}

function ClientRoute() {
  const { id } = useParams();
  return id && /^[1-9]\d*$/.test(id) ? <ClientEditor /> : <Navigate to="/clients" replace />;
}

function UnknownRoute() {
  const location = useLocation();
  const destination = location.pathname.startsWith('/settings-') ? '/settings' : '/invoices';
  return <Navigate to={destination} replace />;
}

export function App() {
  return (
    <HashRouter>
      <Routes>
        <Route element={<Layout />}>
          <Route index element={<Navigate to="/invoices" replace />} />
          <Route path="/invoices" element={<InvoiceList />} />
          <Route path="/invoices/new" element={<InvoiceEditor />} />
          <Route path="/invoices/:id" element={<InvoiceRoute />} />
          <Route path="/clients" element={<ClientList />} />
          <Route path="/clients/new" element={<ClientEditor />} />
          <Route path="/clients/:id" element={<ClientRoute />} />
          <Route path="/subscriptions" element={<SubscriptionsPage />} />
          <Route path="/settings" element={<SettingsPage />} />
          <Route path="/exports" element={<ExportsPage />} />
          <Route path="/license" element={<LicensePage />} />
          <Route path="*" element={<UnknownRoute />} />
        </Route>
      </Routes>
    </HashRouter>
  );
}
