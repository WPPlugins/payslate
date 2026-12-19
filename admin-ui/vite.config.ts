import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import { resolve } from 'path';

export default defineConfig({
  plugins: [
    react(),
    {
      name: 'react-error-links',
      generateBundle(_, bundle) {
        for (const file of Object.values(bundle)) {
          if (file.type !== 'chunk') continue;
          // Keep React's dynamic error code as its own path segment.
          file.code = file.code.replace(
            /"(https:\/\/react\.dev\/errors)\/"\+([A-Za-z_$][\w$]*)\b/g,
            '["$1",$2].join("/")',
          );
        }
      },
    },
  ],
  build: {
    outDir: resolve(__dirname, '../assets/dist'),
    emptyOutDir: true,
    cssCodeSplit: false,
    rollupOptions: {
      input: resolve(__dirname, 'src/main.tsx'),
      output: {
        entryFileNames: 'payslate-admin.js',
        assetFileNames: (info) => {
          if (info.name?.endsWith('.css')) return 'payslate-admin.css';
          return 'assets/[name]-[hash].[ext]';
        },
      },
    },
  },
  server: {
    port: 5173,
    origin: 'http://localhost:5173',
  },
});
