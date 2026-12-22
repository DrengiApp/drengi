import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vite'

export default defineConfig({
  root: 'frontend',
  base: '/build/',
  plugins: [vue()],
  build: { outDir: '../public/build', emptyOutDir: true, target: 'es2022' },
})
