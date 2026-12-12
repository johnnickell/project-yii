import { defineConfig } from 'vite';

export default defineConfig({
  base: '/dist/',
  build: {
    outDir: '../public/dist',
    emptyOutDir: true,
    manifest: true,
    rollupOptions: { input: 'app.tsx' },
  },
});
