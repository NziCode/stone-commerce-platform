import { defineConfig, globalIgnores } from 'eslint/config'
import next from 'eslint-config-next/core-web-vitals'

export default defineConfig([...next, { settings: { next: { rootDir: ['apps/accounting/', 'apps/storefront/'] } } }, globalIgnores(['**/.next/**', '**/out/**', '**/.trial-out/**', '**/.qa-trial-out/**', '**/.remote-trial-out/**', 'vendor/**', 'storage/**'])])
