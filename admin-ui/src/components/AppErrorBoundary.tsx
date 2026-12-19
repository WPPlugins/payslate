import { Component, type ErrorInfo, type ReactNode } from 'react';
import styles from './AppErrorBoundary.module.css';

interface Props {
  children: ReactNode;
}

interface State {
  hasError: boolean;
}

export class AppErrorBoundary extends Component<Props, State> {
  state: State = { hasError: false };

  static getDerivedStateFromError(): State {
    return { hasError: true };
  }

  componentDidCatch(error: Error, info: ErrorInfo) {
    console.error('PaySlate could not render.', error, info.componentStack);
  }

  render() {
    if (this.state.hasError) {
      return (
        <main className={styles.shell}>
          <div className={styles.panel} role="alert">
            <span className={styles.icon} aria-hidden="true">!</span>
            <h1 tabIndex={-1} data-page-heading>PaySlate could not load</h1>
            <p>An unexpected problem interrupted this screen. Your saved data has not been changed.</p>
            <button type="button" onClick={() => window.location.reload()}>Reload PaySlate</button>
          </div>
        </main>
      );
    }

    return this.props.children;
  }
}
